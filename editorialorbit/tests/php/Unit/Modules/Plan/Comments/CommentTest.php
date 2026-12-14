<?php
/**
 * The anchor of a comment anchored to text.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Plan\Comments;

use EditorialOrbit\Modules\Plan\Comments\Comment;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-WF-025: `anchor` is `{mark_id, quote, version}` JSON (data-model.md §3.10).
 */
final class CommentTest extends TestCase {

	/**
	 * A comment row with an anchor value.
	 *
	 * @param string|null $anchor      Anchor JSON.
	 * @param string|null $resolved_at When it was resolved.
	 */
	private static function comment( ?string $anchor, ?string $resolved_at = null ): Comment {
		return Comment::from_row(
			array(
				'id'          => 5,
				'object_type' => 'task',
				'object_id'   => 9,
				'author_id'   => 2,
				'body'        => 'Source?',
				'anchor'      => $anchor,
				'resolved_at' => $resolved_at,
				'resolved_by' => null === $resolved_at ? null : 3,
				'created_at'  => '2026-12-04 10:00:00',
			)
		);
	}

	/**
	 * The stored JSON becomes `{mark_id, quote, version}`.
	 *
	 * @covers TC-WF-025
	 */
	public function test_anchor_is_read_from_json(): void {
		$comment = self::comment( '{"mark_id":"c_9f2","quote":"cut onboarding time by 40%","version":14}' );

		$this->assertTrue( $comment->is_anchored() );
		$this->assertFalse( $comment->is_resolved() );
		$this->assertSame(
			array(
				'mark_id' => 'c_9f2',
				'quote'   => 'cut onboarding time by 40%',
				'version' => 14,
			),
			$comment->anchor_data()
		);
	}

	/**
	 * No anchor, bad JSON or no mark ID: not anchored; missing parts default.
	 *
	 * @covers TC-WF-025
	 */
	public function test_no_or_broken_anchor_is_not_anchored(): void {
		$this->assertNull( self::comment( null )->anchor_data() );
		$this->assertNull( self::comment( 'not json' )->anchor_data() );
		$this->assertNull( self::comment( '{"quote":"no mark"}' )->anchor_data() );
		$this->assertFalse( self::comment( '{"mark_id":""}' )->is_anchored() );

		$partial = self::comment( '{"mark_id":"c_1"}' )->anchor_data();
		$this->assertSame(
			array(
				'mark_id' => 'c_1',
				'quote'   => '',
				'version' => 0,
			),
			$partial
		);
	}

	/**
	 * A resolved anchored comment says so.
	 *
	 * @covers TC-WF-025c
	 */
	public function test_resolved(): void {
		$comment = self::comment( '{"mark_id":"c_1","quote":"x","version":1}', '2026-12-04 11:00:00' );

		$this->assertTrue( $comment->is_resolved() );
		$this->assertSame( 3, $comment->resolved_by );
	}
}
