<?php
/**
 * Connect, refresh, switch services and disconnect (M8-T06, EO-CLD-005…007; SCR-CLD-06).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin side of the connection. Every method is called by an administrator's action or a
 * cloud job; nothing here runs on a site that never connected (TC-CLD-007).
 *
 * The screen shows state(): when connected it asks `GET /v1/site` at most once a minute
 * and keeps the last answer, so an unreachable cloud shows the last known plan with
 * "Couldn't reach EditorialOrbit Cloud. Your site works as usual." (EO-CLD-007).
 */
class CloudService {

	/**
	 * Seconds a summary is fresh enough for the screen.
	 */
	public const FRESH_SECONDS = 60;

	/**
	 * Build the service.
	 *
	 * @param CloudClient         $client Client.
	 * @param ActivityLogger|null $log    Activity log.
	 */
	public function __construct( private CloudClient $client, private ?ActivityLogger $log = null ) {
	}

	/**
	 * The settings.
	 */
	public function settings(): CloudSettings {
		return $this->client->settings();
	}

	/**
	 * The client.
	 */
	public function client(): CloudClient {
		return $this->client;
	}

	/**
	 * Connect with a cloud code.
	 *
	 * @param string $code The code from the account (`eoc1.` + 32 characters).
	 */
	public function connect( string $code ): CloudResult {
		$code = trim( $code );
		if ( 1 !== preg_match( '/^eoc1\.[A-Za-z0-9_-]{32}$/', $code ) ) {
			return new CloudResult( 'rejected', 400, 'eorb_cloud_code_invalid', self::code_message( 'eorb_cloud_code_invalid' ), null );
		}
		$settings = $this->settings();
		if ( ! $settings->can_store_keys() ) {
			return new CloudResult( 'rejected', 400, 'eorb_weak_salts', __( 'Set unique WordPress salts or EORB_ENCRYPTION_KEY first.', 'editorialorbit' ), null );
		}

		$out = $this->client->connect(
			$code,
			array(
				'name'       => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				'wp_version' => (string) get_bloginfo( 'version' ),
				'locale'     => get_locale(),
			)
		);

		$result = $out['result'];
		if ( ! $result->ok() || null === $out['keys'] || null === $out['cloud_key'] ) {
			$message = self::code_message( $result->code );

			return '' === $message ? $result : new CloudResult( $result->kind, $result->status, $result->code, $message, $result->data );
		}

		$settings->save_connection( $out['keys'], $out['cloud_key'], $out['api_url'], $this->client->environment(), self::clean_summary( $result->body() ) );
		// The key the cloud rotates to next, if it publishes one (R643).
		$settings->learn_cloud_keys( KeyPair::key_id( $out['cloud_key'] ), $result->body()['cloud_keys'] ?? null );
		$this->log( 'cloud.connected', array( 'organization' => (string) ( $result->body()['organization']['name'] ?? '' ) ) );

		// The full picture (services, usage, credits) and the switches the cloud should know.
		$this->refresh( true );
		$this->push_switches();

		/**
		 * Fires after this site connected to EditorialOrbit Cloud.
		 */
		do_action( 'eorb_cloud_connected' );

		return $result;
	}

	/**
	 * Ask the cloud for plan, services and usage, when the cached answer is older than a minute.
	 *
	 * @param bool $force Ask even when fresh.
	 */
	public function refresh( bool $force = false ): ?CloudResult {
		$settings = $this->settings();
		if ( ! $settings->is_connected() ) {
			return null;
		}
		$synced = (int) $settings->get( 'synced_at', 0 );
		if ( ! $force && true === $settings->get( 'reachable' ) && time() - $synced < self::FRESH_SECONDS ) {
			return null;
		}

		$result = $this->client->request( 'GET', '/v1/site' );
		if ( $result->ok() ) {
			$settings->update(
				array(
					'summary'   => self::clean_summary( $result->body() ),
					'synced_at' => time(),
					'reachable' => true,
				)
			);
			$this->prove_url( $result->body() );
		} elseif ( 'unreachable' === $result->kind ) {
			$settings->update( array( 'reachable' => false ) );
		} elseif ( 'no_plan' === $result->kind ) {
			$summary         = $settings->summary();
			$summary['plan'] = null;
			$settings->update(
				array(
					'summary'   => $summary,
					'synced_at' => time(),
				)
			);
		}

		return $result;
	}

