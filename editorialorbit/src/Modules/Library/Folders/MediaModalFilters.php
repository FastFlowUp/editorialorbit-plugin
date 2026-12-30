<?php
/**
 * Folder, label and status filters for the Media Library grid, list view, media modal and
 * `/wp/v2/media` (EO-LIB-002, EO-LIB-003, EO-LIB-005, EO-LIB-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Folders;

use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use WP_Query;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Query keys (sent in the modal's `query`, the list view's URL or a REST request):
 * - `eorb_folder`: folder ID, or `unfiled`; `eorb_subfolders`: include subfolders (1/0).
 * - `eorb_status`: `archived`, `expired`, `expiring`, `no_expiry`, `missing_labels`.
 * - `eorb_rights`: a rights type. `eorb_label`: `{taxonomy}:{term_id}` (EO-LIB-003).
 *
 * Archived files are left out of every admin media query unless `eorb_status=archived`
 * (EO-LIB-009). The front end is never filtered (LIB rule 6). Uploads sent with
 * `eorb_folder` are filed in that folder (EO-LIB-002).
 */
final class MediaModalFilters {

	/** The REST upload field naming the folder (R979). */
	public const UPLOAD_FIELD = 'eorb_upload_folder';

	/**
	 * Query var carrying the Library state filter for `posts_clauses`.
	 */
	public const QUERY_VAR = 'eorb_assets';

	/**
	 * Days that count as "expiring soon" on the Library screen (SCR-LIB-01).
	 */
	public const EXPIRING_DAYS = 30;

	/**
	 * Build the filters.
	 *
	 * @param FolderService       $folders Folders.
	 * @param AssetMetaRepository $assets  Asset meta.
	 */
	public function __construct( private FolderService $folders, private AssetMetaRepository $assets ) {}

	/**
	 * Hook in.
	 */
	public function boot(): void {
		add_filter( 'ajax_query_attachments_args', array( $this, 'modal_args' ) );
		add_filter( 'rest_attachment_query', array( $this, 'rest_args' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'list_view' ) );
		add_filter( 'posts_clauses', array( $this, 'clauses' ), 10, 2 );
		add_action( 'add_attachment', array( $this, 'file_upload' ) );
		add_filter( 'rest_endpoints', array( $this, 'upload_param' ) );
		add_action( 'rest_after_insert_attachment', array( $this, 'file_rest_upload' ), 10, 3 );
		add_action( 'load-upload.php', array( $this, 'details_in_grid' ) );
	}

	/**
	 * `load-upload.php`: a link to one file's details (`upload.php?item={id}`, which Campaigns
	 * and the Library use) opens the grid with File details, even for someone whose Media
	 * Library is in list view, where WordPress would ignore `item`. Their saved view is kept.
	 */
	public function details_in_grid(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only choice of view.
		if ( isset( $_GET['mode'] ) || ! isset( $_GET['item'] ) || absint( wp_unslash( $_GET['item'] ) ) < 1 ) {
			return;
		}
		// phpcs:enable
		add_filter( 'get_user_option_media_library_mode', static fn(): string => 'grid' );
	}

	/**
	 * `ajax_query_attachments_args`: core passes only its own keys, so ours come from the raw
	 * request (`query[eorb_folder]` …). Read-only filters; no nonce of our own (core checked
	 * `upload_files` already).
	 *
	 * @param mixed $args Query args.
	 * @return mixed
	 */
	public function modal_args( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}

