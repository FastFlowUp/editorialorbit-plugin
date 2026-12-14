<?php
/**
 * Managed updates on the site (M8-T08, EO-CLD-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin always updates from wordpress.org through WordPress's own updater; the cloud only
 * says when (ADR-024: no code, zips or scripts from the cloud).
 *
 * - **Policy** (`auto_update_plugin` for this plugin): from the cloud's signed `GET /v1/site`
 *   answer, `updates: {policy: auto|staged|hold, allowed_version}`. `hold` → no automatic
 *   update; `auto` → automatic; `staged` → automatic only up to `allowed_version` (the cloud's
 *   "this site's turn has come"). Not connected, no plan, or no policy in the answer:
 *   WordPress's own setting decides, unchanged.
 * - **After an update** (`upgrader_process_complete`): the version that was running is kept as
 *   the one to roll back to, and a minute later the job `eorb_cloud_update_check` runs the
 *   health check with loopbacks and stores it in `eorb_cloud_update`; when connected with
 *   Monitoring on, it is reported signed to `POST /v1/monitoring/report` (the cloud alerts the
 *   organisation on a failure).
 * - **Roll back** reinstalls the previous version from
 *   `https://downloads.wordpress.org/plugin/editorialorbit.{version}.zip` with Plugin_Upgrader
 *   (`overwrite_package`), the same way WordPress installs any plugin zip.
 *
 * Plugin Check reports `update_modification_detected` for the `auto_update_plugin` filter. It
 * is accepted (editorialorbit/.plugin-check-accepted.md): the filter returns early for every
 * plugin but this one, only says yes or no to an update WordPress itself offers from
 * wordpress.org, and never adds an update source, package URL or update-transient
 * entry. The roll-back package is always this plugin's own downloads.wordpress.org zip.
 */
class ManagedUpdates {

	public const OPTION = 'eorb_cloud_update';
	public const JOB    = 'eorb_cloud_update_check';
	public const SLUG   = 'editorialorbit';

	/**
	 * Build the updates.
	 *
	 * @param CloudClient $client Client.
	 * @param HealthCheck $health Health check.
	 */
	public function __construct( private CloudClient $client, private HealthCheck $health ) {
	}

	/**
	 * This plugin's basename.
	 */
	public static function basename(): string {
		return defined( 'EORB_FILE' ) ? plugin_basename( (string) EORB_FILE ) : 'editorialorbit/editorialorbit.php';
	}

	/**
	 * The cloud's update policy for this site, or null to leave WordPress alone.
	 *
	 * @return array{policy: string, allowed_version: string|null}|null
	 */
	public function policy(): ?array {
		$settings = $this->client->settings();
		if ( ! $settings->is_connected() || ! $settings->serving() ) {
			return null;
		}
		$updates = $settings->summary()['updates'] ?? null;
		if ( ! is_array( $updates ) || ! in_array( $updates['policy'] ?? '', array( 'auto', 'staged', 'hold' ), true ) ) {
			return null;
		}
		$allowed = is_string( $updates['allowed_version'] ?? null ) && 1 === preg_match( '/^\d+(\.\d+){0,3}$/', $updates['allowed_version'] ) ? $updates['allowed_version'] : null;

		return array(
			'policy'          => (string) $updates['policy'],
			'allowed_version' => $allowed,
		);
	}

	/**
	 * `auto_update_plugin`.
	 *
	 * @param mixed $update Whether to update.
	 * @param mixed $item   Update offer.
	 * @return mixed
	 */
	public function auto_update( $update, $item ) {
		if ( ! is_object( $item ) || ( $item->plugin ?? '' ) !== self::basename() ) {
			return $update;
		}
		$policy = $this->policy();
		if ( null === $policy ) {
			return $update;
		}
		if ( 'hold' === $policy['policy'] ) {
			return false;
		}
		if ( 'auto' === $policy['policy'] ) {
			return true;
		}
		$offered = is_string( $item->new_version ?? null ) ? $item->new_version : '';

		return null !== $policy['allowed_version'] && '' !== $offered && version_compare( $offered, $policy['allowed_version'], '<=' );
	}

