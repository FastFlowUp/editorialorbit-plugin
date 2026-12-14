<?php
/**
 * Following redirects on the front end (EO-CORE-022, hooks.md §2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on `template_redirect` at priority 1, before WordPress's own old-slug and canonical
 * redirects. It does nothing in wp-admin, AJAX, cron, REST, WP-CLI, previews or for methods
 * other than GET and HEAD, and never for a blocked path. With no redirect switched on (the
 * autoloaded `eorb_redirects_state`) it runs no query; otherwise one indexed, cached read.
 * Targets go through `wp_safe_redirect()`, which allows this site's host and the hosts an
 * administrator listed.
 *
 * @phpstan-import-type RedirectRow from RedirectsRepository
 */
final class RedirectMatcher {

	/**
	 * Build it.
	 *
	 * @param RedirectService $service Redirects.
	 */
	public function __construct( private RedirectService $service ) {
	}

	/**
	 * What a request to this address should get: `{id, status, location}` (location null for
	 * 410), or null to carry on.
	 *
	 * @param string $request_uri Path and query, as in `REQUEST_URI`.
	 * @return array{id: int, status: int, location: string|null}|null
	 */
	public function match( string $request_uri ): ?array {
		if ( ! RedirectsRepository::any_enabled() || ! RedirectsSchema::is_current() ) {
			return null;
		}

		list( $path, $query ) = SourcePath::split( $request_uri );
		if ( SourcePath::is_blocked( $path, RedirectService::home_path(), rest_get_url_prefix() ) ) {
			return null;
		}

		$row = $this->service->match_row( $request_uri );
		if ( null === $row ) {
			return null;
		}

		if ( Redirect::GONE === $row['status_code'] ) {
			return array(
				'id'       => $row['id'],
				'status'   => Redirect::GONE,
				'location' => null,
			);
		}

		$location = $this->service->target_url( $row );
		if ( null === $location ) {
			return null;
		}

		if ( $row['ignore_query'] && '' !== $query && ! str_contains( $location, '?' ) ) {
			$location .= '?' . $query;
		}

		// Never send people back to the address they asked for.
		$internal = $this->service->internal_path( $location );
		if ( null !== $internal ) {
			$here  = SourcePath::candidates( $request_uri );
			$there = SourcePath::candidates( $internal );
			if ( $here[1][1] === $there[1][1] && $here[0][1] === $there[0][1] ) {
				return null;
			}
		}

		return array(
			'id'       => $row['id'],
			'status'   => $row['status_code'],
			'location' => $location,
		);
	}

	/**
	 * `template_redirect`: follow the matching redirect, if any.
	 */
	public function handle(): void {
		if ( ! self::should_run() ) {
			return;
		}

		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared after normalising; never printed.
		$result = '' === $uri ? null : $this->match( $uri );
		if ( null === $result ) {
			return;
		}

		$this->service->repository()->record_hit( $result['id'] );

		if ( null === $result['location'] ) {
			global $wp_query;
			if ( $wp_query instanceof \WP_Query ) {
				$wp_query->set_404();
			}
			status_header( Redirect::GONE );
			nocache_headers();
			return;
		}

		$this->redirect( $result['location'], $result['status'] );
	}

	/**
	 * Send the redirect and stop.
	 *
	 * @param string $location Absolute URL.
	 * @param int    $status   301, 302 or 307.
	 */
	private function redirect( string $location, int $status ): void {
		$hosts    = $this->service->settings()->allowed_hosts();
		$allow    = static fn( $allowed ): array => array_merge( is_array( $allowed ) ? $allowed : array(), $hosts, array_map( static fn( string $host ): string => (string) preg_replace( '/:\d+$/', '', $host ), $hosts ) );
		$fallback = static fn(): string => home_url( '/' );
		add_filter( 'allowed_redirect_hosts', $allow );
		add_filter( 'wp_safe_redirect_fallback', $fallback );
		$sent = wp_safe_redirect( $location, $status, 'EditorialOrbit' );
		remove_filter( 'allowed_redirect_hosts', $allow );
		remove_filter( 'wp_safe_redirect_fallback', $fallback );

		if ( $sent ) {
			exit;
		}
	}

	/**
	 * Whether this request may redirect at all.
	 */
	public static function should_run(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) || is_preview() ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		return in_array( $method, array( 'GET', 'HEAD' ), true );
	}
}
