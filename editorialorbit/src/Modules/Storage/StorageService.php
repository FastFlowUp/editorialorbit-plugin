<?php
/**
 * Storage settings, state and the provider for this request (EO-STO-001…004, EO-STO-008, EO-STO-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage;

use EditorialOrbit\Core\Security\SecretUnavailable;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Storage\S3\Endpoints;
use EditorialOrbit\Modules\Storage\S3\S3CompatibleProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Reads `eorb_settings_storage` through SettingsRepository (constants win, secrets decrypted) and
 * keeps the internal state keys: `last_test`, `paused`, `paused_reason`, `paused_at`,
 * `auth_errors`.
 */
class StorageService {

	/**
	 * Consecutive auth errors that pause offloading (EO-STO-008).
	 */
	public const AUTH_LIMIT = 10;

	/**
	 * Built providers by config hash.
	 *
	 * @var array<string, S3CompatibleProvider>
	 */
	private array $providers = array();

	/**
	 * Build it.
	 *
	 * @param SettingsRepository $settings Settings.
	 * @param StorageGuard       $guard    Conflict check.
	 */
	public function __construct( private SettingsRepository $settings, private StorageGuard $guard ) {}

	/**
	 * Effective config, optionally with unsaved form values (secrets fall back to saved/constant).
	 *
	 * @param array<string, mixed> $overrides Unsaved values (`bucket`, `endpoint`, …).
	 * @param string|null          $bucket    Force a bucket (objects stored under an older one).
	 */
	public function config( array $overrides = array(), ?string $bucket = null ): StorageConfig {
		$values = $this->settings->all( StorageTab::KEY );
		$locked = $this->settings->locked( StorageTab::KEY );
		foreach ( self::checked_overrides( $overrides ) as $key => $value ) {
			if ( array_key_exists( $key, $values ) && ! isset( $locked[ $key ] ) ) {
				$values[ $key ] = $value;
			}
		}

		$unavailable = false;
		$secrets     = array();
		foreach ( array( 'access_key', 'secret' ) as $field ) {
			$override = $overrides[ $field ] ?? null;
			if ( is_string( $override ) && '' !== $override && ! isset( $locked[ $field ] ) ) {
				$secrets[ $field ] = $override;
				continue;
			}
			try {
				$secrets[ $field ] = $this->settings->secret( StorageTab::KEY, $field );
			} catch ( SecretUnavailable $e ) {
				$secrets[ $field ] = '';
				$unavailable       = true;
			}
		}

		$choice   = (string) $values['provider'];
		$defaults = Endpoints::defaults( $choice, (string) $values['region'] );
		$endpoint = '' === (string) $values['endpoint'] ? $defaults['endpoint'] : (string) $values['endpoint'];

		return new StorageConfig(
			$choice,
			$secrets['access_key'],
			$secrets['secret'],
			null === $bucket ? (string) $values['bucket'] : $bucket,
			str_contains( $endpoint, '<account>' ) ? '' : $endpoint,
			(string) $values['region'],
			(string) $values['path_prefix'],
			(bool) $values['path_style'],
			(bool) $values['send_acl'],
			(string) $values['cdn_url'],
			(string) $values['cache_control'],
			$unavailable
		);
	}

	/**
	 * Unsaved form values with the same rules as saving them (R976): an override that doesn't
	 * pass its field's check throws, so a test can't reach an address saving would refuse.
	 *
	 * @param array<string, mixed> $overrides Unsaved values.
	 * @return array<string, mixed> Checked values, without secrets and unknown keys.
	 * @throws \InvalidArgumentException With the field's inline message (`field` in the code).
	 */
	public static function checked_overrides( array $overrides ): array {
		$rules   = array(
			'provider'    => array( StorageTab::class, 'validate_provider' ),
			'bucket'      => array( StorageTab::class, 'validate_bucket' ),
			'endpoint'    => array( StorageTab::class, 'validate_https' ),
			'region'      => array( StorageTab::class, 'validate_region' ),
			'path_prefix' => array( StorageTab::class, 'validate_prefix' ),
			'cdn_url'     => array( StorageTab::class, 'validate_https' ),
		);
		$checked = array();
		foreach ( $overrides as $key => $value ) {
			if ( null === $value ) {
				continue;
			}
			if ( isset( $rules[ $key ] ) ) {
				try {
					$checked[ $key ] = call_user_func( $rules[ $key ], $value );
				} catch ( \InvalidArgumentException $e ) {
					throw new \InvalidArgumentException( esc_html( $key . ': ' . $e->getMessage() ) );
				}
			} elseif ( in_array( $key, array( 'path_style', 'send_acl' ), true ) ) {
				$checked[ $key ] = (bool) $value;
			}
		}

		return $checked;
	}

