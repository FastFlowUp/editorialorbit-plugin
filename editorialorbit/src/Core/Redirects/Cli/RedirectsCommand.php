<?php
/**
 * `wp editorialorbit redirects list|add|import|export` (alias `wp eorb redirects`; EO-CORE-022).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects\Cli;

use Closure;
use EditorialOrbit\Core\Cli\Command;
use EditorialOrbit\Core\Redirects\RedirectImporter;
use EditorialOrbit\Core\Redirects\RedirectsCsv;
use EditorialOrbit\Core\Redirects\RedirectService;
use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

/**
 * Lists, adds, imports and exports redirects on the current site (use --url on multisite).
 * The same rules as Settings › Redirects apply.
 */
final class RedirectsCommand extends Command {

	/**
	 * Build the command.
	 *
	 * @param Closure $service Redirects, built when a command runs.
	 * @phpstan-param Closure(): RedirectService $service
	 * @param Closure $importer Imports.
	 * @phpstan-param Closure(): RedirectImporter $importer
	 */
	public function __construct( private Closure $service, private Closure $importer ) {
	}

	/**
	 * List redirects.
	 *
	 * ## OPTIONS
	 *
	 * [--search=<text>]
	 * : Only redirects whose source, target or note contains this.
	 *
	 * [--status=<status>]
	 * : enabled, disabled or attention (target not found).
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit redirects list --status=attention
	 *
	 * @subcommand list
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function list_( array $args, array $assoc_args ): void {
		unset( $args );
		$service = ( $this->service )();
		$service->schema_ready();

		$items = array();
		$page  = 1;
		do {
			$result = $service->repository()->search(
				array(
					'search' => is_string( $assoc_args['search'] ?? null ) ? $assoc_args['search'] : '',
					'status' => is_string( $assoc_args['status'] ?? null ) ? $assoc_args['status'] : '',
				),
				$page,
				100,
				'created_at',
				'asc'
			);
			foreach ( $result['items'] as $row ) {
				$items[] = array(
					'id'      => $row['id'],
					'source'  => $row['source_path'],
					'target'  => 'post' === $row['target_type'] ? (string) $service->target_url( $row ) : $row['target_url'],
					'type'    => $row['status_code'],
					'enabled' => $row['enabled'] ? 'yes' : 'no',
					'hits'    => $row['hits'],
					'origin'  => $row['origin'],
					'missing' => $row['target_missing'] ? 'yes' : 'no',
				);
			}
			++$page;
			$more = 100 === count( $result['items'] );
		} while ( $more );

		$this->print_items( $assoc_args, $items, array( 'id', 'source', 'target', 'type', 'enabled', 'hits', 'origin', 'missing' ) );
	}

	/**
	 * Add a redirect.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : The address to redirect from, like /old-post/.
	 *
	 * [<target>]
	 * : Where to send people: a path on this site or a full address on an allowed host. Leave out with --type=410.
	 *
	 * [--post=<id>]
	 * : Send people to this published post or page instead of an address.
	 *
	 * [--type=<code>]
	 * : 301, 302, 307 or 410.
	 * ---
	 * default: 301
	 * ---
	 *
	 * [--ignore-query]
	 * : Match the source whatever its query string.
	 *
	 * [--exact-slash]
	 * : Treat /a and /a/ as different addresses.
	 *
	 * [--disabled]
	 * : Add it switched off.
	 *
	 * [--note=<text>]
	 * : A note for your team.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit redirects add /old-post/ /new-post/
	 *     wp editorialorbit redirects add /spring-sale/ --post=42 --type=302
	 *
	 * @param array<int, string>   $args       Source and target.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function add( array $args, array $assoc_args ): void {
		$post_id = (int) ( $assoc_args['post'] ?? 0 );
		$input   = array(
			'source'       => $args[0] ?? '',
			'status_code'  => (int) ( $assoc_args['type'] ?? 301 ),
			'ignore_query' => ! empty( $assoc_args['ignore-query'] ),
			'ignore_slash' => empty( $assoc_args['exact-slash'] ),
			'enabled'      => empty( $assoc_args['disabled'] ),
			'note'         => is_string( $assoc_args['note'] ?? null ) ? $assoc_args['note'] : '',
		);
		if ( $post_id > 0 ) {
			$input['target_type']    = 'post';
			$input['target_post_id'] = $post_id;
		} else {
			$input['target_type'] = 'url';
			$input['target_url']  = $args[1] ?? '';
		}

		try {
			$row = ( $this->service )()->create( $input, get_current_user_id(), 'cli' );
		} catch ( RestError $error ) {
			$this->fail( $error->getMessage() );
			return;
		}

		/* translators: 1: redirect ID, 2: source address. */
		$this->success( sprintf( __( 'Added redirect %1$d from %2$s.', 'editorialorbit' ), $row['id'], $row['source_path'] ) );
	}

	/**
	 * Import redirects from a CSV file (source,target,type,enabled,ignore_query,ignore_slash,note,target_post_id).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The CSV file.
	 *
	 * [--dry-run]
	 * : Check the file and report, change nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit redirects import redirects.csv --dry-run
	 *
	 * @param array<int, string>   $args       File.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function import( array $args, array $assoc_args ): void {
		$file = $args[0] ?? '';
		if ( '' === $file || ! is_readable( $file ) ) {
			/* translators: %s: file path. */
			$this->fail( sprintf( __( 'Can’t read %s.', 'editorialorbit' ), $file ) );
			return;
		}
		$csv = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file named on the command line.
		$dry = ! empty( $assoc_args['dry-run'] );

		try {
			( $this->service )()->schema_ready();
			$report = ( $this->importer )()->run( RedirectsCsv::parse( $csv ), $dry, get_current_user_id(), 'cli' );
		} catch ( RestError $error ) {
			$this->fail( $error->getMessage() );
			return;
		}

		foreach ( $report['errors'] as $error ) {
			/* translators: 1: row number, 2: source, 3: reason. */
			$this->warning( sprintf( __( 'Row %1$d (%2$s): %3$s', 'editorialorbit' ), $error['row'], $error['source'], $error['message'] ) );
		}
		$this->success(
			sprintf(
				/* translators: 1: added, 2: updated, 3: skipped. */
				$dry ? __( 'Dry run: %1$d to add, %2$d to update, %3$d with problems. Nothing changed.', 'editorialorbit' ) : __( 'Imported: %1$d added, %2$d updated, %3$d skipped.', 'editorialorbit' ),
				$report['added'],
				$report['updated'],
				$report['skipped']
			)
		);
	}

	/**
	 * Export every redirect as CSV, to a file or the screen.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : Where to write it. Leave out to print it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit redirects export redirects.csv
	 *
	 * @param array<int, string>   $args       File.
	 * @param array<string, mixed> $assoc_args Flags (none).
	 */
	public function export( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		$service = ( $this->service )();
		$service->schema_ready();
		$csv = RedirectsCsv::export( $service );

		$file = $args[0] ?? '';
		if ( '' === $file ) {
			echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV on the command line.
			return;
		}
		if ( false === file_put_contents( $file, $csv ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a local file named on the command line.
			/* translators: %s: file path. */
			$this->fail( sprintf( __( 'Can’t write %s.', 'editorialorbit' ), $file ) );
			return;
		}
		/* translators: %s: file path. */
		$this->success( sprintf( __( 'Saved %s.', 'editorialorbit' ), $file ) );
	}
}