		$input = array();
		foreach ( array( 'eorb_folder', 'eorb_subfolders', 'eorb_status', 'eorb_rights', 'eorb_label' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter on core's query-attachments, which checks its own capability.
			if ( isset( $_REQUEST['query'][ $key ] ) && is_scalar( $_REQUEST['query'][ $key ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
				$input[ $key ] = sanitize_text_field( wp_unslash( (string) $_REQUEST['query'][ $key ] ) );
			}
		}

		return $this->apply( $args, $input );
	}

	/**
	 * `rest_attachment_query`.
	 *
	 * @param mixed $args    Query args.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function rest_args( $args, $request ) {
		if ( ! is_array( $args ) || ! $request instanceof WP_REST_Request ) {
			return $args;
		}

		$input = array();
		foreach ( array( 'eorb_folder', 'eorb_subfolders', 'eorb_status', 'eorb_rights', 'eorb_label' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		// Only editing views hide archived files; a public `view` request is left alone.
		if ( 'edit' !== $request->get_param( 'context' ) && array() === $input ) {
			return $args;
		}

		return $this->apply( $args, $input );
	}

	/**
	 * `pre_get_posts` on upload.php's list view.
	 *
	 * @param mixed $query Query.
	 */
	public function list_view( $query ): void {
		if ( ! $query instanceof WP_Query || ! is_admin() || ! $query->is_main_query() || 'attachment' !== $query->get( 'post_type' ) ) {
			return;
		}
		global $pagenow;
		if ( 'upload.php' !== $pagenow ) {
			return;
		}

		$input = array();
		foreach ( array( 'eorb_folder', 'eorb_subfolders', 'eorb_status', 'eorb_rights', 'eorb_label' ) as $key ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filter.
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$input[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
		}
		$args = $this->apply( array(), $input );
		foreach ( $args as $key => $value ) {
			$query->set( $key, $value );
		}
	}

	/**
	 * `posts_clauses`: join `eorb_assets_meta` when a query carries our state filter.
	 *
	 * @param mixed $clauses Clauses.
	 * @param mixed $query   Query.
	 * @return mixed
	 */
	public function clauses( $clauses, $query ) {
		if ( ! is_array( $clauses ) || ! $query instanceof WP_Query ) {
			return $clauses;
		}
		$filter = $query->get( self::QUERY_VAR );
		if ( ! is_array( $filter ) || array() === $filter ) {
			return $clauses;
		}

		$extra              = $this->assets->query_clauses( $filter );
		$clauses['join']    = ( $clauses['join'] ?? '' ) . $extra['join'];
		$clauses['where']   = ( $clauses['where'] ?? '' ) . $extra['where'];
		$clauses['groupby'] = '' === (string) ( $clauses['groupby'] ?? '' ) ? $GLOBALS['wpdb']->posts . '.ID' : $clauses['groupby'];

		return $clauses;
	}

	/**
	 * `add_attachment`: file an upload in the selected folder.
	 *
	 * @param mixed $attachment_id Attachment.
	 */
	public function file_upload( $attachment_id ): void {
		$folder = isset( $_REQUEST['eorb_folder'] ) ? absint( wp_unslash( $_REQUEST['eorb_folder'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- core's async-upload checked its own nonce and `upload_files`.
		if ( is_numeric( $attachment_id ) ) {
			$this->file_in_folder( (int) $attachment_id, $folder );
		}
	}

	/**
	 * `rest_endpoints`: `POST /wp/v2/media` takes `eorb_upload_folder`, the folder open when
	 * the file was added (WordPress 7.1+ uploads from the browser through REST, R979). It is
	 * its own field because the taxonomy's REST field `eorb_folder` needs
	 * `eorb_manage_library` and refuses the upload without it.
	 *
	 * @param mixed $endpoints Routes.
	 * @return mixed
	 */
	public function upload_param( $endpoints ) {
		if ( ! is_array( $endpoints ) || ! is_array( $endpoints['/wp/v2/media'] ?? null ) ) {
			return $endpoints;
		}
		foreach ( $endpoints['/wp/v2/media'] as $index => $handler ) {
			if ( ! is_array( $handler ) || ! is_array( $handler['args'] ?? null ) ) {
				continue;
			}
			$methods = $handler['methods'] ?? '';
			$methods = is_array( $methods ) ? array_keys( array_filter( $methods ) ) : explode( ',', (string) $methods );
			if ( ! in_array( 'POST', array_map( 'trim', $methods ), true ) ) {
				continue;
			}
			$endpoints['/wp/v2/media'][ $index ]['args'][ self::UPLOAD_FIELD ] = array(
				'description'       => __( 'Folder to put the new file in.', 'editorialorbit' ),
				'type'              => 'integer',
				'minimum'           => 0,
				'sanitize_callback' => 'absint',
			);
		}

		return $endpoints;
	}

	/**
	 * `rest_after_insert_attachment`: file a REST upload in the folder it names, with the
	 * plupload path's rules.
	 *
	 * @param mixed $attachment Attachment.
	 * @param mixed $request    Request.
	 * @param mixed $creating   Whether it was created.
	 */
	public function file_rest_upload( $attachment, $request, $creating ): void {
		if ( true !== $creating || ! $attachment instanceof \WP_Post || ! $request instanceof WP_REST_Request ) {
			return;
		}
		$this->file_in_folder( (int) $attachment->ID, absint( $request->get_param( self::UPLOAD_FIELD ) ) );
	}

	/**
	 * Put a new upload in a folder. A folder that doesn't exist, or a person who can't
	 * upload, is ignored: the file is still added, unfiled.
	 *
	 * @param int $attachment_id Attachment.
	 * @param int $folder        Folder term ID.
	 */
	private function file_in_folder( int $attachment_id, int $folder ): void {
		if ( $folder > 0 && $attachment_id > 0 && null !== $this->folders->find( $folder ) && current_user_can( 'upload_files' ) ) {
			wp_set_object_terms( $attachment_id, array( $folder ), FolderTaxonomy::TAXONOMY, false );
		}
	}

	/**
	 * Add our filters to query args.
	 *
	 * @param array<string, mixed> $args  Query args.
	 * @param array<string, mixed> $input Raw filter input.
	 * @return array<string, mixed>
	 */
	public function apply( array $args, array $input ): array {
		$tax_query = is_array( $args['tax_query'] ?? null ) ? $args['tax_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- folder filter.

		$folder = $input['eorb_folder'] ?? null;
		if ( 'unfiled' === $folder || '0' === $folder || 0 === $folder ) {
			$tax_query[] = array(
				'taxonomy' => FolderTaxonomy::TAXONOMY,
				'operator' => 'NOT EXISTS',
			);
		} elseif ( is_numeric( $folder ) && (int) $folder > 0 ) {
			$subfolders  = in_array( (string) ( $input['eorb_subfolders'] ?? '0' ), array( '1', 'true' ), true );
			$tax_query[] = array(
				'taxonomy'         => FolderTaxonomy::TAXONOMY,
				'field'            => 'term_id',
				'terms'            => array( (int) $folder ),
				'include_children' => $subfolders,
			);
		}

		$label = is_string( $input['eorb_label'] ?? null ) ? $input['eorb_label'] : '';
		if ( 1 === preg_match( '/^(eorb_lbl_[a-z0-9_]+|category|post_tag):(\d+)$/', $label, $m ) && taxonomy_exists( $m[1] ) && is_object_in_taxonomy( 'attachment', $m[1] ) ) {
			$tax_query[] = array(
				'taxonomy' => $m[1],
				'field'    => 'term_id',
				'terms'    => array( (int) $m[2] ),
			);
		}

		if ( array() !== $tax_query ) {
			$args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- folder filter.
		}

		$today  = current_datetime()->format( 'Y-m-d' );
		$filter = array(
			'archived'    => 'exclude',
			'today'       => $today,
			'expiring_to' => current_datetime()->modify( '+' . self::EXPIRING_DAYS . ' days' )->format( 'Y-m-d' ),
		);
		switch ( is_string( $input['eorb_status'] ?? null ) ? $input['eorb_status'] : '' ) {
			case 'archived':
				$filter['archived'] = 'only';
				break;
			case 'expired':
				$filter['expiry'] = 'expired';
				break;
			case 'expiring':
				$filter['expiry'] = 'expiring';
				break;
			case 'no_expiry':
				$filter['expiry'] = 'none';
				break;
			case 'missing_labels':
				$filter['missing_labels'] = true;
				break;
		}
		if ( is_string( $input['eorb_rights'] ?? null ) && in_array( $input['eorb_rights'], AssetMetaRepository::RIGHTS, true ) ) {
			$filter['rights'] = $input['eorb_rights'];
		}

		$args[ self::QUERY_VAR ] = $filter;

		return $args;
	}
}
