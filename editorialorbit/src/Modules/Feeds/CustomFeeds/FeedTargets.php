<?php
/**
 * Feeds as destinations on a task's "Where to publish" (feeds.md §7.2, EO-FEED-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON.

/**
 * A feed target is an `eorb_publish_targets` row with `target_type = feed`. Added to a published,
 * approved task it is `live` at once; otherwise `scheduled`, and it goes live on the post's
 * publish transition, unless "Pause all publishing" is on (R45c): then it waits until publishing
 * resumes. Feeds whose rule matches the task show a card "Included by rule" that can't be
 * removed. Cards of soft-deleted feeds show Removed.
 */
class FeedTargets {

	/**
	 * Build the service.
	 *
	 * @param CustomFeedRepository $feeds    Feeds and targets.
	 * @param FeedSelector         $selector Rule matching.
	 * @param FeedCache            $cache    Cache to invalidate.
	 * @param ActivityLogger|null  $activity Activity log.
	 */
	public function __construct(
		private CustomFeedRepository $feeds,
		private FeedSelector $selector,
		private FeedCache $cache,
		private ?ActivityLogger $activity = null
	) {
	}

	/**
	 * The task's feed cards: targeted feeds (removed ones included) and feeds whose rule matches.
	 *
	 * @param Task $task     Task.
	 * @param bool $approved Whether the task passed its approval check.
	 * @return list<array<string, mixed>>
	 */
	public function cards( Task $task, bool $approved ): array {
		$out  = array();
		$seen = array();
		foreach ( $this->feeds->targets_for_task( $task->id ) as $row ) {
			$feed = $this->feeds->find( (int) $row['feed_id'] );
			if ( null === $feed ) {
				continue;
			}
			$status            = (string) $row['status'];
			$seen[ $feed->id ] = 'removed' !== $status && ! $feed->is_deleted();
			$out[]             = $this->card( $feed, (int) $row['id'], $feed->is_deleted() ? 'removed' : $status, 'target', $approved, isset( $row['published_at'] ) ? (string) $row['published_at'] : null );
		}

		$post_id = (int) $task->post_id;
		if ( $post_id > 0 ) {
			$post = get_post( $post_id );
			foreach ( $this->feeds->live_ids() as $feed_id ) {
				if ( ! empty( $seen[ $feed_id ] ) ) {
					continue;
				}
				$feed = $this->feeds->find( $feed_id );
				if ( null === $feed || ! $this->selector->rule_matches( $feed, $post_id ) ) {
					continue;
				}
				$live  = $post instanceof WP_Post && 'publish' === $post->post_status && '' === $post->post_password;
				$card  = $this->card( $feed, null, $live ? 'live' : 'scheduled', 'rule', $approved, null );
				$out   = array_values( array_filter( $out, static fn( array $existing ): bool => $existing['feed']['id'] !== $feed_id ) );
				$out[] = $card;
			}
		}

		return $out;
	}

