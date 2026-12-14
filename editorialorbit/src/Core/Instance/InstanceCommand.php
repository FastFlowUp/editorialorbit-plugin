<?php
/**
 * `wp editorialorbit instance …` (EO-CORE-019, EO-CORE-021, instances.md §7).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use EditorialOrbit\Core\Cli\Command;
use EditorialOrbit\Core\Rest\RestError;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Who this site is, and the same two choices as the "What is this site?" dialog, for scripted
 * staging refreshes. `--network` runs on every site of the network, in batches of 50.
 */
final class InstanceCommand extends Command {

	/**
	 * Sites per batch with `--network`.
	 */
	public const BATCH = 50;

	/**
	 * The identity.
	 *
	 * @var InstanceService
	 */
	private InstanceService $service;

	/**
	 * The guard.
	 *
	 * @var CloneGuard
	 */
	private CloneGuard $guard;

	/**
	 * Paused-work counts.
	 *
	 * @var PausedWork
	 */
	private PausedWork $paused;

	/**
	 * Build the command.
	 *
	 * @param InstanceService $service The identity.
	 * @param CloneGuard      $guard   The guard.
	 * @param PausedWork      $paused  Paused-work counts.
	 */
	public function __construct( InstanceService $service, CloneGuard $guard, PausedWork $paused ) {
		$this->service = $service;
		$this->guard   = $guard;
		$this->paused  = $paused;
	}

	/**
	 * Show this site's identity and safe mode, the same as `GET /instance`.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : `table` (default) or `json`.
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );
		$view = $this->service->view( true, $this->paused->counts() );

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::line( (string) wp_json_encode( $view ) );
			return;
		}

		$rows = array();
		foreach ( self::flatten( $view ) as $key => $value ) {
			$rows[] = array(
				'field' => $key,
				'value' => $value,
			);
		}
		$this->print_items( array( 'format' => 'table' ), $rows, array( 'field', 'value' ) );
	}

	/**
	 * Compare the recorded identity with this site now (runs the clone check at once).
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags (none).
	 */
	public function check( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );

		if ( $this->guard->check() ) {
			$this->warning( __( 'Publishing is paused: this site\'s address or environment changed. Use `wp editorialorbit instance mark-copy` or `mark-moved --yes`.', 'editorialorbit' ) );
			return;
		}

		$this->success( __( 'This site is where EditorialOrbit expects it.', 'editorialorbit' ) );
	}

	/**
	 * Mark this site as a copy: a new identity, connections removed here, publishing paused.
	 *
	 * ## OPTIONS
	 *
	 * [--staging]
	 * : Also use it as a staging site (publishing here works; never to production sites).
	 *
	 * [--network]
	 * : Every site of the network.
	 *
	 * @subcommand mark-copy
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function mark_copy( array $args, array $assoc_args ): void {
		unset( $args );
		$staging = ! empty( $assoc_args['staging'] );

		$this->each_site(
			! empty( $assoc_args['network'] ),
			function () use ( $staging ): string {
				$this->guard->check();
				$this->service->mark_copy( $staging, 'cli' );

				return $staging ? __( 'Marked as a staging copy.', 'editorialorbit' ) : __( 'Marked as a copy.', 'editorialorbit' );
			}
		);
	}

	/**
	 * Make this site the new home: the recorded address moves here and publishing goes on.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Confirm. Without it nothing changes.
	 *
	 * [--network]
	 * : Every site of the network.
	 *
	 * @subcommand mark-moved
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function mark_moved( array $args, array $assoc_args ): void {
		unset( $args );
		if ( empty( $assoc_args['yes'] ) ) {
			$this->fail( __( 'Add --yes to make this site the new home. Nothing changed.', 'editorialorbit' ) );
			return;
		}

		$this->each_site(
			! empty( $assoc_args['network'] ),
			function (): string {
				$this->guard->check();
				$result = $this->service->mark_moved( 'cli' );

				return sprintf(
					/* translators: %d: connected sites asked to approve the new address. */
					_n( 'This is the new home. %d connected site was asked to approve it.', 'This is the new home. %d connected sites were asked to approve it.', $result['sites_notified'], 'editorialorbit' ),
					$result['sites_notified']
				);
			}
		);
	}

	/**
	 * Run work on this site or on every site of the network.
	 *
	 * @param bool     $network Every site.
	 * @param callable $work    `fn(): string` the line to print; may throw RestError.
	 */
	private function each_site( bool $network, callable $work ): void {
		if ( ! $network || ! is_multisite() ) {
			try {
				$this->success( (string) $work() );
			} catch ( RestError $error ) {
				$this->fail( $error->getMessage() );
			}
			return;
		}

		$offset = 0;
		$failed = 0;
		$count  = 0;
		do {
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => self::BATCH,
					'offset' => $offset,
				)
			);
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					WP_CLI::log( (string) home_url() . ': ' . (string) $work() );
				} catch ( RestError $error ) {
					++$failed;
					WP_CLI::warning( (string) home_url() . ': ' . $error->getMessage() );
				} finally {
					restore_current_blog();
				}
			}
			$offset += self::BATCH;
			$count   = count( $sites );
		} while ( self::BATCH === $count );

		if ( $failed > 0 ) {
			$this->warning(
				sprintf(
					/* translators: %d: number of sites. */
					_n( '%d site was skipped.', '%d sites were skipped.', $failed, 'editorialorbit' ),
					$failed
				)
			);
			return;
		}
		$this->success( __( 'Done on every site.', 'editorialorbit' ) );
	}

	/**
	 * Nested values as dotted keys.
	 *
	 * @param array<string, mixed> $values Values.
	 * @param string               $prefix Key prefix.
	 * @return array<string, string>
	 */
	private static function flatten( array $values, string $prefix = '' ): array {
		$flat = array();
		foreach ( $values as $key => $value ) {
			$name = $prefix . $key;
			if ( is_array( $value ) ) {
				$flat += self::flatten( $value, $name . '.' );
				continue;
			}
			$flat[ $name ] = is_bool( $value ) ? ( $value ? 'true' : 'false' ) : ( null === $value ? '' : (string) $value );
		}

		return $flat;
	}
}
