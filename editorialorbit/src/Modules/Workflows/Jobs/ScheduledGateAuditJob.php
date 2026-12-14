<?php
/**
 * `eorb_scheduled_gate_audit`: every 15 minutes, scheduled posts due soon are checked again
 * (EO-WF-006, jobs.md).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Jobs;

use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Every `future` gated post due in the next 30 minutes (or already past due: a missed schedule)
 * is checked on the `cron` path. A post whose gate no longer passes is sent back to review early;
 * a past-due post whose gate passes is published (missed-schedule recovery, jobs.md open
 * question 2). Posts due later are left to `eorb_scheduled_publish`. Idempotent.
 */
class ScheduledGateAuditJob {

	public const HOOK     = 'eorb_scheduled_gate_audit';
	public const INTERVAL = 15 * MINUTE_IN_SECONDS;

	/**
	 * How far ahead it looks, in seconds.
	 */
	public const WINDOW = 30 * MINUTE_IN_SECONDS;

	/**
	 * Most posts per run (the run stays well under its time budget; the rest wait 15 minutes).
	 */
	private const BATCH = 50;

	/**
	 * Publish or send back.
	 *
	 * @var ScheduledPublishJob
	 */
	private ScheduledPublishJob $publisher;

	/**
	 * Gated post types.
	 *
	 * @var PostLinker
	 */
	private PostLinker $linker;

	/**
	 * Build the job.
	 *
	 * @param ScheduledPublishJob $publisher Publish or send back.
	 * @param PostLinker          $linker    Gated post types.
	 */
	public function __construct( ScheduledPublishJob $publisher, PostLinker $linker ) {
		$this->publisher = $publisher;
		$this->linker    = $linker;
	}

	/**
	 * Run the audit.
	 *
	 * @param array<string, mixed> $payload Empty (`{}`).
	 * @return array{published: list<int>, reverted: list<int>} Post IDs by outcome.
	 */
	public function run( array $payload = array() ): array {
		unset( $payload );

		$done = array(
			'published' => array(),
			'reverted'  => array(),
		);

		$now = time();
		foreach ( $this->due_posts( $now + self::WINDOW ) as $post ) {
			$due    = strtotime( $post->post_date_gmt . ' GMT' ) <= $now;
			$result = $this->publisher->check( $post );

			if ( ! $result->passed() ) {
				$this->publisher->revert( $post, $result );
				$done['reverted'][] = $post->ID;
			} elseif ( $due ) {
				$this->publisher->publish( $post, $result );
				$done['published'][] = $post->ID;
			}
		}

		return $done;
	}

	/**
	 * Scheduled gated posts due before a time, soonest first.
	 *
	 * @param int $until Unix time.
	 * @return list<WP_Post>
	 */
	private function due_posts( int $until ): array {
		$types = $this->linker->gated_post_types();
		if ( array() === $types ) {
			return array();
		}

		$posts = get_posts(
			array(
				'post_type'   => $types,
				'post_status' => 'future',
				'date_query'  => array(
					array(
						'column'    => 'post_date_gmt',
						'before'    => gmdate( 'Y-m-d H:i:s', $until ),
						'inclusive' => true,
					),
				),
				'orderby'     => 'date',
				'order'       => 'ASC',
				'numberposts' => self::BATCH,
			)
		);

		return array_values( array_filter( $posts, static fn( $post ): bool => $post instanceof WP_Post ) );
	}
}
