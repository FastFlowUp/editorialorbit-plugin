<?php
/**
 * Folders, filing and filtering (EO-LIB-001, EO-LIB-002).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Library;

use EditorialOrbit\Modules\Library\Folders\FolderTaxonomy;
use EditorialOrbit\Modules\Library\Folders\MediaModalFilters;
use WP_Query;
use WP_REST_Request;

/**
 * Folder routes and the media query filters.
 */
final class FoldersTest extends LibraryTestCase {

	/**
	 * Create a folder through REST.
	 *
	 * @param string $name   Name.
	 * @param int    $parent Parent.
	 */
	private function make( string $name, int $parent = 0 ): int { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- descriptive parameter name.
		$response = $this->call(
			'POST',
			'/folders',
			array(
				'name'   => $name,
				'parent' => $parent,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (int) $response->get_data()['id'];
	}

	/**
	 * A folder at level 5 is fine; a sixth level is refused.
	 *
	 * @covers TC-LIB-001b
	 */
	public function test_folders_go_five_levels_deep(): void {
		$this->sign_in( 'editor' );
		$parent = 0;
		for ( $level = 1; $level <= 5; $level++ ) {
			$parent = $this->make( 'Level ' . $level, $parent );
		}

		$response = $this->call(
			'POST',
			'/folders',
			array(
				'name'   => 'Level 6',
				'parent' => $parent,
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_folder_depth', $response->as_error()->get_error_code() );
	}

	/**
	 * Names are unique per level, including renames.
	 *
	 * @covers TC-LIB-001c
	 */
	public function test_names_are_unique_per_level(): void {
		$this->sign_in( 'editor' );
		$this->make( 'Brand' );
		$campaigns = $this->make( 'Campaigns' );

		$again = $this->call( 'POST', '/folders', array( 'name' => 'brand' ) );
		$this->assertSame( 400, $again->get_status() );
		$this->assertSame( 'eorb_folder_exists', $again->as_error()->get_error_code() );

		$this->make( 'Brand', $campaigns );

		$rename = $this->call( 'PATCH', '/folders/' . $campaigns, array( 'name' => 'Brand' ) );
		$this->assertSame( 400, $rename->get_status() );
		$this->assertSame( 'eorb_folder_exists', $rename->as_error()->get_error_code() );
	}

	/**
	 * Deleting a folder moves its files to the parent, or Unfiled at the top.
	 *
	 * @covers TC-LIB-001d
	 */
	public function test_deleting_moves_files_up(): void {
		$this->sign_in( 'editor' );
		$campaigns = $this->make( 'Campaigns' );
		$launch    = $this->make( 'Q4 Launch', $campaigns );
		$files     = array( $this->attachment( 'a.png' ), $this->attachment( 'b.png' ) );
		$this->call(
			'POST',
			'/assets/move',
			array(
				'ids'       => $files,
				'folder_id' => $launch,
			)
		);

		$response = $this->call( 'DELETE', '/folders/' . $launch );
		$this->assertSame(
			array(
				'deleted' => true,
				'moved'   => 2,
			),
			$response->get_data()
		);
		$this->assertSame( $campaigns, $this->folders()->folder_of( $files[0] ) );
		$this->assertNotNull( get_post( $files[0] ), 'Attachment rows stay.' );

		$this->call( 'DELETE', '/folders/' . $campaigns );
		$this->assertSame( 0, $this->folders()->folder_of( $files[1] ), 'A root folder\'s files go to Unfiled.' );
	}

	/**
	 * An author can read the tree but not change it; a subscriber can't read it.
	 *
	 * @covers TC-LIB-001f
	 * @covers TC-LIB-001g
	 */
	public function test_permissions(): void {
		$this->sign_in( 'editor' );
		$folder = $this->make( 'Brand' );

		$this->sign_in( 'author' );
		$this->assertSame( 200, $this->call( 'GET', '/folders' )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/folders', array( 'name' => 'Mine' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'PATCH', '/folders/' . $folder, array( 'name' => 'X' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'DELETE', '/folders/' . $folder )->get_status() );

		$this->sign_in( 'subscriber' );
		$this->assertSame( 403, $this->call( 'GET', '/folders' )->get_status() );
	}

	/**
	 * Cookie auth without a nonce creates nothing.
	 *
	 * @covers TC-LIB-001h
	 */
	public function test_cookie_without_nonce_is_refused(): void {
		$this->sign_in( 'administrator' );
		$request = new WP_REST_Request( 'POST', '/editorialorbit/v1/folders' );
		$request->set_body_params( array( 'name' => 'Sneaky' ) );
		// Cookie auth without X-WP-Nonce: core's check makes the request anonymous.
		$GLOBALS['wp_rest_auth_cookie'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		rest_cookie_check_errors( null );
		unset( $GLOBALS['wp_rest_auth_cookie'] );
		$response = rest_get_server()->dispatch( $request );

		$this->assertContains( $response->get_status(), array( 401, 403 ) );
		$this->assertSame(
			array(),
			get_terms(
				array(
					'taxonomy'   => FolderTaxonomy::TAXONOMY,
					'hide_empty' => false,
				)
			)
		);
	}

	/**
	 * Move: 500 at most; the answer carries the new counts.
	 *
	 * @covers TC-LIB-002b
	 */
	public function test_move_limit_and_counts(): void {
		$this->sign_in( 'editor' );
		$folder = $this->make( 'Q4 Launch' );

		$too_many = $this->call(
			'POST',
			'/assets/move',
			array(
				'ids'       => range( 1, 501 ),
				'folder_id' => $folder,
			)
		);
		$this->assertSame( 400, $too_many->get_status() );

		$files    = array( $this->attachment( 'a.png' ), $this->attachment( 'b.png' ), $this->attachment( 'c.png' ) );
		$response = $this->call(
			'POST',
			'/assets/move',
			array(
				'ids'       => $files,
				'folder_id' => $folder,
			)
		);
		$this->assertSame( 3, $response->get_data()['moved'] );
		$this->assertSame( 3, $response->get_data()['counts'][ $folder ] );
	}

	/**
	 * "Include subfolders" in the modal query (core query-attachments with eorb_folder).
	 *
	 * @covers TC-LIB-002c
	 * @covers TC-LIB-002d
	 */
	public function test_modal_filter_with_and_without_subfolders(): void {
		$this->sign_in( 'editor' );
		$campaigns = $this->make( 'Campaigns' );
		$child     = $this->make( 'Q4 Launch', $campaigns );
		$this->folders()->move( array( $this->attachment( 'a.png' ), $this->attachment( 'b.png' ) ), $campaigns );
		$this->folders()->move( array( $this->attachment( 'c.png' ), $this->attachment( 'd.png' ), $this->attachment( 'e.png' ) ), $child );
		$this->attachment( 'unfiled.png' );

		$filters = $this->get( MediaModalFilters::class );
		$count   = static function ( array $input ) use ( $filters ): int {
			$args = $filters->apply(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => -1,
				),
				$input
			);
			return count( ( new WP_Query( $args ) )->posts );
		};

		$this->assertSame( 2, $count( array( 'eorb_folder' => (string) $campaigns ) ) );
		$this->assertSame(
			5,
			$count(
				array(
					'eorb_folder'     => (string) $campaigns,
					'eorb_subfolders' => '1',
				)
			)
		);
		$this->assertSame( 1, $count( array( 'eorb_folder' => 'unfiled' ) ) );

		$_REQUEST['query'] = array( 'eorb_folder' => (string) $child );
		$args              = apply_filters( 'ajax_query_attachments_args', array( 'post_type' => 'attachment' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		unset( $_REQUEST['query'] );
		$this->assertSame( array( $child ), $args['tax_query'][0]['terms'] );
	}

	/**
	 * An upload sent with a folder is filed in it.
	 *
	 * @covers TC-LIB-002e
	 */
	public function test_upload_is_filed_in_the_selected_folder(): void {
		$this->sign_in( 'editor' );
		$folder = $this->make( 'Screenshots' );

		$_REQUEST['eorb_folder'] = (string) $folder;
		$id                      = $this->attachment( 'new.png' );
		unset( $_REQUEST['eorb_folder'] );

		$this->assertSame( $folder, $this->folders()->folder_of( $id ) );
	}

	/**
	 * WordPress 7.1+ uploads through `POST /wp/v2/media`: `eorb_upload_folder` files the
	 * upload; a folder that doesn't exist is ignored, not refused (R979).
	 *
	 * @covers TC-LIB-002e
	 */
	public function test_rest_upload_is_filed_in_the_folder_it_names(): void {
		$this->sign_in( 'editor' );
		$folder = $this->make( 'Screenshots' );
		$upload = function ( string $name, int $to ): array {
			$request = new WP_REST_Request( 'POST', '/wp/v2/media' );
			$request->set_header( 'Content-Type', 'image/jpeg' );
			$request->set_header( 'Content-Disposition', 'attachment; filename="' . $name . '"' );
			$request->set_body( (string) file_get_contents( DIR_TESTDATA . '/images/canola.jpg' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
			$request->set_param( MediaModalFilters::UPLOAD_FIELD, $to );
			$response = rest_get_server()->dispatch( $request );

			return array( $response->get_status(), (int) ( $response->get_data()['id'] ?? 0 ), $response->get_data() );
		};

		list( $status, $id, $data ) = $upload( 'into-folder.jpg', $folder );
		$this->assertSame( 201, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( $folder, $this->folders()->folder_of( $id ) );

		list( $status, $id, $data ) = $upload( 'no-such-folder.jpg', 987654 );
		$this->assertSame( 201, $status, (string) wp_json_encode( $data ) );
		$this->assertSame( 0, (int) $this->folders()->folder_of( $id ) );
	}

	/**
	 * `upload.php?item={id}` opens File details in the grid even when the person's Media
	 * Library is in list view, without changing their saved view; `mode` given wins.
	 *
	 * @covers TC-IMG-004c
	 */
	public function test_a_details_link_opens_the_grid(): void {
		$user = $this->sign_in( 'editor' );
		update_user_option( $user, 'media_library_mode', 'list' );
		$filters = $this->get( MediaModalFilters::class );

		$_GET = array(
			'mode' => 'list',
			'item' => '12',
		);
		$filters->details_in_grid();
		$this->assertSame( 'list', get_user_option( 'media_library_mode', $user ) );

		$_GET = array( 'item' => '12' );
		$filters->details_in_grid();
		$_GET = array();
		$this->assertSame( 'grid', get_user_option( 'media_library_mode', $user ) );
		$this->assertSame( 'list', get_user_meta( $user, $GLOBALS['wpdb']->get_blog_prefix() . 'media_library_mode', true ) );
		remove_all_filters( 'get_user_option_media_library_mode' );
	}

	/**
	 * Folder terms stay when Library is off (LIB rules 1 and 3).
	 *
	 * @covers TC-LIB-001j
	 * @covers TC-LIB-001k
	 */
	public function test_terms_are_kept_in_the_database(): void {
		$this->sign_in( 'editor' );
		$folder = $this->make( 'Brand' );
		$file   = $this->attachment( 'kept.png' );
		$this->folders()->move( array( $file ), $folder );

		// Library off unregisters nothing stored: the term and its relationship are plain rows.
		$this->assertSame( array( $folder ), array_map( 'intval', wp_get_object_terms( $file, FolderTaxonomy::TAXONOMY, array( 'fields' => 'ids' ) ) ) );
		$this->assertSame( 'kept.png', get_post_meta( $file, '_wp_attached_file', true ) );
	}

	/**
	 * The Media Library's list view gets the folder pane too, though WordPress calls
	 * `wp_enqueue_media()` only for the grid (found by the e2e spec lib/folders.spec.js).
	 *
	 * @covers TC-LIB-001
	 */
	public function test_list_view_loads_the_folder_pane(): void {
		global $pagenow;
		$this->sign_in( 'editor' );
		$was     = $pagenow;
		$pagenow = 'upload.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the screen under test.
		set_current_screen( 'upload' );
		wp_dequeue_script( 'editorialorbit-media-folders' );

		do_action( 'load-upload.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.

		$pagenow = $was; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore.
		$this->assertTrue( wp_script_is( 'editorialorbit-media-folders', 'enqueued' ) );
		$this->assertStringContainsString( '"screen":"library"', implode( '', (array) wp_scripts()->get_data( 'editorialorbit-media-folders', 'before' ) ) );
	}
}
