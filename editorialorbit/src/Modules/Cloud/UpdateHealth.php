<?php
/**
 * The health check after WordPress updated the plugin (M8-T08, EO-CLD-009; R1001).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

defined( 'ABSPATH' ) || exit;

/**
 * Part of Monitoring, and passive: WordPress and the site's administrators alone decide when the
 * plugin updates and to which version. While Monitoring is on, `upgrader_process_complete` notes
 * that this plugin was updated; a minute later the job `eorb_cloud_update_check` runs the health
 * check with loopbacks, keeps it in `eorb_cloud_update` and reports it signed to
 * `POST /v1/monitoring/report` (the cloud emails the organisation when it failed). With
 * Monitoring off, or on a site that isn't connected, nothing is stored, scheduled or sent.
 */
class UpdateHealth {

	public const OPTION = 'eorb_cloud_update';
	public const JOB    = 'eorb_cloud_update_check';

	/**
	 * Build it.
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
	 * `upgrader_process_complete`: WordPress updated this plugin; check its health in a minute.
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
		if ( ! in_array( self::basename(), $plugins, true ) || ! $this->client->settings()->service_enabled( 'monitoring' ) ) {
			return;
		}

		update_option(
			self::OPTION,
			array(
				'from'       => CloudClient::plugin_version(),
				'to'         => null,
				'updated_at' => gmdate( 'c' ),
				'health'     => null,
				'reported'   => false,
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
		if ( array() === $state || null !== ( $state['health'] ?? null ) || ! $this->client->settings()->service_enabled( 'monitoring' ) ) {
			return;
		}
		$report              = $this->health->run( true );
		$state['to']         = CloudClient::plugin_version();
		$state['health']     = $report;
		$state['checked_at'] = gmdate( 'c' );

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
}