	/**
	 * The provider for the saved settings (or a given config).
	 *
	 * @param StorageConfig|null $config Config.
	 */
	public function provider( ?StorageConfig $config = null ): S3CompatibleProvider {
		$config = $config ?? $this->config();
		$hash   = md5( (string) wp_json_encode( (array) $config ) );
		if ( ! isset( $this->providers[ $hash ] ) ) {
			$this->providers[ $hash ] = new S3CompatibleProvider( $config );
		}

		return $this->providers[ $hash ];
	}

	/**
	 * Forget built providers.
	 */
	public function flush(): void {
		$this->providers = array();
	}

	/**
	 * One effective setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function setting( string $key ) {
		return $this->settings->get( StorageTab::KEY, $key );
	}

	/**
	 * Run Test connection and remember the result.
	 *
	 * @param array<string, mixed> $values Unsaved values.
	 * @return array{steps: list<array<string, mixed>>, passed: bool}
	 */
	public function test( array $values = array() ): array {
		$config = $this->config( $values );
		$steps  = $this->provider( $config )->test( '' === $config->cdn_url ? null : $config->cdn_url );
		$passed = S3CompatibleProvider::passed( $steps );

		// Only a test of the saved settings counts for turning offload on.
		if ( $this->matches_saved( $values ) ) {
			self::write_state(
				array(
					'last_test' => array(
						'at'     => microtime( true ),
						'passed' => $passed,
						'steps'  => $steps,
					),
				)
			);
		}

		return array(
			'steps'  => $steps,
			'passed' => $passed,
		);
	}

	/**
	 * Whether the last test of the saved settings passed.
	 */
	public static function test_passed(): bool {
		$state = self::state();

		return is_array( $state['last_test'] ?? null ) && ! empty( $state['last_test']['passed'] );
	}

	/**
	 * Internal state keys.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$stored = get_option( StorageTab::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Merge internal state keys into the option.
	 *
	 * @param array<string, mixed> $changes Keys.
	 */
	public static function write_state( array $changes ): void {
		update_option( StorageTab::OPTION, array_merge( self::state(), $changes ) );
	}

	/**
	 * Whether offloading and URL rewriting may run now.
	 */
	public function offload_active(): bool {
		$state = self::state();

		return (bool) $this->setting( 'offload_enabled' ) && empty( $state['paused'] ) && ! $this->guard->conflict_active();
	}

	/**
	 * Whether URL rewriting runs (not while WP Offload Media is active).
	 */
	public function rewrite_active(): bool {
		return ! $this->guard->conflict_active();
	}

	/**
	 * Pause site-wide.
	 *
	 * @param string $reason `auth`, `keys`.
	 */
	public function pause( string $reason ): void {
		self::write_state(
			array(
				'paused'        => true,
				'paused_reason' => $reason,
				'paused_at'     => microtime( true ),
			)
		);
	}

	/**
	 * Count an auth error; pause after 10 in a row.
	 *
	 * @return bool Whether this error paused offloading.
	 */
	public function auth_error(): bool {
		$state = self::state();
		$count = (int) ( $state['auth_errors'] ?? 0 ) + 1;
		self::write_state( array( 'auth_errors' => $count ) );
		if ( $count >= self::AUTH_LIMIT && empty( $state['paused'] ) ) {
			$this->pause( 'auth' );
			return true;
		}

		return false;
	}

	/**
	 * Reset the auth error counter after a success.
	 */
	public function auth_ok(): void {
		if ( ! empty( self::state()['auth_errors'] ) ) {
			self::write_state( array( 'auth_errors' => 0 ) );
		}
	}

	/**
	 * Clear a pause; needs a passing test made after the pause (EO-STO-008).
	 */
	public function resume_allowed(): bool {
		$state = self::state();
		$test  = is_array( $state['last_test'] ?? null ) ? $state['last_test'] : array();

		return ! empty( $test['passed'] ) && (float) ( $test['at'] ?? 0 ) > (float) ( $state['paused_at'] ?? 0 );
	}

	/**
	 * Unpause.
	 */
	public function unpause(): void {
		self::write_state(
			array(
				'paused'        => false,
				'paused_reason' => null,
				'auth_errors'   => 0,
			)
		);
	}

	/**
	 * Whether unsaved values equal the saved ones (so the test counts).
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function matches_saved( array $values ): bool {
		$saved = $this->settings->all( StorageTab::KEY );
		foreach ( $values as $key => $value ) {
			if ( in_array( $key, array( 'access_key', 'secret' ), true ) ) {
				if ( '' !== $value && null !== $value ) {
					return false;
				}
				continue;
			}
			if ( array_key_exists( $key, $saved ) && $saved[ $key ] !== $value ) {
				return false;
			}
		}

		return true;
	}
}
