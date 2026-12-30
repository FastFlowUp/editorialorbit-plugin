<?php
/**
 * "This is a copy" and "This is the new home" (EO-CORE-019, M2-T52).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Instance;

use EditorialOrbit\Core\Instance\InstanceBanner;
use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Core\Instance\ReleaseJob;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Plugin;

/**
 * The REST routes, what each choice changes, and who may choose.
 */
final class ChoiceTest extends InstanceTestCase {

	/**
	 * `eorb_instance_marked` calls: [role, old, new].
	 *
	 * @var list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
	 */
	private array $marked = array();

	public function set_up(): void {
		parent::set_up();
		add_action(
			'eorb_instance_marked',
			function ( $role, $before, $after ): void {
				$this->marked[] = array( (string) $role, (array) $before, (array) $after );
			},
			10,
			3
		);
	}

	/**
	 * Sign in an administrator.
	 */
	private function admin(): int {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );

		return $user;
	}

	/**
	 * Mark as a copy: new identity, emails off, publishing paused, held publishing and email
	 * jobs cancelled, the original's connections removed here only (Pro listens), nothing
	 * sent, logged and alerted.
	 *
	 * @covers TC-CORE-019b
	 */
	public function test_mark_copy(): void {
		$original = $this->stored()['install_id'];
		$this->become_staging_copy();
		as_schedule_single_action( time() + 600, 'eorb_scheduled_publish', array( array( 'post_id' => 4 ) ), JobScheduler::group( 'workflows' ) );
		as_schedule_single_action( time() + 600, 'eorb_notification_email', array( array( 'group_key' => '3:4' ) ), JobScheduler::group( 'core' ) );
		$user = $this->admin();

		$response = $this->call( 'POST', '/instance/mark-copy', array( 'staging' => false ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$stored = $this->stored();
		$this->assertNotSame( $original, $stored['install_id'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $stored['install_id'] );
		$this->assertSame( 'copy', $stored['role'] );
		$this->assertSame(
			array(
				'install_id' => $original,
				'url'        => 'https://lumen.com',
			),
			$stored['copy_of']
		);
		$this->assertFalse( $stored['safe_mode']['on'] );
		$this->assertSame(
			array(
				'email'      => false,
				'publishing' => false,
			),
			$response->get_data()['instance']['copy_settings']
		);
		$this->assertTrue( $this->service()->publishing_held() );
		$this->assertSame( array(), $this->pending( 'eorb_scheduled_publish' ) );
		$this->assertSame( array(), $this->pending( 'eorb_notification_email' ) );
		$this->assertSame( array(), $this->sent );

		$this->assertCount( 1, $this->marked );
		$this->assertSame( 'copy', $this->marked[0][0] );
		$this->assertSame( $original, $this->marked[0][1]['install_id'] );

		$logged = array_values( array_filter( $this->activity(), static fn( array $row ): bool => 'instance.marked_copy' === $row['action'] ) );
		$this->assertCount( 1, $logged );
		$this->assertSame( $user, $logged[0]['actor_id'] );
		$this->assertSame( 'https://lumen.com', $logged[0]['before']['url'] );
		$this->assertSame( 'https://staging.lumen.com', $logged[0]['after']['url'] );
		$this->assertSame( 'rest', $logged[0]['source'] );

		$mine = array_values( array_filter( $this->notifications( 'instance_changed' ), static fn( array $row ): bool => $row['user_id'] === $user ) );
		$this->assertCount( 1, $mine ); // The choice (safe mode began before this administrator existed).
		$this->assertSame( 'none', $mine[0]['email_status'] ); // A copy sends no email.
		$this->assertFalse( Notifier::emails_allowed() );

		// The banner becomes the calm copy notice.
		$state = ( new InstanceBanner( $this->service() ) )->state();
		$this->assertSame( 'copy', $state['kind'] );
		$this->assertSame( 'This is a copy of lumen.com. Publishing is paused.', $state['banner']['text'] );
	}

	/**
	 * Use as staging: publishing here works again, local jobs run, email stays off; the route
	 * refuses a site that isn't a copy.
	 *
	 * @covers TC-CORE-019e
	 */
	public function test_use_as_staging(): void {
		$this->admin();
		$this->assertSame( 'eorb_not_a_copy', $this->call( 'POST', '/instance/use-as-staging' )->get_data()['code'] );

		$this->become_staging_copy();
		$this->call( 'POST', '/instance/mark-copy', array( 'staging' => false ) );
		$response = $this->call( 'POST', '/instance/use-as-staging' );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data()['instance'];
		$this->assertSame( 'staging', $data['environment'] );
		$this->assertSame(
			array(
				'email'      => false,
				'publishing' => true,
			),
			$data['copy_settings']
		);
		$this->assertFalse( $this->service()->publishing_held() );
		$this->assertFalse( Notifier::emails_allowed() );
		$this->assertCount( 1, $this->pending( ReleaseJob::HOOK ) );

		$state = ( new InstanceBanner( $this->service() ) )->state();
		$this->assertSame( 'staging', $state['kind'] );
		$this->assertSame( "Staging copy of lumen.com. It won't publish to your production sites.", $state['banner']['text'] );

		// "Send emails from this copy" switches them back on.
		$this->assertSame( 200, $this->call( 'PUT', '/settings/general', array( 'values' => array( 'copy_email' => true ) ) )->get_status() );
		$this->assertTrue( Notifier::emails_allowed() );
	}

	/**
	 * Mark as a copy and staging in one save.
	 *
	 * @covers TC-CORE-019f
	 */
	public function test_mark_copy_as_staging_in_one_save(): void {
		$this->become_staging_copy();
		$this->admin();

		$data = $this->call( 'POST', '/instance/mark-copy', array( 'staging' => true ) )->get_data()['instance'];

		$this->assertSame( 'copy', $data['role'] );
		$this->assertSame( 'staging', $data['environment'] );
		$this->assertTrue( $data['copy_settings']['publishing'] );
	}

	/**
	 * This is the new home: the address moves, the install ID stays, safe mode ends, held work
	 * is released in order, connected sites are counted, and it's logged and alerted.
	 *
	 * @covers TC-CORE-019g
	 */
	public function test_mark_moved(): void {
		$original = $this->stored()['install_id'];
		$this->move_to( 'https://lumenhq.com' );
		$this->guard()->check();
		$held = (int) as_schedule_single_action( time() - 30, 'eorb_test_held', array( array( 'n' => 1 ) ), JobScheduler::group( 'core' ) );
		$this->process( $held );
		add_filter( 'eorb_instance_sites_notified', static fn() => 2 );
		$this->admin();

		$response = $this->call( 'POST', '/instance/mark-moved', array( 'confirm' => true ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 2, $response->get_data()['sites_notified'] );
		$stored = $this->stored();
		$this->assertSame( 'https://lumenhq.com', $stored['url'] );
		$this->assertSame( 'production', $stored['environment'] );
		$this->assertSame( $original, $stored['install_id'] );
		$this->assertSame( 'moved', $stored['role'] );
		$this->assertFalse( $stored['safe_mode']['on'] );
		$this->assertSame( 'moved', $this->marked[0][0] ?? null );
		$this->assertContains( 'instance.moved', array_column( $this->activity(), 'action' ) );

		$release = array_keys( $this->pending( ReleaseJob::HOOK ) );
		$this->assertCount( 1, $release );
		$this->process( (int) $release[0] );
		$this->assertCount( 1, $this->pending( 'eorb_test_held' ) );
	}

	/**
	 * Nothing to choose: `409`; no confirmation: `400`; nothing changes.
	 *
	 * @covers TC-CORE-019i
	 */
	public function test_nothing_to_choose_and_confirmation(): void {
		$this->admin();
		$before = $this->stored();

		$copy = $this->call( 'POST', '/instance/mark-copy' );
		$this->assertSame( 409, $copy->get_status() );
		$this->assertSame( 'eorb_not_in_safe_mode', $copy->get_data()['code'] );
		$this->assertSame( "This site is back at lumen.com. There's nothing to choose.", $copy->get_data()['message'] );
		$this->assertSame( 409, $this->call( 'POST', '/instance/mark-moved', array( 'confirm' => true ) )->get_status() );
		$this->assertSame( $before, $this->stored() );

		$this->become_staging_copy();
		$before   = $this->stored();
		$response = $this->call( 'POST', '/instance/mark-moved' );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_confirm_required', $response->get_data()['code'] );
		$this->assertSame( $before, $this->stored() );
	}

	/**
	 * Only `eorb_manage_settings` may choose; the dialog isn't offered to others.
	 *
	 * @covers TC-CORE-019k
	 */
	public function test_only_administrators_may_choose(): void {
		$this->become_staging_copy();
		$before = $this->stored();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( '/instance/mark-copy', '/instance/mark-moved', '/instance/use-as-staging' ) as $path ) {
			$this->assertSame( 403, $this->call( 'POST', $path, array( 'confirm' => true ) )->get_status(), $path );
		}
		$_GET['eorb_dialog'] = 'instance';
		$state               = ( new InstanceBanner( $this->service() ) )->state();
		unset( $_GET['eorb_dialog'] );
		$this->assertFalse( $state['openDialog'] );
		$this->assertSame( 'paused_readonly', $state['kind'] );
		$this->assertSame( 'Publishing is paused while an administrator checks this site.', $state['banner']['text'] );

		wp_set_current_user( 0 );
		foreach ( array( '/instance/mark-copy', '/instance/mark-moved', '/instance/use-as-staging' ) as $path ) {
			$this->assertSame( 401, $this->call( 'POST', $path, array( 'confirm' => true ) )->get_status(), $path );
		}
		$this->assertSame( $before, $this->stored() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertNull( ( new InstanceBanner( $this->service() ) )->state() );
	}

	/**
	 * A save that fails changes nothing and says so.
	 *
	 * @covers TC-CORE-019o
	 */
	public function test_a_failed_save_changes_nothing(): void {
		$this->become_staging_copy();
		$before = $this->stored();
		$this->admin();
		add_filter( 'pre_update_option_' . InstanceService::OPTION, static fn( $value, $old ) => $old, 10, 2 );

		$response = $this->call( 'POST', '/instance/mark-copy' );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( "Couldn't save. Nothing changed. Try again.", $response->get_data()['message'] );
		$this->assertSame( $before, $this->stored() );
		$this->assertSame( array(), $this->marked );
	}

	/**
	 * The banner for an administrator in safe mode: the full sentence and the button; the
	 * alert role on the first page only.
	 *
	 * @covers TC-CORE-018l
	 */
	public function test_banner_state_for_an_administrator(): void {
		$this->become_staging_copy();
		$this->admin();

		$state = ( new InstanceBanner( $this->service() ) )->state();
		$this->assertSame( 'paused', $state['kind'] );
		$this->assertSame( "This site's address changed from lumen.com to staging.lumen.com. Publishing is paused until you tell us what this site is.", $state['banner']['text'] );
		$this->assertSame( 'Choose what this site is', $state['banner']['button'] );
		$this->assertTrue( $state['first'] );

		set_current_screen( 'dashboard' );
		ob_start();
		( new InstanceBanner( $this->service() ) )->render();
		$this->assertSame( '', (string) ob_get_clean(), 'Never on WordPress\'s own screens.' );

		$_GET['page'] = 'eorb-home';
		ob_start();
		( new InstanceBanner( $this->service() ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['page'] );
		$this->assertStringContainsString( 'role="alert"', $html );
		$this->assertStringContainsString( '<!--eorb-page-banner-->', $html );

		$again = new InstanceBanner( $this->service() );
		$this->assertFalse( $again->state()['first'] );
		$this->assertSame( 'instance', $again->page_banner( null ) );
		$this->assertInstanceOf( InstanceService::class, Plugin::instance()->container()->get( InstanceService::class ) );
	}
}
