<?php
/**
 * Notification routes, the admin bar bell and the profile section (M1-T14 back end, M1-T15).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Notifications;

use EditorialOrbit\Core\Notifications\AdminBarItem;
use EditorialOrbit\Core\Notifications\ToolbarPreference;
use EditorialOrbit\Core\Notifications\NotificationRepository;
use EditorialOrbit\Core\Notifications\NotificationsServiceProvider;
use EditorialOrbit\Core\Notifications\ProfileSection;
use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Activity\ActivityControllerTest;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;
use WP_Admin_Bar;

/**
 * EO-CORE-009, EO-CORE-010.
 */
final class NotificationsControllerTest extends RestTestCase {

	/**
	 * Writer.
	 *
	 * @var int
	 */
	private int $writer;

	/**
	 * Second writer.
	 *
	 * @var int
	 */
	private int $writer2;

	/**
	 * Editor (actor).
	 *
	 * @var int
	 */
	private int $editor;

	public function set_up(): void {
		parent::set_up();
		// Hooks are restored after each test, so boot the provider again (it is added only once).
		ActivityControllerTest::boot_providers( array( NotificationsServiceProvider::class ) );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->writer  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->writer2 = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->editor  = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Priya Editor',
			)
		);
	}

	/**
	 * Signed out: 401.
	 *
	 * @covers TC-CORE-009i
	 */
	public function test_signed_out_gets_401(): void {
		$response = $this->call( 'GET', '/notifications' );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
		$this->assertSame( 401, $this->call( 'POST', '/notifications/read-all' )->get_status() );
		$this->assertSame( 401, $this->call( 'POST', '/notifications/1/read' )->get_status() );
	}

	/**
	 * The list feeds the drawer: newest first, filled copy, unread header, Unread and All;
	 * each item carries its task reference and the heading `TSK-41 · Launch post` (R172).
	 *
	 * @covers TC-CORE-009
	 * @covers TC-CORE-009o
	 */
	public function test_list_newest_first_with_unread_header(): void {
		$first  = $this->add( $this->writer, 'assigned', array( 'step' => 'Draft' ) );
		$second = $this->add( $this->writer, 'approved' );
		$this->repository()->mark_read( $first, $this->writer );
		$this->add( $this->writer2, 'approved' );
		wp_set_current_user( $this->writer );

		$all = $this->call( 'GET', '/notifications' );
		$this->assertSame( 200, $all->get_status() );
		$this->assertSame( array( $second, $first ), array_column( $all->get_data(), 'id' ) );
		$this->assertSame( '1', $all->get_headers()['X-EO-Unread'] );
		$this->assertSame( '2', $all->get_headers()['X-WP-Total'] );

		$item = $all->get_data()[1];
		$this->assertSame( 'assigned', $item['event_type'] );
		$this->assertSame( 'Priya Editor gave you "Launch post" (Draft)', $item['title'] );
		$this->assertStringEndsWith( 'admin.php?page=eorb-task&id=41', $item['link'] );
		$this->assertSame( $this->editor, $item['actor']['id'] );
		$this->assertSame( 41, $item['task_id'] );
		$this->assertSame( 'Launch post', $item['task_title'] );
		$this->assertSame( 'TSK-41', $item['ref'] );
		$this->assertSame( 'TSK-41 · Launch post', $item['heading'] );
		$this->assertNotNull( $item['read_at'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T/', $item['created_at'] );

		$unread = $this->call( 'GET', '/notifications', array( 'status' => 'unread' ) );
		$this->assertSame( array( $second ), array_column( $unread->get_data(), 'id' ) );
	}

	/**
	 * Campaign notifications sit under `CPN-3 · Launch week`; admin alerts about neither have no
	 * reference or heading (R172).
	 *
	 * @covers TC-CORE-009o
	 */
	public function test_campaign_and_admin_items_carry_their_reference(): void {
		$campaign = $this->repository()->insert(
			array(
				'user_id'     => $this->writer,
				'event_type'  => 'campaign_health_changed',
				'object_type' => 'campaign',
				'object_id'   => 3,
				'actor_id'    => 0,
				'data'        => array(
					'campaign' => 'Launch week',
					'health'   => 'At risk',
				),
				'link'        => 'admin.php?page=eorb-campaigns&campaign=3',
			)
		);
		$alert    = $this->repository()->insert(
			array(
				'user_id'    => $this->writer,
				'event_type' => 'import_finished',
				'actor_id'   => 0,
				'data'       => array(
					'created' => '3',
					'failed'  => '0',
				),
				'link'       => 'admin.php?page=eorb-settings',
			)
		);
		wp_set_current_user( $this->writer );

		$items = array_column( $this->call( 'GET', '/notifications' )->get_data(), null, 'id' );

		$this->assertSame( 'CPN-3', $items[ $campaign ]['ref'] );
		$this->assertSame( 'CPN-3 · Launch week', $items[ $campaign ]['heading'] );
		$this->assertNull( $items[ $campaign ]['task_id'] );
		$this->assertNull( $items[ $alert ]['ref'] );
		$this->assertNull( $items[ $alert ]['heading'] );
	}

	/**
	 * The Mentions tab (R139): `type=mentions` lists `mentioned` and `comment_reply` only, read
	 * or not; the bell header still counts every kind.
	 *
	 * @covers TC-CORE-009n
	 */
	public function test_mentions_type_lists_mentions_and_replies(): void {
		$mention = $this->add( $this->writer, 'mentioned' );
		$reply   = $this->add( $this->writer, 'comment_reply' );
		$this->add( $this->writer, 'assigned', array( 'step' => 'Draft' ) );
		$this->repository()->mark_read( $reply, $this->writer );
		wp_set_current_user( $this->writer );

		$mentions = $this->call( 'GET', '/notifications', array( 'type' => 'mentions' ) );
		$this->assertSame( 200, $mentions->get_status() );
		$this->assertSame( array( $reply, $mention ), array_column( $mentions->get_data(), 'id' ) );
		$this->assertSame( '2', $mentions->get_headers()['X-WP-Total'] );
		$this->assertSame( '2', $mentions->get_headers()['X-EO-Unread'] );

		$unread = $this->call(
			'GET',
			'/notifications',
			array(
				'type'   => 'mentions',
				'status' => 'unread',
			)
		);
		$this->assertSame( array( $mention ), array_column( $unread->get_data(), 'id' ) );

		$this->assertSame( 400, $this->call( 'GET', '/notifications', array( 'type' => 'assigned' ) )->get_status() );
	}

	/**
	 * Opening one marks it read; the count drops by one; the link is the task page.
	 *
	 * @covers TC-CORE-009c
	 */
	public function test_mark_one_read(): void {
		$id = $this->add( $this->writer, 'approved' );
		$this->add( $this->writer, 'mentioned' );
		wp_set_current_user( $this->writer );

		$response = $this->call( 'POST', '/notifications/' . $id . '/read' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $id, $response->get_data()['id'] );
		$this->assertNotNull( $response->get_data()['read_at'] );
		$this->assertSame( 1, $this->repository()->unread_count( $this->writer ) );
	}

	/**
	 * Someone else's notification answers 404 and stays unread.
	 *
	 * @covers TC-CORE-009g
	 */
	public function test_someone_elses_notification_is_404(): void {
		$id = $this->add( $this->writer, 'approved' );
		wp_set_current_user( $this->writer2 );

		$response = $this->call( 'POST', '/notifications/' . $id . '/read' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'eorb_not_found', $response->get_data()['code'] );
		$this->assertNull( $this->repository()->find( $id )['read_at'] );
	}

	/**
	 * Mark all as read: `{unread: 0}`.
	 *
	 * @covers TC-CORE-009d
	 */
	public function test_mark_all_read(): void {
		$this->add( $this->writer, 'approved' );
		$this->add( $this->writer, 'mentioned' );
		$this->add( $this->writer, 'skipped' );
		$other = $this->add( $this->writer2, 'approved' );
		wp_set_current_user( $this->writer );

		$response = $this->call( 'POST', '/notifications/read-all' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'unread' => 0 ), $response->get_data() );
		$this->assertSame( 1, $this->repository()->unread_count( $this->writer2 ) );
		$this->assertNull( $this->repository()->find( $other )['read_at'] );
	}

	/**
	 * There is no Notifications page; the bell links to Home with the drawer open.
	 *
	 * @covers TC-CORE-009k
	 */
	public function test_no_notifications_page_and_bell_links_home(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		$this->assertSame( '', menu_page_url( 'eo-notifications', false ) );
		$this->assertSame( '', menu_page_url( 'eorb-notifications', false ) );
		$this->assertStringContainsString( 'page=eorb-home', AdminBarItem::fallback_url( wp_get_current_user() ) );
		$this->assertStringContainsString( 'notifications=open', AdminBarItem::fallback_url( wp_get_current_user() ) );
	}

	/**
	 * The bell shows the unread count as plain markup with a mount point for the drawer.
	 *
	 * @covers TC-CORE-009
	 */
	public function test_admin_bar_bell_shows_unread_count(): void {
		$this->add( $this->writer, 'approved' );
		$this->add( $this->writer, 'mentioned' );
		wp_set_current_user( $this->writer );

		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$bar = new WP_Admin_Bar();
		Plugin::instance()->container()->get( AdminBarItem::class )->add_node( $bar );

		$node = $bar->get_node( AdminBarItem::NODE_ID );
		$this->assert_bell_is_optional();
		$this->assertNotNull( $node );
		$this->assertStringContainsString( 'Notifications, 2 unread', $node->title );
		$this->assertStringContainsString( 'data-unread="2"', $node->title );
		$this->assertStringContainsString( 'class="eo-bell__svg"', $node->title );
		$this->assertStringNotContainsString( 'dashicons-bell', $node->title );
		$this->assertStringContainsString( 'id="eo-notifications-drawer"', $node->meta['html'] );
		$this->assertNotEmpty( $node->href );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$bar = new WP_Admin_Bar();
		Plugin::instance()->container()->get( AdminBarItem::class )->add_node( $bar );
		$this->assertNull( $bar->get_node( AdminBarItem::NODE_ID ) );
	}

	/**
	 * The drawer bundle loads on wp-admin pages that show the bell, and only there.
	 *
	 * @covers TC-CORE-009
	 */
	public function test_drawer_script_loads_with_the_bell(): void {
		if ( ! is_readable( EORB_PATH . 'build/notifications.asset.php' ) ) {
			$this->markTestSkipped( 'Run npm run build first.' );
		}
		$provider = new NotificationsServiceProvider();
		set_current_screen( 'dashboard' );

		wp_set_current_user( $this->writer );
		$provider->enqueue_drawer();
		$this->assertTrue( wp_script_is( 'editorialorbit-notifications', 'enqueued' ) );
		$this->assertContains( 'editorialorbit-ui', wp_scripts()->query( 'editorialorbit-notifications', 'registered' )->deps );
		$this->assertTrue( wp_style_is( 'editorialorbit-ui', 'enqueued' ) );

		wp_dequeue_script( 'editorialorbit-notifications' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$provider->enqueue_drawer();
		$this->assertFalse( wp_script_is( 'editorialorbit-notifications', 'enqueued' ) );

		wp_deregister_script( 'editorialorbit-notifications' );
		wp_dequeue_style( 'editorialorbit-ui' );
		set_current_screen( 'front' );
	}

	/**
	 * Profile section: renders every user event, saves only changes, keeps `gate_overridden` on.
	 *
	 * @covers TC-CORE-010b
	 * @covers TC-CORE-010f
	 */
	public function test_profile_section_saves_through_preferences(): void {
		wp_set_current_user( $this->writer );
		$section = Plugin::instance()->container()->get( ProfileSection::class );

		ob_start();
		$section->render( wp_get_current_user() );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="eo-notifications"', $html );
		$this->assertStringContainsString( 'A task is assigned to me', $html );
		$this->assertStringContainsString( ProfileSection::NONCE, $html );

		$posted = array();
		foreach ( ( new UserPreferences() )->notifications( $this->writer ) as $event => $toggle ) {
			$posted[ $event ] = array_filter(
				array(
					'in_app' => $toggle['in_app'] ? '1' : '',
					'email'  => $toggle['email'] ? '1' : '',
				)
			);
		}
		$posted['assigned'] = array( 'in_app' => '1' );
		unset( $posted['gate_overridden']['email'] );

		$_POST[ ProfileSection::NONCE ] = wp_create_nonce( ProfileSection::ACTION );
		$_POST[ ProfileSection::FIELD ] = $posted;
		$section->save( $this->writer );
		unset( $_POST[ ProfileSection::NONCE ], $_POST[ ProfileSection::FIELD ] );

		$prefs = ( new UserPreferences() )->notifications( $this->writer );
		$this->assertFalse( $prefs['assigned']['email'] );
		$this->assertTrue( $prefs['assigned']['in_app'] );
		$this->assertTrue( $prefs['gate_overridden']['email'] );
		$this->assertSame( array( 'assigned' => array( 'email' => false ) ), json_decode( (string) get_user_option( UserPreferences::NOTIFICATIONS_KEY, $this->writer ), true ) );
	}

	/**
	 * A bad nonce saves nothing.
	 */
	public function test_profile_save_needs_a_nonce(): void {
		wp_set_current_user( $this->writer );
		$_POST[ ProfileSection::NONCE ] = 'nope';
		$_POST[ ProfileSection::FIELD ] = array( 'assigned' => array( 'in_app' => '1' ) );

		Plugin::instance()->container()->get( ProfileSection::class )->save( $this->writer );
		unset( $_POST[ ProfileSection::NONCE ], $_POST[ ProfileSection::FIELD ] );

		$this->assertFalse( get_user_option( UserPreferences::NOTIFICATIONS_KEY, $this->writer ) );
	}

	/**
	 * Store a notification for task 41 from the editor.
	 *
	 * @param int                   $user_id User.
	 * @param string                $event   Event key.
	 * @param array<string, string> $vars    Extra placeholder values.
	 */
	private function add( int $user_id, string $event, array $vars = array() ): int {
		return $this->repository()->insert(
			array(
				'user_id'    => $user_id,
				'event_type' => $event,
				'task_id'    => 41,
				'actor_id'   => $this->editor,
				'data'       => $vars + array( 'task' => 'Launch post' ),
				'link'       => 'admin.php?page=eorb-task&id=41',
			)
		);
	}

	private function repository(): NotificationRepository {
		return Plugin::instance()->container()->get( NotificationRepository::class );
	}

	/**
	 * Turned off in the profile, the bell shows on EditorialOrbit screens only (R1002).
	 */
	private function assert_bell_is_optional(): void {
		$shown  = static function (): bool {
			$bar = new WP_Admin_Bar();
			Plugin::instance()->container()->get( AdminBarItem::class )->add_node( $bar );

			return null !== $bar->get_node( AdminBarItem::NODE_ID );
		};
		$screen = $GLOBALS['current_screen'] ?? null;
		set_current_screen( 'dashboard' );
		update_user_meta( get_current_user_id(), ToolbarPreference::META, ToolbarPreference::OFF );
		$this->assertFalse( $shown() );
		$_GET['page'] = 'eorb-plan';
		$this->assertTrue( $shown() );
		unset( $_GET['page'] );
		delete_user_meta( get_current_user_id(), ToolbarPreference::META );
		$this->assertTrue( $shown() );
		$GLOBALS['current_screen'] = $screen; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back.
	}
}
