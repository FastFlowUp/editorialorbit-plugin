<?php
/**
 * Filtered site feeds and the `_editorialorbit` extension (EO-FEED-002, EO-FEED-003).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Feeds;

/**
 * Filters by category, label and campaign, and the extension.
 *
 * @covers TC-FEED-002
 */
final class FeedFiltersTest extends FeedsTestCase {

	/**
	 * Posts: A (news, apac, guide), B (news), C (apac), D (emea).
	 *
	 * @return array<string, int>
	 */
	private function fixture(): array {
		$news   = self::factory()->category->create( array( 'slug' => 'news' ) );
		$region = $this->label_type( 'region', true, false );
		$format = $this->label_type( 'format', true, false );
		$posts  = array(
			'A' => $this->publish( 'A', array( 'post_category' => array( $news ) ) ),
			'B' => $this->publish( 'B', array( 'post_category' => array( $news ) ) ),
			'C' => $this->publish( 'C' ),
			'D' => $this->publish( 'D' ),
		);
		wp_set_object_terms( $posts['A'], array( 'apac' ), $region );
		wp_set_object_terms( $posts['A'], array( 'guide' ), $format );
		wp_set_object_terms( $posts['C'], array( 'apac' ), $region );
		wp_set_object_terms( $posts['D'], array( 'emea' ), $region );

		return $posts;
	}

	/**
	 * TC-FEED-002: category, label, and both combined with AND.
	 *
	 * @covers TC-FEED-002
	 */
	public function test_category_and_label_filters(): void {
		$this->fixture();

		$this->assertSame( array( 'B', 'A' ), self::titles( $this->json_feed( array( 'category' => 'news' ) )['feed'] ) );
		$this->assertSame( array( 'C', 'A' ), self::titles( $this->json_feed( array( 'label' => 'region:apac' ) )['feed'] ) );
		$this->assertSame(
			array( 'A' ),
			self::titles(
				$this->json_feed(
					array(
						'category' => 'news',
						'label'    => 'region:apac',
					)
				)['feed']
			)
		);
	}

	/**
	 * TC-FEED-002b: same type OR, different types AND.
	 *
	 * @covers TC-FEED-002b
	 */
	public function test_label_or_and(): void {
		$this->fixture();

		$this->assertSame( array( 'D', 'C', 'A' ), self::titles( $this->json_feed( array( 'label' => array( 'region:apac', 'region:emea' ) ) )['feed'] ) );
		$this->assertSame( array( 'A' ), self::titles( $this->json_feed( array( 'label' => 'region:apac,format:guide' ) )['feed'] ) );
	}

	/**
	 * TC-FEED-002c, TC-FEED-002f, TC-FEED-002g: campaign filter only with `expose_campaigns`
	 * (no plan check: every local feature is free, R370); descendants and linked campaigns count.
	 *
	 * @covers TC-FEED-002c
	 * @covers TC-FEED-002f
	 * @covers TC-FEED-002g
	 */
	public function test_campaign_filter(): void {
		$parent = $this->campaign( 'Q4 Product Launch' );
		$child  = $this->campaign( 'EMEA launch', $parent );
		$this->task( $this->publish( 'Primary' ), $parent );
		$this->task( $this->publish( 'Child' ), $child );
		$linked = $this->task( $this->publish( 'Linked' ) );
		$this->link_campaign( $linked, $parent );
		$this->publish( 'Outside' );

		$off = $this->json_feed( array( 'campaign' => (string) $parent ) )['feed'];
		$this->assertCount( 4, $off['items'], 'Ignored while expose_campaigns is off.' );

		update_option( 'eorb_settings_feeds', array( 'expose_campaigns' => true ) );
		$on = $this->json_feed( array( 'campaign' => (string) $parent ) )['feed'];
		$this->assertSame( array( 'Linked', 'Child', 'Primary' ), self::titles( $on ) );
		$this->assertStringContainsString( 'campaign=' . $parent, $on['feed_url'] );
	}

	/**
	 * TC-FEED-002d: unknown slugs and IDs give a valid, empty feed.
	 *
	 * @covers TC-FEED-002d
	 */
	public function test_unknown_values_give_empty_items(): void {
		$this->fixture();
		update_option( 'eorb_settings_feeds', array( 'expose_campaigns' => true ) );

		foreach ( array( array( 'category' => 'nope' ), array( 'label' => 'region:nope' ), array( 'campaign' => '99999' ) ) as $params ) {
			$out = $this->json_feed( $params );
			$this->assertSame( 200, $out['status'] );
			$this->assertSame( array(), $out['feed']['items'], (string) wp_json_encode( $params ) );
			$this->assertSame( array(), JsonFeedSchema::errors( $out['feed'] ) );
		}
	}

