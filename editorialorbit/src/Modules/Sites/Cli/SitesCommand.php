<?php
/**
 * `wp editorialorbit sites …` (codebase.md WP-CLI table, M2-T36, M2-T43).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Cli;

use Closure;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Sites\Pause;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SiteService;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Lists connected sites, checks their health, and pauses or resumes publishing.
 */
final class SitesCommand {

	/**
	 * Build the command.
	 *
	 * @param Closure $container Returns the container.
	 * @phpstan-param Closure(): Container $container
	 */
	public function __construct( private Closure $container ) {
	}

	/**
	 * List the sites this site publishes to.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list( array $args, array $assoc_args ): void {
		unset( $args );
		$sites = $this->sites()->all();
		$rows  = array_map(
			static fn( Site $s ): array => array(
				'id'          => $s->id,
				'name'        => $s->label(),
				'url'         => $s->url,
				'environment' => $s->environment,
				'status'      => $s->is_local ? 'main site' : $s->status,
				'seo_plugin'  => (string) $s->seo_plugin,
				'connector'   => $s->connector_version,
				'last_seen'   => (string) $s->last_seen_at,
			),
			$sites
		);
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'id', 'name', 'url', 'environment', 'status', 'seo_plugin', 'connector', 'last_seen' ) );
	}

	/**
	 * Check the health of one site, or of every connected site.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : Site ID.
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function health( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		$repo  = $this->sites();
		$sites = isset( $args[0] ) ? array_filter( array( $repo->find( (int) $args[0] ) ) ) : $repo->connected();
		if ( array() === $sites ) {
			WP_CLI::error( 'No connected site to check.' );
		}
		$failed = 0;
		foreach ( $sites as $site ) {
			$outcome = $this->service()->check_health( $site );
			if ( 'ok' === $outcome['kind'] ) {
				WP_CLI::log( sprintf( '%s: working.', $site->label() ) );
			} else {
				++$failed;
				WP_CLI::warning( sprintf( '%s: %s (%s).', $site->label(), $outcome['message'], $outcome['code'] ) );
			}
		}
		if ( $failed > 0 ) {
			WP_CLI::halt( 1 );
		}
		WP_CLI::success( 'Every site answered.' );
	}

	/**
	 * Pause all publishing EditorialOrbit sends, or resume it.
	 *
	 * ## OPTIONS
	 *
	 * [--off]
	 * : Resume publishing.
	 *
	 * [--reason=<reason>]
	 * : Shown in the banner.
	 *
	 * @param array<int, string>         $args       Positional.
	 * @param array<string, string|bool> $assoc_args Options.
	 */
	public function pause( array $args, array $assoc_args ): void {
		unset( $args );
		$off   = isset( $assoc_args['off'] );
		$state = $this->pause_service()->set( ! $off, get_current_user_id(), (string) ( $assoc_args['reason'] ?? '' ), array() );
		if ( $off ) {
			WP_CLI::success( sprintf( 'Publishing resumed. %d waiting pushes queued; %d late ones wait for confirmation.', (int) ( $state['queued'] ?? 0 ), count( (array) ( $state['overdue'] ?? array() ) ) ) );
			return;
		}
		WP_CLI::success( 'Publishing is paused for EditorialOrbit content. Posts edited in WordPress and other posts aren\'t affected.' );
	}

	/**
	 * Sites.
	 */
	private function sites(): SiteRepository {
		return ( $this->container )()->get( SiteRepository::class );
	}

	/**
	 * Health and structure.
	 */
	private function service(): SiteService {
		return ( $this->container )()->get( SiteService::class );
	}

	/**
	 * Pause.
	 */
	private function pause_service(): Pause {
		return ( $this->container )()->get( Pause::class );
	}
}
