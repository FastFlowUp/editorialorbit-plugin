<?php
/**
 * On-demand CSV exports: request one, write it in the background, hand out the file.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Exports;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Export types register here (the Activity log comes from Pro). A request creates a `queued`
 * row in `eorb_exports` and queues `eorb_export_csv`, which writes the file in batches
 * (jobs.md). Files live in `uploads/editorialorbit/exports/` with random names behind an
 * `index.php` and an `.htaccess` deny, and are streamed only through
 * `GET /exports/{id}/file` (data-model.md §3.28, security.md §5).
 *
 * @phpstan-import-type ExportRow from ExportRepository
 */
class ExportService {

	/**
	 * The background job that writes CSV files.
	 */
	public const JOB = 'eorb_export_csv';

	/**
	 * Types whose files are kept 7 days; every other export expires after 24 hours.
	 */
	private const KEPT_A_WEEK = array( 'report_csv', 'approval_record' );

	/**
	 * Registered types by key.
	 *
	 * @var array<string, ExportType>
	 */
	private array $types = array();

	/**
	 * Build the service.
	 *
	 * @param ExportRepository $repository Storage.
	 * @param JobScheduler     $jobs       Queues the job.
	 */
	public function __construct( private ExportRepository $repository, private JobScheduler $jobs ) {}

	/**
	 * Add an export type. A later registration of the same key replaces the earlier one.
	 *
	 * @param string     $key  Type key (`eorb_exports.type`), e.g. `activity_log`.
	 * @param ExportType $type The type.
	 */
	public function register_type( string $key, ExportType $type ): void {
		$this->types[ $key ] = $type;
	}

	/**
	 * A registered type, or null (its module or Pro may be off).
	 *
	 * @param string $key Type key.
	 */
	public function type( string $key ): ?ExportType {
		return $this->types[ $key ] ?? null;
	}

	/**
	 * Capabilities of the registered types, keyed by type.
	 *
	 * @return array<string, string>
	 */
	public function capabilities(): array {
		return array_map( static fn( ExportType $type ): string => $type->capability(), $this->types );
	}

