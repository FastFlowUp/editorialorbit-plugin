<?php
/**
 * Notices a copied or moved site and turns safe mode on (EO-CORE-018, instances.md §3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use EditorialOrbit\Core\Security\ExternalRequests;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Compares the recorded identity with the current one: two string compares, so it runs on
 * every admin page (`admin_init` p1), before every EditorialOrbit job (JobGate), before every
 * outgoing EditorialOrbit request (`pre_http_request`), on `wp editorialorbit …` and before
 * REST writes (SafeModeRoutes). With `EORB_INSTANCE_CHECK` false it does nothing.
 *
 * - Same key and environment: nothing (the recorded address may quietly take a new form).
 * - Different: safe mode on with `url_changed`, `environment_changed` or `both`.
 * - Back to the recorded values while safe mode is on: safe mode off (`address_restored`).
 *
 * A copy or a moved site has its new address recorded, so it compares like any other site.
 * On multisite each site has its own option and is checked in its own context (EO-CORE-021).
 */
class CloneGuard {

	/**
	 * The identity.
	 *
	 * @var InstanceService
	 */
	private InstanceService $service;

	/**
	 * Build the guard.
	 *
	 * @param InstanceService $service The identity.
	 */
	public function __construct( InstanceService $service ) {
		$this->service = $service;
	}

	/**
	 * Hook the checks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'on_admin_init' ), 1 );
		add_filter( 'pre_http_request', array( $this, 'filter_request' ), 2, 3 );
	}

	/**
	 * Compare the recorded identity with the current one and act on the difference.
	 *
	 * @return bool Whether safe mode is on afterwards.
	 */
	public function check(): bool {
		if ( ! $this->service->identity()->check_enabled() ) {
			return false;
		}

		$instance = $this->service->ensure();
		$seen_url = $this->service->identity()->current_key();
		$seen_env = $this->service->current_environment();

		$url_changed = InstanceIdentity::normalise( $instance['url'] ) !== $seen_url;
		$env_changed = $instance['environment'] !== $seen_env;

		if ( ! $url_changed && ! $env_changed ) {
			if ( $instance['safe_mode']['on'] ) {
				$this->service->restore();
			} else {
				$this->service->update_address_form();
			}
			return false;
		}

		$reason = $url_changed && $env_changed ? InstanceService::REASON_BOTH : ( $url_changed ? InstanceService::REASON_URL : InstanceService::REASON_ENV );
		$this->service->turn_on( $reason, $seen_url, $seen_env );

		return true;
	}

	/**
	 * `admin_init` p1: show the banner as soon as an administrator arrives.
	 */
	public function on_admin_init(): void {
		$this->check();
	}

	/**
	 * `pre_http_request` p2: nothing leaves a site in safe mode (instances.md §3). Only
	 * EditorialOrbit's own requests are refused (their user agent starts with
	 * `EditorialOrbit`); the answer names nothing about the original.
	 *
	 * @param mixed  $preempt Earlier short-circuit value (false to go ahead).
	 * @param mixed  $args    Request arguments.
	 * @param string $url     Address.
	 * @return mixed
	 */
	public function filter_request( $preempt, $args, $url = '' ) {
		unset( $url );
		if ( false !== $preempt || ! ExternalRequests::is_ours( $args ) ) {
			return $preempt;
		}

		return $this->check() ? self::paused_error() : $preempt;
	}

	/**
	 * What a paused client returns (TC-CORE-018j).
	 */
	public static function paused_error(): WP_Error {
		return new WP_Error( 'eorb_safe_mode', self::paused_message(), array( 'status' => 423 ) );
	}

	/**
	 * "Publishing is paused because this site's address changed." (rest-api.md §1.3).
	 */
	public static function paused_message(): string {
		return __( 'Publishing is paused because this site\'s address changed.', 'editorialorbit' );
	}
}
