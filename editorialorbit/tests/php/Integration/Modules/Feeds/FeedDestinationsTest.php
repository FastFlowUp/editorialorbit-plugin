<?php
/**
 * Feeds as destinations on "Where to publish" (EO-FEED-007).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Feeds;

use EditorialOrbit\Modules\Feeds\CustomFeeds\CustomFeedRepository;
use EditorialOrbit\Modules\Feeds\CustomFeeds\FeedRouter;
use EditorialOrbit\Modules\Feeds\FeedsServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sites\Pause;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Sites\SitesTestCase;

/**
 * Uses the Sites module's `PUT|GET|DELETE /tasks/{id}/targets` with `target_type: feed`.
 *
 * @covers TC-FEED-007
 */
final class FeedDestinationsTest extends SitesTestCase {

	/**
	 * Feed under test.
	 *
	 * @var int
	 */
	private int $feed_id = 0;

	/**
	 * Set up: the Feeds module and one public feed "Partner newsletter" (targeted only).
	 */
	public function set_up(): void {
		parent::set_up();
		$found = false;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof FeedsServiceProvider ) {
				$found = true;
				$provider->boot();
			}
		}
		if ( ! $found ) {
			Plugin::instance()->add_provider( new FeedsServiceProvider() );
		}
		// The repository remembers per request whether the targets table exists; an earlier
		// class may have dropped and remade it.
		$targets = new \ReflectionProperty( CustomFeedRepository::class, 'targets_table' );
		$targets->setAccessible( true );
		$targets->setValue( $this->container()->get( CustomFeedRepository::class ), null );
		$this->feed_id = $this->container()->get( CustomFeedRepository::class )->insert(
			array(
				'name'       => 'Partner newsletter',
				'slug'       => 'partner-newsletter',
				'formats'    => array( 'rss', 'json' ),
				'selection'  => array( 'targeted' => true ),
				'extensions' => array(),
			)
		);
		$this->sign_in( 'administrator' );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		update_option( 'eorb_settings_sites', array() );
		parent::tear_down();
	}

	/**
	 * The feed cards of a task.
	 *
	 * @param int $task_id Task.
	 * @return list<array<string, mixed>>
	 */
	private function cards( int $task_id ): array {
		$data = $this->call( 'GET', '/tasks/' . $task_id . '/targets' )->get_data();

		return array_values( array_filter( $data, static fn( array $card ): bool => 'feed' === $card['target_type'] ) );
	}

	/**
	 * Titles in the feed now.
	 */
	private function feed_titles(): array {
		$body = $this->container()->get( FeedRouter::class )->serve( 'partner-newsletter', 'json' )->body;

		return array_column( json_decode( $body, true )['items'], 'title' );
	}

	/**
	 * TC-FEED-007: a published task gets an Included card, a View feed link and History.
	 *
	 * @covers TC-FEED-007
	 */
	public function test_add_to_published_task(): void {
		$task = $this->task_with_post( 'publish', 'Live story' );

		$response = $this->call(
			'PUT',
			'/tasks/' . $task . '/targets',
			array(
				'targets' => array(
					array(
						'target_type' => 'feed',
						'feed_id'     => $this->feed_id,
					),
				),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$cards = $this->cards( $task );
		$this->assertCount( 1, $cards );
		$this->assertSame( 'included', $cards[0]['display_status'] );
		$this->assertSame( 'Partner newsletter', $cards[0]['feed']['name'] );
		$this->assertStringContainsString( 'partner-newsletter', (string) $cards[0]['view_url'] );
		$this->assertTrue( $cards[0]['removable'] );
		$this->assertSame( array( 'Live story' ), $this->feed_titles() );

		global $wpdb;
		$this->assertSame( 'target.added', $wpdb->get_var( $wpdb->prepare( 'SELECT action FROM %i WHERE task_id = %d AND action LIKE %s ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'eorb_activity', $task, 'target.%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- assertion.
	}

	/**
	 * TC-FEED-007b (back end): an unpublished task waits as Scheduled and goes live on publish.
	 *
	 * @covers TC-FEED-007b
	 */
	public function test_scheduled_until_published(): void {
		$task = $this->task_with_post( 'draft', 'Coming soon' );
		$this->call(
			'PUT',
			'/tasks/' . $task . '/targets',
			array(
				'targets' => array(
					array(
						'target_type' => 'feed',
						'feed_id'     => $this->feed_id,
					),
				),
			)
		);
		$this->assertContains( $this->cards( $task )[0]['display_status'], array( 'scheduled', 'scheduled_after_approval' ) );
		$this->assertSame( array(), $this->feed_titles() );

		$post_id = (int) $this->container()->get( TaskRepository::class )->get( $task )->post_id;
		$this->publish_post( $post_id );

		$this->assertSame( 'included', $this->cards( $task )[0]['display_status'] );
		$this->assertSame( array( 'Coming soon' ), $this->feed_titles() );
	}

	/**
	 * TC-FEED-007c: a feed whose rule matches shows "Included by rule" and can't be removed.
	 *
	 * @covers TC-FEED-007c
	 */
	public function test_included_by_rule(): void {
		$task = $this->task_with_post( 'publish', 'Matched' );
		$this->container()->get( CustomFeedRepository::class )->update(
			$this->feed_id,
			array(
				'selection' => array(
					'targeted' => true,
					'rule'     => array( 'category' => array( (int) get_option( 'default_category' ) ) ),
				),
			)
		);

		$cards = $this->cards( $task );
		$this->assertCount( 1, $cards );
		$this->assertSame( 'included_by_rule', $cards[0]['display_status'] );
		$this->assertFalse( $cards[0]['removable'] );
		$this->assertNull( $cards[0]['id'] );
	}

	/**
	 * TC-FEED-007d (back end): removing takes the item out at the next build; the card shows Removed.
	 *
	 * @covers TC-FEED-007d
	 */
	public function test_remove(): void {
		$task = $this->task_with_post( 'publish', 'Leaving' );
		$this->call(
			'PUT',
			'/tasks/' . $task . '/targets',
			array(
				'targets' => array(
					array(
						'target_type' => 'feed',
						'feed_id'     => $this->feed_id,
					),
				),
			)
		);
		$target = (int) $this->cards( $task )[0]['id'];
		$this->assertSame( array( 'Leaving' ), $this->feed_titles() );

		$this->assertSame( 200, $this->call( 'DELETE', '/tasks/' . $task . '/targets/' . $target, array( 'remote' => 'keep' ) )->get_status() );

		$this->assertSame( 'removed', $this->cards( $task )[0]['display_status'] );
		$this->assertSame( array(), $this->feed_titles() );
		$this->assertSame( 404, $this->call( 'POST', '/tasks/' . $task . '/targets/' . $target . '/sync' )->get_status(), 'Site actions refuse feed targets.' );
	}

	/**
	 * TC-FEED-007e: while publishing is paused a scheduled feed target waits; resume adds it.
	 *
	 * @covers TC-FEED-007e
	 */
	public function test_paused_publishing_holds_the_item(): void {
		$task = $this->task_with_post( 'draft', 'Held' );
		$this->call(
			'PUT',
			'/tasks/' . $task . '/targets',
			array(
				'targets' => array(
					array(
						'target_type' => 'feed',
						'feed_id'     => $this->feed_id,
					),
				),
			)
		);
		$pause = $this->container()->get( Pause::class );
		$pause->set( true, get_current_user_id(), 'Freeze', array() );

		$post_id = (int) $this->container()->get( TaskRepository::class )->get( $task )->post_id;
		$this->publish_post( $post_id );
		$this->assertSame( array(), $this->feed_titles(), 'Not added while paused.' );

		$pause->set( false, get_current_user_id(), '', array() );
		$this->assertSame( array( 'Held' ), $this->feed_titles(), 'Added after resume.' );
	}

	/**
	 * Publish a post past the approval check, firing the status transition.
	 *
	 * @param int $post_id Post.
	 */
	private function publish_post( int $post_id ): void {
		$post = get_post( $post_id );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- past the gate.
		clean_post_cache( $post_id );
		wp_transition_post_status( 'publish', (string) $post->post_status, get_post( $post_id ) );
		// The approval check may take an unapproved post back; the fixture keeps it published.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- past the gate.
		clean_post_cache( $post_id );
	}
}
