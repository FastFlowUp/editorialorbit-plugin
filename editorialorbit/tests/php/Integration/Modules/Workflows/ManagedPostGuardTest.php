<?php
/**
 * Gutenberg is locked for managed posts (M1-T89, EO-WF-030).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use EditorialOrbit\Modules\Workflows\Editor\ManagedPostGuard;
use EditorialOrbit\Modules\Workflows\Editor\ManagedPostNotice;
use EditorialOrbit\Modules\Workflows\Editor\ManagedPostsList;
use EditorialOrbit\Plugin;
use EditorialOrbit\Support\Url;
use RuntimeException;
use WP_Admin_Bar;
use WP_Error;
use WP_REST_Request;

/**
 * Edit links open the task page, `post.php` shows the notice instead of the editor, REST and
 * XML-RPC content writes are refused with `409 eorb_managed_post` and logged, and Quick Edit
 * (any other write) keeps the stored text while status, date and terms still change.
 *
 * @covers TC-WF-030
 * @covers TC-WF-030b
 * @covers TC-WF-030c
 * @covers TC-WF-030d
 * @covers TC-WF-032d
 */
final class ManagedPostGuardTest extends WorkflowsTestCase {

	/**
	 * The managed post's task.
	 *
	 * @var int
	 */
	private int $task_id = 0;

	public function tear_down(): void {
		remove_all_filters( 'eorb_is_managed_post' );
		parent::tear_down();
	}

	public function test_edit_links_open_the_write_tab(): void {
		$post_id = $this->managed_post();
		$url     = Url::task( $this->task_id, 'write' );

		$this->assertTrue( $this->guard()->is_managed( $post_id ) );
		$this->assertSame( $url, get_edit_post_link( $post_id, 'raw' ) );
		$this->assertSame( esc_url( $url ), get_edit_post_link( $post_id ) );

		$plain = self::factory()->post->create();
		$this->assertStringContainsString( 'post.php?post=' . $plain, (string) get_edit_post_link( $plain, 'raw' ), 'Other posts edit as usual.' );

		$actions = $this->list()->row_actions(
			array(
				'edit'                 => '<a href="post.php">Edit</a>',
				'inline hide-if-no-js' => 'Quick Edit',
			),
			get_post( $post_id )
		);
		$this->assertStringContainsString( 'Edit in EditorialOrbit', $actions['edit'] );
		$this->assertStringContainsString( esc_url( $url ), $actions['edit'] );
		$this->assertArrayHasKey( 'inline hide-if-no-js', $actions, 'Quick Edit stays.' );

		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$bar = new WP_Admin_Bar();
		$bar->add_node(
			array(
				'id'    => 'edit',
				'title' => 'Edit Post',
				'href'  => (string) get_edit_post_link( $post_id ),
			)
		);
		$this->guard()->admin_bar_menu( $bar );
		$this->assertSame( 'Edit in EditorialOrbit', $bar->get_node( 'edit' )->title );
	}

	public function test_people_who_cant_view_the_task_keep_post_php(): void {
		$post_id = $this->managed_post();
		add_filter( 'map_meta_cap', array( $this, 'deny_view_task' ), 10, 2 );

		$this->assertNull( $this->guard()->write_url( $post_id ) );
		$this->assertStringContainsString( 'post.php?post=' . $post_id, (string) get_edit_post_link( $post_id, 'raw' ) );
	}

	/**
	 * `map_meta_cap`: nobody may view tasks.
	 *
	 * @param mixed $caps Primitive caps.
	 * @param mixed $cap  Meta cap.
	 * @return mixed
	 */
	public function deny_view_task( $caps, $cap ) {
		return 'eorb_view_task' === $cap ? array( 'do_not_allow' ) : $caps;
	}

	public function test_detached_and_filtered_posts_are_not_managed(): void {
		$post_id = $this->managed_post();

		update_post_meta( $post_id, ManagedPostGuard::DETACHED_META, (string) wp_json_encode( array( 'by' => 1 ) ) );
		$this->assertFalse( $this->guard()->is_managed( $post_id ) );
		$this->assertStringContainsString( 'post.php?post=' . $post_id, (string) get_edit_post_link( $post_id, 'raw' ) );
		delete_post_meta( $post_id, ManagedPostGuard::DETACHED_META );

		add_filter( 'eorb_is_managed_post', '__return_false' );
		$this->assertFalse( $this->guard()->is_managed( $post_id ) );
	}

