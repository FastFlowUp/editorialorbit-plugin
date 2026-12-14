<?php
/**
 * The "EditorialOrbit" section of Tools › Site Health › Info (EO-CORE-013, support.md §3.2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\SiteHealth;

use Closure;
use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Security\ExternalRequests;
use EditorialOrbit\Core\Settings\ModuleSwitcher;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * For support: versions, modules, schema, the job queue, table sizes and settings.
 * Never a secret value or part of one (TC-CORE-013c): settings whose type is `secret`, or
 * whose key names a key, secret, token or password, are left out; constants are listed by
 * name only.
 */
class InfoSection {

	/**
	 * The section key in core's `debug_information` array.
	 */
	public const SECTION = 'editorialorbit';

	/**
	 * Field keys that may hold a secret, whatever their declared type.
	 */
	private const SECRET_KEY_PATTERN = '/(secret|password|passwd|token|api_?key|private_?key|license_?key|^key$|_key$)/i';

	/**
	 * Schema version.
	 *
	 * @var Migrator
	 */
	private Migrator $migrator;

	/**
	 * Saved and effective modules.
	 *
	 * @var ModuleSwitcher
	 */
	private ModuleSwitcher $switcher;

	/**
	 * Settings tabs.
	 *
	 * @var SettingsRegistry
	 */
	private SettingsRegistry $settings_registry;

	/**
	 * Effective settings values.
	 *
	 * @var SettingsRepository
	 */
	private SettingsRepository $settings;

	/**
	 * Action Scheduler counts.
	 *
	 * @var JobStats
	 */
	private JobStats $jobs;

	/**
	 * Table sizes.
	 *
	 * @var SiteHealthRepository
	 */
	private SiteHealthRepository $repository;

	/**
	 * Gated post types: `fn(): list<string>`.
	 *
	 * @var Closure
	 */
	private Closure $post_types;

	/**
	 * Outgoing request switch.
	 *
	 * @var ExternalRequests
	 */
	private ExternalRequests $external;

	/**
	 * Build the section.
	 *
	 * @param Migrator             $migrator          Schema version.
	 * @param ModuleSwitcher       $switcher          Modules.
	 * @param SettingsRegistry     $settings_registry Settings tabs.
	 * @param SettingsRepository   $settings          Settings values.
	 * @param JobStats             $jobs              Action Scheduler counts.
	 * @param SiteHealthRepository $repository        Table sizes.
	 * @param Closure              $post_types        `fn(): list<string>` gated post types.
	 * @param ExternalRequests     $external          Outgoing request switch.
	 */
	public function __construct( Migrator $migrator, ModuleSwitcher $switcher, SettingsRegistry $settings_registry, SettingsRepository $settings, JobStats $jobs, SiteHealthRepository $repository, Closure $post_types, ExternalRequests $external ) {
		$this->migrator          = $migrator;
		$this->switcher          = $switcher;
		$this->settings_registry = $settings_registry;
		$this->settings          = $settings;
		$this->jobs              = $jobs;
		$this->repository        = $repository;
		$this->post_types        = $post_types;
		$this->external          = $external;
	}

	/**
	 * `debug_information`: add (or fill) the EditorialOrbit section. Other areas (sign-in
	 * conflicts) add their own fields to the same section; ours come first.
	 *
	 * @param mixed $info Core's sections.
	 * @return mixed
	 */
	public function add( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}

		$existing = isset( $info[ self::SECTION ]['fields'] ) && is_array( $info[ self::SECTION ]['fields'] ) ? $info[ self::SECTION ]['fields'] : array();

		$info[ self::SECTION ] = array(
			'label'       => 'EditorialOrbit',
			'description' => __( 'Versions, features, background jobs and settings, for support. Saved keys are never shown.', 'editorialorbit' ),
			'fields'      => $this->fields() + $existing,
		);