	/**
	 * `upgrader_process_complete`: this plugin was updated.
	 *
	 * @param mixed $upgrader   Upgrader.
	 * @param mixed $hook_extra `{type, action, plugins}`.
	 */
	public function updated( $upgrader, $hook_extra = array() ): void {
		unset( $upgrader );
		if ( ! is_array( $hook_extra ) || 'plugin' !== ( $hook_extra['type'] ?? '' ) || 'update' !== ( $hook_extra['action'] ?? '' ) ) {
			return;
		}
		$plugins = isset( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) ? $hook_extra['plugins'] : array( $hook_extra['plugin'] ?? '' );
		if ( ! in_array( self::basename(), $plugins, true ) ) {
			return;
		}

		$state = $this->state();
		update_option(
			self::OPTION,
			array(
				'from'        => CloudClient::plugin_version(),
				'to'          => null,
				'updated_at'  => gmdate( 'c' ),
				'health'      => null,
				'reported'    => false,
				'rolled_back' => false,
				'previous'    => $state['previous'] ?? null,
			),
			false
		);
		wp_clear_scheduled_hook( self::JOB );
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::JOB );
	}

	/**
	 * Job `eorb_cloud_update_check`: health check after an update, then the signed report.
	 */
	public function check(): void {
		$state = $this->state();
		if ( array() === $state || null !== ( $state['health'] ?? null ) ) {
			return;
		}
		$report              = $this->health->run( true );
		$state['to']         = CloudClient::plugin_version();
		$state['health']     = $report;
		$state['checked_at'] = gmdate( 'c' );
		if ( ! empty( $state['from'] ) && $state['from'] !== $state['to'] && empty( $state['rolled_back'] ) ) {
			$state['previous'] = $state['from'];
		}

		$settings = $this->client->settings();
		if ( $settings->service_enabled( 'monitoring' ) ) {
			$result            = $this->client->request(
				'POST',
				'/v1/monitoring/report',
				array(
					'health' => $report + array(
						'trigger' => 'update',
						'from'    => (string) ( $state['from'] ?? '' ),
						'to'      => $state['to'],
					),
				)
			);
			$state['reported'] = $result->ok();
		}
		update_option( self::OPTION, $state, false );
	}

	/**
	 * The last update and its health check.
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		$state = get_option( self::OPTION, array() );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * Reinstall the previous version from wordpress.org.
	 *
	 * @return true|WP_Error
	 */
	public function roll_back() {
		$previous = (string) ( $this->state()['previous'] ?? '' );
		if ( 1 !== preg_match( '/^\d+(\.\d+){1,3}$/', $previous ) || version_compare( $previous, CloudClient::plugin_version(), '>=' ) ) {
			return new WP_Error( 'eorb_cloud_no_rollback', __( 'There’s no earlier version to go back to.', 'editorialorbit' ), array( 'status' => 409 ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		$package  = self::package_url( $previous );
		$active   = is_plugin_active( self::basename() );

		$level = ob_get_level();
		ob_start();
		try {
			$result = $upgrader->install(
				$package,
				array(
					'overwrite_package'  => true,
					'clear_update_cache' => true,
				)
			);
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'eorb_cloud_rollback_failed', $result->get_error_message(), array( 'status' => 502 ) );
		}
		if ( true !== $result ) {
			$errors  = $skin->get_errors();
			$message = $errors instanceof WP_Error && $errors->has_errors() ? $errors->get_error_message() : __( 'WordPress couldn’t install the previous version.', 'editorialorbit' );

			return new WP_Error( 'eorb_cloud_rollback_failed', $message, array( 'status' => 502 ) );
		}
		if ( $active && ! is_plugin_active( self::basename() ) ) {
			activate_plugin( self::basename() );
		}

		$state                   = $this->state();
		$state['rolled_back']    = true;
		$state['rolled_back_to'] = $previous;
		$state['rolled_back_at'] = gmdate( 'c' );
		update_option( self::OPTION, $state, false );

		return true;
	}

	/**
	 * The wordpress.org download of a version.
	 *
	 * @param string $version Version.
	 */
	public static function package_url( string $version ): string {
		return 'https://downloads.wordpress.org/plugin/' . self::SLUG . '.' . rawurlencode( $version ) . '.zip';
	}
}