	/**
	 * Run a callback with an address, and return where it left for.
	 *
	 * @param array<string, string> $get  Address arguments.
	 * @param string                $what `load` (post.php) or `open` (the notice's page).
	 */
	private function leaves_for( array $get, string $what ): string {
		$left   = '';
		$notice = new ManagedPostNotice(
			$this->guard(),
			null,
			static function ( string $url ) use ( &$left ): void {
				$left = $url;
			}
		);
		$_GET   = $get;
		try {
			$notice->$what();
		} finally {
			$_GET = array();
		}

		return $left;
	}

	/**
	 * The notice's page, as WordPress prints it between its own header and footer.
	 *
	 * @param int $post_id Post.
	 */
	private function page_of( int $post_id ): string {
		$_GET = array( 'post' => (string) $post_id );
		ob_start();
		try {
			( new ManagedPostNotice( $this->guard(), null ) )->page();
		} finally {
			$_GET = array();
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	public function test_post_php_opens_the_notice_instead_of_the_editor(): void {
		$post_id = $this->managed_post();
		$plain   = self::factory()->post->create();
		$this->sign_in( 'administrator' );

		$edit = static fn( int $id ): array => array(
			'action' => 'edit',
			'post'   => (string) $id,
		);
		$this->assertSame( admin_url( 'admin.php?page=eorb-managed-post&post=' . $post_id ), $this->leaves_for( $edit( $post_id ), 'load' ) );
		$this->assertSame( '', $this->leaves_for( $edit( $plain ), 'load' ), 'Other posts open their editor.' );
		$this->assertSame( '', $this->leaves_for( array( 'post' => (string) $post_id ), 'load' ), 'Only the edit screen is replaced.' );
		$this->assertStringContainsString( 'post.php?post=' . $plain . '&action=edit', $this->leaves_for( array( 'post' => (string) $plain ), 'open' ), 'A post moved to WordPress goes on to its editor.' );

		$notice = new ManagedPostNotice( $this->guard(), null, static function (): void {} );
		ob_start();
		$this->assertTrue( $notice->replace_editor( false, get_post( $post_id ) ), 'WP_Screen learns there is no editor.' );
		$this->assertSame( '', (string) ob_get_clean() );
		$this->assertFalse( $notice->replace_editor( false, get_post( $plain ) ), 'Other posts keep their editor.' );

		$html = $this->page_of( $post_id );
		$this->assertStringContainsString( 'Managed in EditorialOrbit', $html );
		$this->assertStringContainsString( 'This post is edited in EditorialOrbit', $html );
		$this->assertStringContainsString( esc_url( Url::task( $this->task_id, 'write' ) ), $html );
		$this->assertStringContainsString( 'Open in EditorialOrbit', $html );
		$this->assertStringContainsString( 'Edit in WordPress instead', $html, 'Administrators may move it to WordPress.' );
		$this->assertStringContainsString( 'id="eo-managed-post"', $html );

		$data = $notice->data( get_post( $post_id ) );
		$this->assertNotNull( $data['summary'] );
		$this->assertSame( 'Q4 pricing explainer', $data['summary']['title'] );
	}

	public function test_the_notice_page_needs_edit_rights_on_the_post(): void {
		$post_id = $this->managed_post();
		$this->sign_in( 'subscriber' );
		$this->assertSame(
			'',
			$this->leaves_for(
				array(
					'action' => 'edit',
					'post'   => (string) $post_id,
				),
				'load'
			)
		);
		$this->expectException( \WPDieException::class );
		$this->page_of( $post_id );
	}

	public function test_the_notice_page_refuses_before_any_output(): void {
		$post_id = $this->managed_post();
		$this->sign_in( 'subscriber' );
		foreach ( array( array( 'post' => (string) $post_id ), array() ) as $query ) {
			$code   = 0;
			$filter = static function () use ( &$code ): callable {
				return static function ( $message, $title, $args ) use ( &$code ): void {
					$code = (int) ( $args['response'] ?? 0 );
					throw new \WPDieException( 'refused' );
				};
			};
			add_filter( 'wp_die_handler', $filter, 99 );
			try {
				$this->leaves_for( $query, 'open' );
			} catch ( \WPDieException $e ) {
				$this->assertSame( 'refused', $e->getMessage() );
			} finally {
				remove_filter( 'wp_die_handler', $filter, 99 );
				$_GET = array();
			}
			$this->assertSame( 403, $code, 'Refused on load-{page}, while the status can still be sent.' );
		}
	}

	public function test_the_notice_page_is_registered_and_hidden(): void {
		global $submenu;
		$this->sign_in( 'administrator' );
		$menu    = $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
		( new ManagedPostNotice( $this->guard(), null ) )->register();
		$this->assertArrayNotHasKey( 'eorb-home', $submenu );
		$this->assertNotFalse( has_action( 'load-admin_page_eorb-managed-post' ) );
		$submenu = $menu; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- as it was.
	}

	public function test_editors_get_no_detach_link_and_outsiders_no_summary(): void {
		$post_id = $this->managed_post();
		$notice  = new ManagedPostNotice( $this->guard(), null, static function (): void {} );

		$this->sign_in( 'editor' );
		$data = $notice->data( get_post( $post_id ) );
		$this->assertFalse( $data['canDetach'] );
		$this->assertNull( $data['detachUrl'] );
		ob_start();
		$notice->render( get_post( $post_id ) );
		$this->assertStringNotContainsString( 'Edit in WordPress instead', (string) ob_get_clean() );

		$this->sign_in( 'subscriber' );
		$data = $notice->data( get_post( $post_id ) );
		$this->assertNull( $data['summary'] );
		$this->assertNull( $data['taskUrl'] );
	}

	public function test_a_deleted_task_says_so(): void {
		global $wpdb;

		$post_id = $this->managed_post();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up: the task row is gone.
		$wpdb->delete( $wpdb->prefix . 'eorb_tasks', array( 'id' => $this->task_id ) );
		$this->sign_in( 'administrator' );

		$html = $this->page_of( $post_id );

		$this->assertStringContainsString( 'task was deleted', $html );
		$this->assertStringNotContainsString( 'Open in EditorialOrbit', $html );
	}

	public function test_rest_content_writes_are_refused_and_logged(): void {
		$post_id = $this->managed_post();
		$before  = get_post( $post_id );
		$this->sign_in( 'administrator' );

		$response = $this->wp_v2( $post_id, array( 'content' => '<!-- wp:paragraph --><p>Changed in Gutenberg</p><!-- /wp:paragraph -->' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'eorb_managed_post', $response->get_data()['code'] );
		$this->assertSame( $before->post_content, get_post( $post_id )->post_content );
		$this->assertContains( 'content.write_refused', $this->actions( $this->task_id ) );

		$response = $this->wp_v2( $post_id, array( 'title' => 'Renamed elsewhere' ) );
		$this->assertSame( 409, $response->get_status() );

		$response = $this->wp_v2(
			$post_id,
			array(
				'content' => $before->post_content,
				'date'    => '2030-01-02T10:00:00',
			)
		);
		$this->assertSame( 200, $response->get_status(), 'Same content plus other fields is fine.' );
		$this->assertSame( '2030-01-02 10:00:00', get_post( $post_id )->post_date );
	}

	public function test_xmlrpc_content_edits_are_refused(): void {
		$post_id = $this->managed_post();
		$this->sign_in( 'administrator' );

		$error = $this->guard()->xmlrpc_refusal( 'wp.editPost', array( 1, 'admin', 'pw', $post_id, array( 'post_content' => 'From a desktop app' ) ) );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'eorb_managed_post', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );

		$this->assertInstanceOf( WP_Error::class, $this->guard()->xmlrpc_refusal( 'metaWeblog.editPost', array( $post_id, 'admin', 'pw', array( 'description' => 'Other' ) ) ) );
		$this->assertInstanceOf( WP_Error::class, $this->guard()->xmlrpc_refusal( 'blogger.editPost', array( '', $post_id, 'admin', 'pw', 'Other', 1 ) ) );
		$this->assertNull( $this->guard()->xmlrpc_refusal( 'wp.editPost', array( 1, 'admin', 'pw', $post_id, array( 'post_status' => 'draft' ) ) ), 'Non-content edits go on.' );

		$server = new class() {
			/**
			 * The fault sent.
			 *
			 * @param \IXR_Error $error Fault.
			 * @throws RuntimeException Always: the real server stops here.
			 */
			public function error( $error ): void {
				throw new RuntimeException( (string) $error->code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test double.
			}
		};
		require_once ABSPATH . WPINC . '/class-IXR.php';
		try {
			$this->guard()->xmlrpc_call( 'wp.editPost', array( 1, 'admin', 'pw', $post_id, array( 'post_title' => 'New' ) ), $server );
			$this->fail( 'The XML-RPC call should be answered with a fault.' );
		} catch ( RuntimeException $fault ) {
			$this->assertSame( '409', $fault->getMessage() );
		}
		$this->assertSame( 'Q4 pricing explainer', get_post( $post_id )->post_title );
	}

	public function test_quick_edit_changes_only_non_content_fields(): void {
		$post_id = $this->managed_post();
		$before  = get_post( $post_id );
		$this->sign_in( 'administrator' );
		$tag = 'pricing';
		$cat = self::factory()->category->create( array( 'name' => 'Product' ) );

		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_title'    => 'Quick-edited title',
				'post_content'  => 'Quick-edited content',
				'post_excerpt'  => 'Quick-edited excerpt',
				'post_date'     => '2031-03-04 09:00:00',
				'edit_date'     => true,
				'post_category' => array( $cat ),
				'tags_input'    => array( $tag ),
			)
		);

		$after = get_post( $post_id );
		$this->assertSame( $before->post_title, $after->post_title );
		$this->assertSame( $before->post_content, $after->post_content );
		$this->assertSame( $before->post_excerpt, $after->post_excerpt );
		$this->assertSame( '2031-03-04 09:00:00', $after->post_date );
		$this->assertTrue( has_tag( $tag, $post_id ) );
		$this->assertTrue( in_category( $cat, $post_id ) );

		ob_start();
		$this->list()->inline_data( $after );
		$this->assertStringContainsString( 'eorb_managed', (string) ob_get_clean(), 'Quick Edit hides the title and slug of this row.' );
	}

	public function test_the_editor_still_writes_the_post(): void {
		$post_id = $this->managed_post();

		$response = $this->call(
			'PUT',
			'/tasks/' . $this->task_id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'heading' ),
				'expected_version' => 2,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertStringContainsString( 'wp:heading', get_post( $post_id )->post_content );
	}

	public function test_the_column_says_managed(): void {
		$post_id = $this->managed_post();

		$this->assertStringContainsString( 'Managed', $this->list()->column_text( $post_id ) );
		$this->assertSame( '', $this->list()->column_text( self::factory()->post->create() ) );
	}

	/**
	 * A post written by the EditorialOrbit editor (signed in as an editor).
	 */
	private function managed_post(): int {
		$this->sign_in( 'editor' );
		$this->task_id = $this->make_task();

		$response = $this->call(
			'PUT',
			'/tasks/' . $this->task_id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'excerpt'          => 'A short summary.',
				'expected_version' => 1,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$post_id = (int) $this->task( $this->task_id )->post_id;
		$this->assertSame( '1', get_post_meta( $post_id, ContentSync::MANAGED_META, true ) );

		return $post_id;
	}

	/**
	 * `POST /wp/v2/posts/{id}`.
	 *
	 * @param int                  $post_id Post.
	 * @param array<string, mixed> $body    Fields.
	 */
	private function wp_v2( int $post_id, array $body ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The guard in use.
	 */
	private function guard(): ManagedPostGuard {
		return Plugin::instance()->container()->get( ManagedPostGuard::class );
	}

	/**
	 * The list helpers in use.
	 */
	private function list(): ManagedPostsList {
		return Plugin::instance()->container()->get( ManagedPostsList::class );
	}
}