		return $info;
	}

	/**
	 * The section's fields.
	 *
	 * @return array<string, array{label: string, value: string, debug?: string, private?: bool}>
	 */
	public function fields(): array {
		$fields = array();

		$fields['version'] = self::field( __( 'EditorialOrbit version', 'editorialorbit' ), defined( 'EORB_VERSION' ) ? (string) constant( 'EORB_VERSION' ) : '' );
		$fields['schema']  = self::field(
			__( 'Database version (stored / expected)', 'editorialorbit' ),
			$this->migrator->stored_version() . ' / ' . $this->migrator->target_version()
		);

		$on                         = $this->switcher->effective();
		$fields['modules']          = self::field( __( 'Features on', 'editorialorbit' ), array() === $on ? __( 'none', 'editorialorbit' ) : implode( ', ', $on ), implode( ',', $on ) );
		$types                      = array_values( array_filter( (array) ( $this->post_types )(), 'is_string' ) );
		$fields['gated_types']      = self::field( __( 'Post types that need approval', 'editorialorbit' ), array() === $types ? __( 'none', 'editorialorbit' ) : implode( ', ', $types ), implode( ',', $types ) );
		$scheduler                  = $this->jobs->scheduler();
		$fields['action_scheduler'] = self::field(
			__( 'Action Scheduler version and data store', 'editorialorbit' ),
			'' === $scheduler['version'] ? __( 'not loaded', 'editorialorbit' ) : $scheduler['version'] . ', ' . $scheduler['store']
		);
		$fields['jobs']             = self::field( __( 'Background jobs (pending / past due / failed in 24 h)', 'editorialorbit' ), $this->job_counts() );

		$rows = array();
		foreach ( $this->repository->table_rows() as $table => $count ) {
			$rows[] = $table . ': ' . $count;
		}
		$fields['tables'] = self::field( __( 'Table rows (approximate)', 'editorialorbit' ), array() === $rows ? __( 'none', 'editorialorbit' ) : implode( ', ', $rows ) );

		foreach ( $this->settings_registry->schema_keys() as $tab ) {
			$values = $this->settings_values( $tab );
			if ( '' !== $values ) {
				$fields[ 'settings_' . str_replace( '-', '_', $tab ) ] = self::field(
					sprintf(
						/* translators: %s: settings tab key. */
						__( 'Settings: %s', 'editorialorbit' ),
						$tab
					),
					$values
				);
			}
		}

		$constants = array();
		foreach ( array_keys( get_defined_constants() ) as $name ) {
			if ( is_string( $name ) && 0 === strpos( $name, 'EORB_' ) && 1 !== preg_match( '/^EORB_(PRO_)?(VERSION|FILE|PATH|URL)$/', $name ) ) {
				$constants[] = $name;
			}
		}
		sort( $constants );
		$fields['constants'] = self::field( __( 'EORB_* constants defined (names only)', 'editorialorbit' ), array() === $constants ? __( 'none', 'editorialorbit' ) : implode( ', ', $constants ) );

		$fields['external_requests_disabled'] = self::field(
			ExternalRequests::CONSTANT,
			$this->external->disabled() ? __( 'true', 'editorialorbit' ) : __( 'false', 'editorialorbit' ),
			$this->external->disabled() ? 'true' : 'false'
		);

		return $fields;
	}

	/**
	 * One tab's effective values as `key: value` pairs, without secrets.
	 *
	 * @param string $tab Tab key.
	 */
	private function settings_values( string $tab ): string {
		$fields = $this->settings_registry->fields( $tab );
		$values = $this->settings->all( $tab );
		$pairs  = array();

		foreach ( $values as $key => $value ) {
			$type = isset( $fields[ $key ]['type'] ) ? (string) $fields[ $key ]['type'] : '';
			if ( 'secret' === $type || 1 === preg_match( self::SECRET_KEY_PATTERN, (string) $key ) ) {
				continue;
			}
			$pairs[] = $key . ': ' . self::scalar( $value );
		}

		return implode( '; ', $pairs );
	}

	/**
	 * A value as short text. Lists and objects are JSON; long ones are cut.
	 *
	 * @param mixed $value Value.
	 */
	private static function scalar( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( null === $value ) {
			return 'null';
		}
		if ( is_scalar( $value ) ) {
			$text = (string) $value;
		} else {
			$text = (string) wp_json_encode( self::without_secrets( $value ) );
		}

		return strlen( $text ) > 200 ? substr( $text, 0, 200 ) . '…' : $text;
	}

	/**
	 * A nested value with every key that may hold a secret removed, at any depth
	 * (for example `google.client_secret`).
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function without_secrets( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$clean = array();
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && 1 === preg_match( self::SECRET_KEY_PATTERN, $key ) ) {
				continue;
			}
			$clean[ $key ] = self::without_secrets( $item );
		}

		return $clean;
	}

	/**
	 * Pending / past-due / failed counts per group, e.g. `core: 2 / 0 / 1`.
	 */
	private function job_counts(): string {
		if ( ! $this->jobs->is_ready() ) {
			return __( 'Action Scheduler is not loaded', 'editorialorbit' );
		}

		$now     = time();
		$pending = $this->jobs->pending();
		$late    = $this->jobs->past_due( $now );
		$failed  = $this->jobs->failed_since( $now - JobStats::FAILED_WINDOW );
		$groups  = array_unique( array_merge( array_keys( $pending ), array_keys( $late ), array_keys( $failed ) ) );
		$lines   = array();

		foreach ( $groups as $group ) {
			$lines[] = sprintf( '%s: %d / %d / %d', $group, $pending[ $group ] ?? 0, $late[ $group ] ?? 0, $failed[ $group ] ?? 0 );
		}

		return array() === $lines ? __( 'none', 'editorialorbit' ) : implode( ', ', $lines );
	}

	/**
	 * A field.
	 *
	 * @param string      $label Label.
	 * @param string      $value Shown value.
	 * @param string|null $debug Value for "Copy site info" when it differs.
	 * @return array{label: string, value: string, debug?: string}
	 */
	private static function field( string $label, string $value, ?string $debug = null ): array {
		$field = array(
			'label' => $label,
			'value' => $value,
		);
		if ( null !== $debug ) {
			$field['debug'] = $debug;
		}

		return $field;
	}
}