	/**
	 * Ask the cloud to prove this site's address again when it isn't proven (R640): a site that
	 * connected before the proof, or a staging site the cloud couldn't reach. At most hourly.
	 *
	 * @param array<string, mixed> $summary The `GET /v1/site` answer.
	 */
	private function prove_url( array $summary ): void {
		$settings = $this->settings();
		if ( false !== ( $summary['site']['url_verified'] ?? null ) || time() - (int) $settings->get( 'url_proof_at', 0 ) < HOUR_IN_SECONDS ) {
			return;
		}
		$settings->update( array( 'url_proof_at' => time() ) );
		$proof = $this->client->request( 'POST', '/v1/site/verify-url', array() );
		if ( $proof->ok() && true === ( $proof->body()['url_verified'] ?? null ) ) {
			$summary['site']['url_verified'] = true;
			$settings->update( array( 'summary' => self::clean_summary( $summary ) ) );
		}
	}

	/**
	 * Save the administrator's switches and tell the cloud the ones it acts on (monitoring and
	 * relay run from the cloud's side). A switch is saved here even when the cloud can't be
	 * reached: off always means "don't call the cloud for this" (EO-CLD-007).
	 *
	 * @param array<string, bool> $switches   Service => on.
	 * @param string|null         $relay_mode `push` or `collect`, or null to leave it.
	 * @return array{saved: bool, synced: bool}
	 */
	public function set_switches( array $switches, ?string $relay_mode = null ): array {
		$settings = $this->settings();
		$next     = $settings->switches();
		foreach ( $switches as $service => $on ) {
			if ( in_array( $service, CloudSettings::SERVICES, true ) ) {
				$next[ $service ] = (bool) $on;
			}
		}
		$values = array( 'switches' => $next );
		if ( ! empty( $switches['intake'] ) && get_current_user_id() > 0 ) {
			// Intake creates tasks as the administrator who turned it on (EO-CLD-033, R902).
			$values['intake_user'] = get_current_user_id();
		}
		$settings->update( $values );
		$this->log( 'cloud.services_changed', array( 'services' => $next ) );

		return array(
			'saved'  => true,
			'synced' => $this->push_switches( $relay_mode ),
		);
	}

	/**
	 * `PUT /v1/site/services` with the switches; keeps the answer as the summary.
	 *
	 * @param string|null $relay_mode Relay mode.
	 */
	public function push_switches( ?string $relay_mode = null ): bool {
		$settings = $this->settings();
		if ( ! $settings->is_connected() ) {
			return false;
		}
		$body = array( 'services' => $settings->switches() );
		if ( null !== $relay_mode && in_array( $relay_mode, array( 'push', 'collect' ), true ) ) {
			$body['relay_mode'] = $relay_mode;
		}
		$result = $this->client->request( 'PUT', '/v1/site/services', $body );
		if ( $result->ok() ) {
			$settings->update(
				array(
					'summary'   => self::clean_summary( $result->body() ),
					'synced_at' => time(),
				)
			);
			return true;
		}

		return false;
	}

	/**
	 * Disconnect: tell the cloud (best effort) and delete the keys whatever it answers.
	 */
	public function disconnect(): CloudResult {
		$settings = $this->settings();
		$name     = (string) ( $settings->summary()['organization']['name'] ?? '' );
		$result   = $settings->is_connected() ? $this->client->request( 'POST', '/v1/sites/disconnect', array() ) : CloudResult::not_connected();
		$settings->forget();
		$this->log( 'cloud.disconnected', array( 'organization' => $name ) );

		/** This action is documented in CloudClient::request(). */
		do_action( 'eorb_cloud_disconnected', 'site' );

		return $result;
	}