	/**
	 * Ask for an export: store it as `queued` and queue the job.
	 *
	 * @param int                  $user_id User asking.
	 * @param string               $type    Type key.
	 * @param array<string, mixed> $params  The filters to export with.
	 * @param string               $name    Name for the export history.
	 * @param string               $job     Job that writes the file (`eorb_export_csv`; `eorb_collection_zip` for zips).
	 * @param array<string, mixed> $payload Extra job payload.
	 * @param string               $module  Module part of the job's group.
	 * @return int The export ID.
	 * @throws RestError When the type isn't available or the user may not export it.
	 */
	public function request( int $user_id, string $type, array $params, string $name, string $job = self::JOB, array $payload = array(), string $module = 'core' ): int {
		$handler = $this->type( $type );
		if ( null === $handler ) {
			throw new RestError( 'eorb_not_found', __( 'This export isn\'t available.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}

		if ( ! user_can( $user_id, $handler->capability() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the type's capability.
			throw new RestError( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), 403 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}

		$id = $this->repository->create( $user_id, $type, $name, Json::encode( $params ) );

		// Not unique per hook: two people may export at once (JobScheduler::schedule_single()).
		$this->jobs->schedule_single( time(), $job, array( 'export_id' => $id ) + $payload, $module, false );

		return $id;
	}

	/**
	 * One export, or null.
	 *
	 * @param int $id Export ID.
	 * @return ExportRow|null
	 */
	public function find( int $id ): ?array {
		return $this->repository->find( $id );
	}

	/**
	 * Whether a user may see an export and download its file: they asked for it and still
	 * have its type's capability.
	 *
	 * @param int   $user_id User.
	 * @param array $export  The export.
	 * @phpstan-param ExportRow $export
	 */
	public function can_access( int $user_id, array $export ): bool {
		$type = $this->type( $export['type'] );

		return null !== $type
			&& $user_id > 0
			&& $export['user_id'] === $user_id
			&& user_can( $user_id, $type->capability() ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the type's capability.
	}

	/**
	 * Whether the export's file can be downloaded now.
	 *
	 * @param array $export The export.
	 * @phpstan-param ExportRow $export
	 */
	public function is_expired( array $export ): bool {
		return null !== $export['expires_at'] && $export['expires_at'] <= Dates::now_utc();
	}

	/**
	 * The public shape: `{id, type, name, status, row_count, download_url, expires_at, error}`.
	 * `download_url` is set only while the file is ready.
	 *
	 * @param array $export The export.
	 * @phpstan-param ExportRow $export
	 * @return array<string, mixed>
	 */
	public function shape( array $export ): array {
		$ready = ExportRepository::STATUS_DONE === $export['status']
			&& null !== $export['file_path']
			&& ! $this->is_expired( $export );

		return array(
			'id'           => $export['id'],
			'type'         => $export['type'],
			'name'         => $export['name'],
			'status'       => $this->is_expired( $export ) ? 'expired' : $export['status'],
			'row_count'    => $export['row_count'],
			'download_url' => $ready ? $this->download_url( $export['id'] ) : null,
			'expires_at'   => Dates::to_iso( $export['expires_at'] ),
			'error'        => ExportRepository::STATUS_FAILED === $export['status'] ? $export['error'] : null,
		);
	}

	/**
	 * The download link: the file route with the REST nonce, so a plain link works with
	 * cookie authentication.
	 *
	 * @param int $id Export ID.
	 */
	public function download_url( int $id ): string {
		return add_query_arg(
			'_wpnonce',
			wp_create_nonce( 'wp_rest' ),
			rest_url( 'editorialorbit/v1/exports/' . $id . '/file' )
		);
	}

	/**
	 * When a finished export of a type is deleted: 7 days for report CSVs and approval
	 * records, 24 hours for the rest (data-model.md §3.28).
	 *
	 * @param string $type Type key.
	 */
	public function expires_at( string $type ): string {
		$seconds = in_array( $type, self::KEPT_A_WEEK, true ) ? 7 * DAY_IN_SECONDS : DAY_IN_SECONDS;

		return gmdate( Dates::DB_FORMAT, time() + $seconds );
	}

	/**
	 * The exports folder, created with its deny files when missing. Null when uploads aren't
	 * writable.
	 */
	public function folder(): ?string {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}

		$folder = trailingslashit( (string) $uploads['basedir'] ) . 'editorialorbit/exports/';
		if ( ! is_dir( $folder ) && ! wp_mkdir_p( $folder ) ) {
			return null;
		}

		$deny = array(
			'index.php' => "<?php\n// Silence is golden.\n",
			'.htaccess' => "# Exports are streamed through the REST API only.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
		);
		foreach ( $deny as $name => $contents ) {
			if ( ! file_exists( $folder . $name ) ) {
				file_put_contents( $folder . $name, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a tiny file in our own uploads folder; WP_Filesystem may need credentials.
			}
		}

		return $folder;
	}

	/**
	 * The absolute path of a stored file name, only when it lies inside the exports folder.
	 *
	 * @param string $file_path Stored file name.
	 */
	public function path( string $file_path ): ?string {
		$folder = $this->folder();
		if ( null === $folder || '' === $file_path || basename( $file_path ) !== $file_path ) {
			return null;
		}

		return $folder . $file_path;
	}

	/**
	 * A random file name (security.md §5), e.g. `Xy…Q.csv.part` while it is being written.
	 *
	 * @param string $extension `csv` or `xml` (EO-PLAN-042).
	 */
	public static function random_name( string $extension = 'csv' ): string {
		return wp_generate_password( 32, false ) . '.' . ( 'xml' === $extension ? 'xml' : 'csv' ) . '.part';
	}

	/**
	 * One CSV cell, safe to open in a spreadsheet: text starting with `=`, `+`, `-`, `@`, a tab
	 * or a carriage return gets a leading apostrophe, so it is never run as a formula
	 * (CSV injection; TC-WF-017c). Numbers stay numbers.
	 *
	 * @param string|int|float|bool|null $value Cell value.
	 */
	public static function cell( $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		$text = (string) $value;
		if ( '' !== $text && false !== strpos( "=+-@\t\r", $text[0] ) ) {
			return "'" . $text;
		}

		return $text;
	}

	/**
	 * Escape every cell of a row.
	 *
	 * @param array<int, string|int|float|bool|null> $row Cells.
	 * @return list<string>
	 */
	public static function safe_row( array $row ): array {
		return array_values( array_map( array( self::class, 'cell' ), $row ) );
	}
}
