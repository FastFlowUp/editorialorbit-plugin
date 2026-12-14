<?php
/**
 * The usage report and its CSV export type `asset_usage` (EO-LIB-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Usage;

use EditorialOrbit\Core\Exports\ExportType;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Library\Folders\FolderService;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Filters: `unused_months`, `folder` (ID, 0 = Unfiled), `expired` (bool), `orderby`, `order`.
 */
class UsageReport implements ExportType {

	public const ORDERBY = array( 'use_count', 'last_used_at', 'folder', 'rights', 'expires_on', 'title' );

	/**
	 * Build it.
	 *
	 * @param AssetMetaRepository $assets  Asset meta.
	 * @param FolderService       $folders Folders.
	 */
	public function __construct( private AssetMetaRepository $assets, private FolderService $folders ) {}

	/**
	 * One page of rows.
	 *
	 * @param array<string, mixed> $params   Filters.
	 * @param int                  $page     Page.
	 * @param int                  $per_page Per page.
	 * @return array{rows: list<array<string, mixed>>, total: int}
	 */
	public function page( array $params, int $page, int $per_page ): array {
		$found = $this->assets->usage_report( $this->filter( $params ), $per_page, max( 0, ( $page - 1 ) * $per_page ) );
		foreach ( $found['rows'] as &$row ) {
			$row['last_used_at'] = Dates::to_iso( $row['last_used_at'] );
			$thumb               = wp_attachment_is_image( $row['attachment_id'] ) ? wp_get_attachment_image_url( $row['attachment_id'], 'thumbnail' ) : wp_mime_type_icon( $row['attachment_id'] );
			$row['thumb']        = is_string( $thumb ) ? $thumb : '';
		}
		unset( $row );

		return $found;
	}

	/**
	 * Repository filter from request params.
	 *
	 * @param array<string, mixed> $params Params.
	 * @return array<string, mixed>
	 */
	public function filter( array $params ): array {
		$filter = array(
			'orderby' => in_array( $params['orderby'] ?? '', self::ORDERBY, true ) ? $params['orderby'] : 'use_count',
			'order'   => 'asc' === ( $params['order'] ?? 'desc' ) ? 'asc' : 'desc',
		);

		$months = isset( $params['unused_months'] ) && is_numeric( $params['unused_months'] ) ? (int) $params['unused_months'] : 0;
		if ( $months > 0 ) {
			$filter['unused_before'] = gmdate( 'Y-m-d H:i:s', (int) strtotime( '-' . $months . ' months' ) );
		}

		if ( isset( $params['folder'] ) && is_numeric( $params['folder'] ) ) {
			$folder               = (int) $params['folder'];
			$filter['folder_ids'] = $folder > 0 ? $this->folders->with_descendants( $folder ) : array();
		}

		if ( ! empty( $params['expired'] ) && 'false' !== $params['expired'] ) {
			$filter['expired_before'] = current_datetime()->format( 'Y-m-d' );
		}

		return $filter;
	}

	/**
	 * Export type: Site administrators and editors with `eorb_manage_library`.
	 */
	public function capability(): string {
		return 'eorb_manage_library';
	}

	/**
	 * Export type: header row.
	 *
	 * @return list<string>
	 */
	public function columns(): array {
		return array(
			__( 'File', 'editorialorbit' ),
			__( 'ID', 'editorialorbit' ),
			__( 'Uses', 'editorialorbit' ),
			__( 'Last used', 'editorialorbit' ),
			__( 'Folder', 'editorialorbit' ),
			__( 'Rights', 'editorialorbit' ),
			__( 'Expires', 'editorialorbit' ),
		);
	}

	/**
	 * Export type: file name.
	 *
	 * @param array<string, mixed> $params Params.
	 */
	public function file_name( array $params ): string {
		unset( $params );

		return 'asset-usage-' . current_datetime()->format( 'Y-m-d' ) . '.csv';
	}

	/**
	 * Export type: rows after a cursor (attachment ID order).
	 *
	 * @param array<string, mixed> $params  Params.
	 * @param string|null          $cursor  Cursor.
	 * @param int                  $limit   Limit.
	 * @param int                  $user_id User.
	 * @return array{rows: list<list<string|int|float|null>>, cursor: string|null}
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array {
		unset( $user_id );
		$filter             = $this->filter( $params );
		$filter['after_id'] = null === $cursor ? 0 : (int) $cursor;
		$found              = $this->assets->usage_report( $filter, $limit, 0 );

		$rows = array();
		$last = null;
		foreach ( $found['rows'] as $row ) {
			$rows[] = array(
				$row['title'],
				$row['attachment_id'],
				$row['use_count'],
				$row['last_used_at'],
				$row['folder'],
				$row['rights_type'],
				$row['expires_on'],
			);
			$last   = $row['attachment_id'];
		}

		return array(
			'rows'   => $rows,
			'cursor' => count( $rows ) < $limit || null === $last ? null : (string) $last,
		);
	}
}