	/**
	 * What the Settings screen shows.
	 *
	 * @param bool $refresh Ask the cloud first (when stale).
	 * @return array<string, mixed>
	 */
	public function state( bool $refresh = true ): array {
		$settings = $this->settings();
		if ( $refresh ) {
			$this->refresh();
		}
		$connected = $settings->is_connected();
		$summary   = $connected ? $settings->summary() : array();

		return array(
			'connected'      => $connected,
			'reachable'      => $connected ? false !== $settings->get( 'reachable' ) : null,
			'notice'         => $connected ? null : $settings->get( 'notice' ),
			'can_connect'    => $settings->can_store_keys(),
			'environment'    => $this->client->environment(),
			'api_host'       => (string) wp_parse_url( $settings->api_url( ! $connected ), PHP_URL_HOST ),
			'connected_at'   => $connected ? $settings->get( 'connected_at' ) : null,
			'synced_at'      => $connected && $settings->get( 'synced_at' ) ? gmdate( 'c', (int) $settings->get( 'synced_at' ) ) : null,
			'switches'       => $settings->switches(),
			'site'           => $summary['site'] ?? null,
			'organization'   => $summary['organization'] ?? null,
			'plan'           => $summary['plan'] ?? null,
			'sites_used'     => $summary['sites_used'] ?? null,
			'site_allowance' => $summary['site_allowance'] ?? null,
			'services'       => $summary['services'] ?? null,
			'usage'          => $summary['usage'] ?? null,
			'credits'        => $summary['credits'] ?? null,
			'updates'        => $summary['updates'] ?? ( $summary['site']['update_policy'] ?? null ),
			'intake'         => $summary['intake'] ?? null,
		);
	}

	/**
	 * A plain sentence for a connect error (SCR-CLD-06 copy); '' to keep the cloud's.
	 *
	 * @param string $code Error code.
	 */
	public static function code_message( string $code ): string {
		return match ( $code ) {
			'eorb_cloud_code_invalid' => __( 'That code isn’t valid. Copy it again from your account.', 'editorialorbit' ),
			'eorb_cloud_code_used'    => __( 'That code was already used. Make a new one in your account.', 'editorialorbit' ),
			'eorb_cloud_code_expired' => __( 'That code expired. Make a new one in your account.', 'editorialorbit' ),
			'eorb_cloud_no_plan'      => __( 'Choose a plan in your account to connect sites.', 'editorialorbit' ),
			default                   => '',
		};
	}

	/**
	 * Keep the known parts of an answer, as plain scalars and lists (it is shown and stored).
	 *
	 * @param array<string, mixed> $body Answer.
	 * @return array<string, mixed>
	 */
	public static function clean_summary( array $body ): array {
		$keys = array( 'site', 'organization', 'plan', 'sites_used', 'site_allowance', 'services', 'usage', 'credits', 'updates', 'intake' );
		$out  = array();
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $body ) ) {
				$out[ $key ] = self::scalars( $body[ $key ], 0 );
			}
		}

		return $out;
	}

	/**
	 * Scalars and arrays only, two levels deep, strings cut at 500 characters.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Depth.
	 * @return mixed
	 */
	private static function scalars( $value, int $depth ) {
		if ( is_array( $value ) ) {
			if ( $depth >= 2 ) {
				return null;
			}
			$out = array();
			foreach ( $value as $key => $item ) {
				$out[ is_int( $key ) ? $key : sanitize_key( (string) $key ) ] = self::scalars( $item, $depth + 1 );
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			return mb_substr( sanitize_text_field( $value ), 0, 500 );
		}

		return is_int( $value ) || is_float( $value ) || is_bool( $value ) ? $value : null;
	}

	/**
	 * Write an Activity log entry.
	 *
	 * @param string               $action Action.
	 * @param array<string, mixed> $data   Data.
	 */
	private function log( string $action, array $data ): void {
		if ( null === $this->log ) {
			return;
		}
		try {
			$this->log->log( $action, 'site', 0, array( 'meta' => $data ) );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}
}
