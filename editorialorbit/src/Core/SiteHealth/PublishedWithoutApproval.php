<?php
/**
 * Site Health test `eorb_gate_integrity`: posts published without approval (EO-CORE-013, R34b).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\SiteHealth;

use Closure;
use EditorialOrbit\Core\Refs;
use EditorialOrbit\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Raw SQL changes to `post_status` can't be blocked, so this test finds them afterwards
 * (hooks.md §3.7): gated posts that are published although their task's latest run never
 * passed the approval check and was neither overridden nor imported. Critical, with a link
 * to each task. Capped at 500 posts.
 */
class PublishedWithoutApproval {

	public const TEST = 'eorb_gate_integrity';

	/**
	 * Most posts checked and listed.
	 */
	public const LIMIT = 500;

	/**
	 * The reads.
	 *
	 * @var SiteHealthRepository
	 */
	private SiteHealthRepository $repository;

	/**
	 * Gated post types: `fn(): list<string>`.
	 *
	 * @var Closure
	 */
	private Closure $post_types;

	/**
	 * Build the test.
	 *
	 * @param SiteHealthRepository $repository The reads.
	 * @param Closure              $post_types `fn(): list<string>` gated post types.
	 */
	public function __construct( SiteHealthRepository $repository, Closure $post_types ) {
		$this->repository = $repository;
		$this->post_types = $post_types;
	}

	/**
	 * Published gated posts with no approval, oldest task first.
	 *
	 * @return list<array{task_id: int, post_id: int, title: string}>
	 */
	public function find(): array {
		$types = array_values( array_filter( (array) ( $this->post_types )(), 'is_string' ) );

		return $this->repository->published_without_approval( $types, self::LIMIT );
	}

	/**
	 * The Site Health result.
	 *
	 * @return array<string, mixed>
	 */
	public function run(): array {
		$found = $this->find();

		if ( array() === $found ) {
			return Tests::result(
				self::TEST,
				'good',
				__( 'No posts were published without approval', 'editorialorbit' ),
				__( 'Every published post that goes through EditorialOrbit was approved, approved before it was imported, or published by an administrator with a reason.', 'editorialorbit' )
			);
		}

		$items = '';
		foreach ( $found as $row ) {
			$title  = '' === $row['title'] ? __( '(no title)', 'editorialorbit' ) : $row['title'];
			$items .= sprintf(
				'<li><a href="%1$s">%2$s</a> %3$s</li>',
				esc_url( Url::task( $row['task_id'] ) ),
				esc_html( Refs::task( $row['task_id'] ) ),
				esc_html( $title )
			);
		}

		$description = sprintf(
			'<p>%1$s</p><ul>%2$s</ul>',
			esc_html(
				sprintf(
					/* translators: %d: number of posts. */
					_n(
						'%d post is published but was never approved. Something changed it outside WordPress, for example a direct database change or another plugin. Open the task to check the post and approve it, or unpublish it.',
						'%d posts are published but were never approved. Something changed them outside WordPress, for example a direct database change or another plugin. Open each task to check the post and approve it, or unpublish it.',
						count( $found ),
						'editorialorbit'
					),
					count( $found )
				)
			),
			$items
		);

		if ( count( $found ) >= self::LIMIT ) {
			$description .= '<p>' . esc_html(
				sprintf(
					/* translators: %d: the most posts listed. */
					__( 'Only the first %d are listed.', 'editorialorbit' ),
					self::LIMIT
				)
			) . '</p>';
		}

		return Tests::result(
			self::TEST,
			'critical',
			__( 'Posts published without approval', 'editorialorbit' ),
			$description,
			true
		);
	}
}