	/**
	 * TC-FEED-002e: a non-public label type is ignored.
	 *
	 * @covers TC-FEED-002e
	 */
	public function test_non_public_label_type_is_ignored(): void {
		$this->fixture();
		$internal = $this->label_type( 'internal', false, false );
		wp_set_object_terms( $this->publish( 'E' ), array( 'x' ), $internal );

		$this->assertSame( self::titles( $this->json_feed()['feed'] ), self::titles( $this->json_feed( array( 'label' => 'internal:x' ) )['feed'] ) );
	}

	/**
	 * TC-FEED-002h, TC-FEED-002i: malformed input is sanitised or ignored, and drafts never appear.
	 *
	 * @covers TC-FEED-002h
	 * @covers TC-FEED-002i
	 */
	public function test_malformed_input_and_drafts(): void {
		$posts = $this->fixture();
		$news  = get_category_by_slug( 'news' );
		$this->publish(
			'Draft news',
			array(
				'post_status'   => 'draft',
				'post_category' => array( $news->term_id ),
			)
		);
		update_option( 'eorb_settings_feeds', array( 'expose_campaigns' => true ) );
		global $wpdb;

		$all = self::titles( $this->json_feed()['feed'] );
		foreach ( array( array( 'category' => '<script>' ), array( 'label' => 'noColon' ), array( 'campaign' => '1 OR 1=1' ) ) as $params ) {
			$out = $this->json_feed( $params );
			$this->assertSame( '', $wpdb->last_error );
			$this->assertSame( $all, self::titles( $out['feed'] ), (string) wp_json_encode( $params ) );
		}
		$this->assertSame( array( 'C', 'A' ), self::titles( $this->json_feed( array( 'label' => "region:apac'--" ) )['feed'] ) );
		$this->assertNotContains( 'Draft news', self::titles( $this->json_feed( array( 'category' => 'news' ) )['feed'] ) );
		$this->assertArrayHasKey( 'A', $posts );
	}

	/**
	 * TC-FEED-003, TC-FEED-003b: marked labels and fields only, image fields as URLs.
	 *
	 * @covers TC-FEED-003
	 * @covers TC-FEED-003b
	 * @covers TC-FEED-003e
	 */
	public function test_extension_has_marked_labels_and_fields(): void {
		$region = $this->label_type( 'region', true, true );
		$hidden = $this->label_type( 'format', true, false );
		$post   = $this->publish( 'With metadata' );
		wp_set_object_terms( $post, array( 'apac' ), $region );
		wp_set_object_terms( $post, array( 'guide' ), $hidden );
		$task    = $this->task( $post );
		$reading = $this->field( 'reading_time', 'number', true );
		$secret  = $this->field( 'internal_note', 'text', false );
		$hero    = $this->field( 'hero', 'image', true );
		$image   = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->field_value( $reading, $task, '7' );
		$this->field_value( $secret, $task, 'Do not share' );
		$this->field_value( $hero, $task, (string) $image );

		$ext = $this->json_feed()['feed']['items'][0]['_editorialorbit'];

		$this->assertSame( 'https://editorialorbit.com/docs/json-feed-extension/v1', $ext['about'] );
		$this->assertSame( array( 'region' => array( 'apac' ) ), $ext['labels'] );
		$this->assertSame( 7, $ext['fields']['reading_time'] );
		$this->assertSame( wp_get_attachment_url( $image ), $ext['fields']['hero'] );
		$this->assertArrayNotHasKey( 'internal_note', $ext['fields'] );
		$this->assertArrayNotHasKey( 'campaign', $ext, 'TC-FEED-003f: no campaign while expose_campaigns is off.' );
	}

	/**
	 * TC-FEED-003c: nothing marked (and no image) → no `_editorialorbit`.
	 *
	 * @covers TC-FEED-003c
	 * @covers TC-FEED-003f
	 */
	public function test_extension_omitted_when_nothing_is_marked(): void {
		$this->label_type( 'region', true, false );
		$this->task( $this->publish( 'Plain' ), $this->campaign( 'Hidden' ) );

		$this->assertArrayNotHasKey( '_editorialorbit', $this->json_feed()['feed']['items'][0] );
	}

	/**
	 * TC-FEED-003d: no brief, comment, workflow state, assignee or analytics anywhere.
	 *
	 * @covers TC-FEED-003d
	 */
	public function test_private_data_never_in_the_feed(): void {
		$region = $this->label_type( 'region', true, true );
		$post   = $this->publish( 'Guarded' );
		wp_set_object_terms( $post, array( 'apac' ), $region );
		$this->task( $post );
		self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post,
				'comment_content'  => 'COMMENT-BODY-XYZ',
				'comment_approved' => 1,
			)
		);
		update_post_meta( $post, '_eorb_brief', 'BRIEF-TEXT-XYZ' );

		$body = $this->json_feed()['body'];

		foreach ( array( 'COMMENT-BODY-XYZ', 'BRIEF-TEXT-XYZ', 'assignee', 'workflow', 'brief', 'pageviews', 'sessions' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $body );
		}
	}
}
