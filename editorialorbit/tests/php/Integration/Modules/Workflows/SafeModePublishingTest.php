<?php
/**
 * Publishing while safe mode holds it (EO-CORE-018, M2-T51).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Instance\CloneGuard;
use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Modules\Workflows\Jobs\ScheduledPublishJob;
use EditorialOrbit\Plugin;

/**
 * Managed scheduled posts stay scheduled and are tried again an hour later; WordPress's own
 * scheduled posts publish; task publishing and approvals that would schedule answer `423`.
 */
final class SafeModePublishingTest extends WorkflowsTestCase {

	/**
	 * This site's address for the test.
	 *
	 * @var string
	 */
	private string $home = 'https://lumen.com';

	public function set_up(): void {
		parent::set_up();
		add_filter( 'option_home', array( $this, 'home' ), 999 );
		add_filter( 'option_siteurl', array( $this, 'home' ), 999 );
		add_filter( 'eorb_instance_environment', array( $this, 'environment' ) );
		delete_option( InstanceService::OPTION );
		Plugin::instance()->container()->get( InstanceService::class )->ensure();
	}

	public function tear_down(): void {
		as_unschedule_all_actions( '', array(), JobScheduler::group( ScheduledPublishJob::MODULE ) );
		parent::tear_down();
	}

	/**
	 * `option_home`.
	 */
	public function home(): string {
		return $this->home;
	}

	/**
	 * `eorb_instance_environment`: production at lumen.com, staging elsewhere.
	 */
	public function environment(): string {
		return 'https://lumen.com' === $this->home ? 'production' : 'staging';
	}

	/**
	 * The site becomes a staging copy and safe mode is on.
	 */
	private function become_copy(): void {
		$this->home = 'https://staging.lumen.com';
		$this->assertTrue( Plugin::instance()->container()->get( CloneGuard::class )->check() );
		$this->assertTrue( GateGuard::publishing_held() );
	}

	/**
	 * An approved task scheduled for a past time: [task ID, post ID].
	 *
	 * @return array{0: int, 1: int}
	 */
	private function scheduled_task(): array {
		$this->sign_in( 'editor' );
		$id = $this->make_task();
		$this->approve( $id );
		$response = $this->call(
			'PATCH',
			'/tasks/' . $id,
			array(
				'planned_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS ),
				'status'     => 'scheduled',
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$post_id = (int) $this->task( $id )->post_id;
		$this->due( $post_id );

		return array( $id, $post_id );
	}

	/**
	 * Move a scheduled post's date to a minute ago.
	 *
	 * @param int $post_id Post.
	 */
	private function due( int $post_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture: the clock "advances".
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
			),
			array( 'ID' => $post_id )
		);
		clean_post_cache( $post_id );
	}

	/**
	 * A managed post due at 09:00 stays scheduled and is tried again in an hour (logged); a post
	 * EditorialOrbit doesn't manage publishes; three hours later the managed one still waits.
	 *
	 * @covers TC-CORE-018g
	 */
	public function test_managed_scheduled_posts_are_held_and_others_publish(): void {
		list( $id, $managed ) = $this->scheduled_task();
		$plain                = self::factory()->post->create(
			array(
				'post_type'     => 'page',
				'post_status'   => 'future',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			)
		);
		$this->due( $plain );
		$this->become_copy();
		wp_set_current_user( 0 );

		for ( $hour = 0; $hour < 4; $hour++ ) {
			do_action( 'publish_future_post', $managed ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP-Cron's core hook.
			$this->assertSame( 'future', get_post_status( $managed ), 'run ' . $hour );
			$this->assertSame( 'scheduled', $this->task( $id )->status );
			$next = wp_next_scheduled( 'publish_future_post', array( $managed ) );
			$this->assertIsInt( $next );
			$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $next, 10 );
		}
		$this->assertContains( 'scheduled.held', $this->actions( $id ) );
		$this->assertSame( array(), $this->gate_entries( 'gate.refused' ) ); // Held, not refused: the approval stands.

		do_action( 'publish_future_post', $plain ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP-Cron's core hook.
		$this->assertSame( 'publish', get_post_status( $plain ) );
	}

	/**
	 * Publishing a task, scheduling it and an approval that would schedule it answer `423`;
	 * nothing changes.
	 *
	 * @covers TC-CORE-018h
	 */
	public function test_task_publishing_routes_answer_423(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task();
		$this->workflows()->submit( $this->task( $id ) );
		$this->call( 'PATCH', '/tasks/' . $id, array( 'planned_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS ) ) );
		$this->become_copy();
		$this->sign_in( 'administrator' );

		foreach ( array( 'published', 'scheduled' ) as $status ) {
			$response = $this->call( 'PATCH', '/tasks/' . $id, array( 'status' => $status ) );
			$this->assertSame( 423, $response->get_status(), $status );
			$this->assertSame( 'eorb_safe_mode', $response->get_data()['code'] );
		}

		$approve = $this->call( 'POST', '/tasks/' . $id . '/run/approve' );
		$this->assertSame( 423, $approve->get_status() );
		$this->assertSame( 'in-review', $this->task( $id )->status );

		// Other edits go on.
		$this->assertSame( 200, $this->call( 'PATCH', '/tasks/' . $id, array( 'title' => 'Still editable' ) )->get_status() );
	}
}