	/**
	 * Add a feed to a task's Where to publish. Adding it again is a no-op; a removed card comes back.
	 *
	 * @param Task $task     Task.
	 * @param int  $feed_id  Feed.
	 * @param bool $approved Whether the task passed its approval check.
	 * @param bool $paused   Whether "Pause all publishing" is on.
	 * @param int  $index    Position in the request (error keys).
	 * @throws RestError `400 rest_invalid_param` for an unknown or deleted feed.
	 */
	public function add( Task $task, int $feed_id, bool $approved, bool $paused, int $index = 0 ): void {
		$feed = $this->feeds->find( $feed_id );
		if ( null === $feed || $feed->is_deleted() || ! $this->feeds->has_targets() ) {
			$message = __( 'That feed doesn’t exist.', 'editorialorbit' );
			throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( "targets[{$index}].feed_id" => $message ) ) );
		}

		$post   = null === $task->post_id ? null : get_post( $task->post_id );
		$live   = $post instanceof WP_Post && 'publish' === $post->post_status && $approved && ! $paused;
		$status = $live ? 'live' : 'scheduled';

		$existing = $this->feeds->target( $task->id, $feed_id );
		if ( null === $existing ) {
			$target_id = $this->feeds->add_target( $task->id, $feed_id, $status );
		} elseif ( 'removed' === $existing['status'] ) {
			$target_id = (int) $existing['id'];
			$this->feeds->set_target_status( $target_id, $status );
		} else {
			return;
		}

		$this->cache->forget( $feed_id );
		$this->log( 'target.added', $task, $feed, $target_id );
	}

	/**
	 * Remove a feed target: the item leaves the feed at the next build.
	 *
	 * @param Task $task      Task.
	 * @param int  $target_id Target.
	 * @param int  $feed_id   Its feed.
	 */
	public function remove( Task $task, int $target_id, int $feed_id ): void {
		$this->feeds->set_target_status( $target_id, 'removed' );
		$this->cache->forget( $feed_id );
		$feed = $this->feeds->find( $feed_id );
		if ( null !== $feed ) {
			$this->log( 'target.removed', $task, $feed, $target_id );
		}
	}

	/**
	 * A post was published: its scheduled feed targets go live, unless publishing is paused.
	 *
	 * @param int  $post_id Post.
	 * @param bool $paused  Whether "Pause all publishing" is on.
	 */
	public function promote_for_post( int $post_id, bool $paused ): void {
		if ( $paused ) {
			return;
		}
		foreach ( $this->feeds->scheduled_for_post( $post_id ) as $target ) {
			$this->feeds->set_target_status( $target['id'], 'live' );
			$this->cache->forget( $target['feed_id'] );
		}
	}

	/**
	 * Publishing resumed: every scheduled feed target whose post is published goes live.
	 */
	public function promote_waiting(): void {
		foreach ( $this->feeds->scheduled_with_published_post() as $target ) {
			$this->feeds->set_target_status( $target['id'], 'live' );
			$this->cache->forget( $target['feed_id'] );
		}
	}

	/**
	 * One card.
	 *
	 * @param Feed        $feed         Feed.
	 * @param int|null    $target_id    Target (null for "Included by rule").
	 * @param string      $status       `live`, `scheduled` or `removed`.
	 * @param string      $included_by  `target` or `rule`.
	 * @param bool        $approved     Approval check passed.
	 * @param string|null $published_at When it went live (UTC).
	 * @return array<string, mixed>
	 */
	private function card( Feed $feed, ?int $target_id, string $status, string $included_by, bool $approved, ?string $published_at ): array {
		if ( 'rule' === $included_by ) {
			$display = 'live' === $status ? 'included_by_rule' : ( $approved ? 'scheduled' : 'scheduled_after_approval' );
		} elseif ( 'removed' === $status ) {
			$display = 'removed';
		} elseif ( 'live' === $status ) {
			$display = 'included';
		} else {
			$display = $approved ? 'scheduled' : 'scheduled_after_approval';
		}
		$format = $feed->formats[0] ?? 'rss';

		return array(
			'id'             => $target_id,
			'target_type'    => 'feed',
			'status'         => $status,
			'display_status' => $display,
			'included_by'    => $included_by,
			'removable'      => 'target' === $included_by && 'removed' !== $status,
			'feed'           => array(
				'id'         => $feed->id,
				'name'       => $feed->name,
				'slug'       => $feed->slug,
				'formats'    => $feed->formats,
				'visibility' => $feed->visibility,
				'deleted'    => $feed->is_deleted(),
			),
			'view_url'       => $feed->is_deleted() || $feed->is_private() ? null : $feed->url( $format ),
			'published_at'   => null === $published_at ? null : \EditorialOrbit\Support\Dates::to_iso( $published_at ),
		);
	}

	/**
	 * History entry on the task.
	 *
	 * @param string $action    `target.added` or `target.removed`.
	 * @param Task   $task      Task.
	 * @param Feed   $feed      Feed.
	 * @param int    $target_id Target.
	 */
	private function log( string $action, Task $task, Feed $feed, int $target_id ): void {
		$label = sprintf(
			/* translators: %s: feed name. */
			__( 'Feed · %s', 'editorialorbit' ),
			$feed->name
		);
		$this->activity?->log(
			$action,
			'task',
			$task->id,
			array(
				'task_id' => $task->id,
				'meta'    => array(
					'target_id'   => $target_id,
					'target_type' => 'feed',
					'feed_id'     => $feed->id,
					'feed_name'   => $feed->name,
					'site_name'   => $label,
					'site'        => $label,
				),
			)
		);
	}
}
