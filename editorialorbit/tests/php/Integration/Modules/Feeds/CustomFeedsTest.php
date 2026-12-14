<?php
/**
 * Custom feeds: admin routes, serving, caching and tokens (EO-FEED-005, 006, 008).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Feeds;

use EditorialOrbit\Modules\Feeds\CustomFeeds\CustomFeedRepository;
use EditorialOrbit\Modules\Feeds\CustomFeeds\FeedCache;
use EditorialOrbit\Modules\Feeds\CustomFeeds\FeedRouter;
use EditorialOrbit\Modules\Feeds\FeedResponse;
use EditorialOrbit\Modules\Sites\Schema as SitesSchema;

/**
 * Feeds are free and have no limit (R370); every route needs `eorb_manage_integrations`.
 *
 * @covers TC-FEED-005
 */
final class CustomFeedsTest extends FeedsTestCase {

	/**
	 * The publish targets table (from the Sites module) exists, made before the transaction.
	 */
	public function set_up(): void {
		$schema = new SitesSchema();
		if ( ! $schema->is_current() || array() !== $schema->missing() ) {
			$schema->install();
		}
		parent::set_up();
	}

	/**
	 * Drop the Sites tables again so other suites see only theirs.
	 */
	public static function tear_down_after_class(): void {
		( new SitesSchema() )->drop();
		parent::tear_down_after_class();
	}

	/**
	 * A valid create body.
	 *
	 * @param array<string, mixed> $over Overrides.
	 * @return array<string, mixed>
	 */
	private static function body( array $over = array() ): array {
		return $over + array(
			'name'          => 'Partner newsletter',
			'slug'          => 'partner-newsletter',
			'formats'       => array( 'rss', 'atom', 'json' ),
			'selection'     => array(
				'targeted' => true,
				'rule'     => array( 'category' => array( (int) get_option( 'default_category' ) ) ),
			),
			'item_count'    => 20,
			'content_mode'  => 'excerpt',
			'include_image' => true,
			'extensions'    => array(
				'labels' => array( 'content_pillar' ),
				'fields' => array( 'target_market' ),
			),
			'visibility'    => 'public',
		);
	}

	/**
	 * Create a feed through REST as an administrator.
	 *
	 * @param array<string, mixed> $over Overrides.
	 * @return array<string, mixed>
	 */
	private function create_feed( array $over = array() ): array {
		if ( 0 === get_current_user_id() ) {
			$this->sign_in( 'administrator' );
		}
		$response = $this->call( 'POST', '/feeds', self::body( $over ) );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * Serve a feed.
	 *
	 * @param string                $slug    Slug.
	 * @param string                $format  Format.
	 * @param string                $token   Token.
	 * @param array<string, string> $request Request headers.
	 */
	private function serve( string $slug, string $format, string $token = '', array $request = array() ): FeedResponse {
		return $this->container()->get( FeedRouter::class )->serve( $slug, $format, $token, $request );
	}

	/**
	 * TC-FEED-005: create, list with URLs and an activity entry.
	 *
	 * @covers TC-FEED-005
	 */
	public function test_create_and_list(): void {
		$this->publish( 'Item' );
		$feed = $this->create_feed();

		$this->assertStringEndsWith( 'partner-newsletter.rss', str_replace( '?eorb_feed=partner-newsletter&eorb_feed_format=rss', 'partner-newsletter.rss', ( (array) $feed['urls'] )['rss'] ) );
		$this->assertSame( 'public', $feed['visibility'] );
		$this->assertArrayNotHasKey( 'token', $feed );

		$list = $this->call( 'GET', '/feeds' )->get_data();
		$this->assertCount( 1, $list );
		$this->assertSame( 1, $list[0]['items_now'] );
		$this->assertArrayHasKey( 'updated_at', $list[0] );

		global $wpdb;
		$this->assertSame( 'feed.created', $wpdb->get_var( $wpdb->prepare( 'SELECT action FROM %i WHERE object_type = %s AND object_id = %d', $wpdb->prefix . 'eorb_activity', 'feed', $feed['id'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- assertion.
	}

	/**
	 * TC-FEED-005b: validation and duplicate slugs; nothing stored.
	 *
	 * @covers TC-FEED-005b
	 */
	public function test_validation(): void {
		$this->create_feed();
		$bad = array(
			array( 'name' => str_repeat( 'n', 101 ) ),
			array( 'slug' => 'Bad Slug' ),
			array( 'formats' => array() ),
			array( 'item_count' => 0 ),
			array( 'item_count' => 101 ),
		);
		foreach ( $bad as $index => $over ) {
			$response = $this->call( 'POST', '/feeds', self::body( $over + array( 'slug' => 'new-' . $index ) ) );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $over ) );
		}
		$dupe = $this->call( 'POST', '/feeds', self::body() );
		$this->assertSame( 409, $dupe->get_status() );
		$this->assertSame( 'eorb_slug_exists', $dupe->get_data()['code'] );

		$this->assertSame( 1, $this->container()->get( CustomFeedRepository::class )->list()['total'] );
	}

	/**
	 * TC-FEED-005c: changing the rule changes the items and bumps the settings version.
	 *
	 * @covers TC-FEED-005c
	 */
	public function test_edit_selection(): void {
		$pillar = $this->label_type( 'content_pillar', true, false );
		$priced = $this->publish( 'Pricing post' );
		wp_set_object_terms( $priced, array( 'pricing' ), $pillar );
		$other = self::factory()->category->create();
		$this->publish( 'Other post', array( 'post_category' => array( $other ) ) );
		$feed = $this->create_feed();

		$before = $this->call( 'GET', '/feeds/' . $feed['id'] . '/items' )->get_data();
		$this->assertCount( 1, $before );
		$this->assertSame( 'rule', $before[0]['included_by'] );

		$patched = $this->call(
			'PATCH',
			'/feeds/' . $feed['id'],
			array(
				'selection' => array(
					'targeted' => true,
					'rule'     => array( 'label' => array( 'content_pillar:pricing' ) ),
				),
			)
		)->get_data();
		$this->assertSame( $feed['settings_version'] + 1, $patched['settings_version'] );

		$after = $this->call( 'GET', '/feeds/' . $feed['id'] . '/items' )->get_data();
		$this->assertSame( array( 'Pricing post' ), array_column( $after, 'title' ) );
	}

	/**
	 * TC-FEED-005d (back end): delete → soft-deleted, 410 Gone, targets removed.
	 *
	 * @covers TC-FEED-005d
	 */
	public function test_delete(): void {
		$feed = $this->create_feed();
		$repo = $this->container()->get( CustomFeedRepository::class );
		$task = $this->task( $this->publish( 'Targeted' ) );
		$repo->add_target( $task, (int) $feed['id'], 'live' );

		$deleted = $this->call( 'DELETE', '/feeds/' . $feed['id'] )->get_data();
		$this->assertSame(
			array(
				'deleted'         => true,
				'targets_removed' => 1,
			),
			$deleted
		);
		$this->assertNotNull( $repo->find( (int) $feed['id'] )->deleted_at );
		$this->assertSame( 410, $this->serve( 'partner-newsletter', 'rss' )->status );
		$this->assertSame( 410, $this->serve( 'partner-newsletter', 'json' )->status );
		$this->assertSame( 'removed', $repo->target( $task, (int) $feed['id'] )['status'] );
	}

	/**
	 * TC-FEED-005e: an editor can't manage feeds but gets `id, name` for the picker.
	 *
	 * @covers TC-FEED-005e
	 * @covers TC-FEED-005f
	 */
	public function test_permissions_and_no_limit(): void {
		$this->create_feed();
		for ( $i = 2; $i <= 5; $i++ ) {
			$this->create_feed( array( 'slug' => 'feed-' . $i ) );
		}
		$this->assertCount( 5, $this->call( 'GET', '/feeds' )->get_data(), 'TC-FEED-005f: no limit.' );

		$this->sign_in( 'editor' );
		$this->assertSame( 403, $this->call( 'POST', '/feeds', self::body( array( 'slug' => 'editor-feed' ) ) )->get_status() );
		$picker = $this->call( 'GET', '/feeds' )->get_data();
		$this->assertSame( array( 'id', 'name' ), array_keys( $picker[0] ) );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/feeds' )->get_status() );
	}

	/**
	 * TC-FEED-006: every format, content types, items with their fields and extensions.
	 *
	 * @covers TC-FEED-006
	 */
	public function test_serves_every_format(): void {
		$pillar = $this->label_type( 'content_pillar', true, false );
		$author = self::factory()->user->create( array( 'display_name' => 'Rae Lin' ) );
		$post   = $this->publish(
			'Q4 pricing explainer',
			array(
				'post_author' => $author,
				'tags_input'  => array( 'tiers' ),
			)
		);
		wp_set_object_terms( $post, array( 'pricing' ), $pillar );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post );
		set_post_thumbnail( $post, $image );
		update_post_meta( $image, '_wp_attachment_image_alt', 'A field of canola' );
		$field = $this->field( 'target_market', 'text', false );
		$this->field_value( $field, $this->task( $post ), 'EMEA' );
		$this->publish( 'Second' );
		$this->create_feed();

		$rss = $this->serve( 'partner-newsletter', 'rss' );
		$this->assertSame( 200, $rss->status );
		$this->assertSame( 'application/rss+xml; charset=UTF-8', $rss->headers['Content-Type'] );
		$xml = simplexml_load_string( $rss->body );
		$this->assertNotFalse( $xml );
		$this->assertSame( 'Second', (string) $xml->channel->item[0]->title, 'Newest first.' );
		$item = $xml->channel->item[1];
		$this->assertSame( 'Q4 pricing explainer', (string) $item->title );
		$this->assertSame( 'Summary of Q4 pricing explainer', (string) $item->description );
		$this->assertSame( 'Rae Lin', (string) $item->children( 'http://purl.org/dc/elements/1.1/' )->creator );
		$this->assertNotEmpty( (string) $item->enclosure['url'] );
		$media = $item->children( 'http://search.yahoo.com/mrss/' )->content;
		$this->assertSame( 'image', (string) $media->attributes()['medium'] );
		$this->assertSame( 'A field of canola', (string) $media->description );
		$eo = $item->children( 'https://editorialorbit.com/ns/feed/1.0' );
		$this->assertSame( 'pricing', (string) $eo->labels->label );
		$this->assertSame( 'EMEA', (string) $eo->field );
		$this->assertStringContainsString( 'xmlns:media="http://search.yahoo.com/mrss/"', $rss->body );

		$atom = $this->serve( 'partner-newsletter', 'atom' );
		$this->assertSame( 'application/atom+xml; charset=UTF-8', $atom->headers['Content-Type'] );
		$doc = simplexml_load_string( $atom->body );
		$this->assertNotFalse( $doc );
		$this->assertCount( 2, $doc->entry );
		$this->assertSame( 'Rae Lin', (string) $doc->entry[1]->author->name );

		$json = $this->serve( 'partner-newsletter', 'json' );
		$this->assertSame( 'application/feed+json; charset=UTF-8', $json->headers['Content-Type'] );
		$feed = json_decode( $json->body, true );
		$this->assertSame( array(), JsonFeedSchema::errors( $feed ) );
		$entry = $feed['items'][1];
		$this->assertSame( array( 'content_pillar' => array( 'pricing' ) ), $entry['_editorialorbit']['labels'] );
		$this->assertSame( array( 'target_market' => 'EMEA' ), $entry['_editorialorbit']['fields'] );
		$this->assertSame( 'A field of canola', $entry['_editorialorbit']['image_alt'] );
		$this->assertContains( 'tiers', $entry['tags'] );
		$this->assertArrayNotHasKey( 'content_html', $entry, 'Excerpt mode.' );
	}

	/**
	 * TC-FEED-006b, TC-FEED-006g: disabled format, unknown slug and a connected site answer 404.
	 *
	 * @covers TC-FEED-006b
	 * @covers TC-FEED-006g
	 */
	public function test_not_found_cases(): void {
		$this->create_feed( array( 'formats' => array( 'rss' ) ) );

		$this->assertSame( 404, $this->serve( 'partner-newsletter', 'atom' )->status );
		$this->assertSame( 404, $this->serve( 'nope', 'rss' )->status );
		$this->assertSame( 200, $this->serve( 'partner-newsletter', 'rss' )->status );

		update_option( 'eorb_site_mode', 'connected' );
		$this->assertSame( 404, $this->serve( 'partner-newsletter', 'rss' )->status );
		delete_option( 'eorb_site_mode' );
	}

	/**
	 * TC-FEED-006c, TC-FEED-008, TC-FEED-008b: private feeds need the token; regenerating stops
	 * the old one at once; only the hash and last 4 are stored; activity never holds the token.
	 *
	 * @covers TC-FEED-006c
	 * @covers TC-FEED-008
	 * @covers TC-FEED-008b
	 */
	public function test_private_feed_and_token(): void {
		$feed  = $this->create_feed( array( 'visibility' => 'private' ) );
		$token = $feed['token'];
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $token );
		$this->assertSame( substr( $token, -4 ), $feed['token_last4'] );

		$this->assertSame( 401, $this->serve( 'partner-newsletter', 'rss' )->status );
		$this->assertSame( 401, $this->serve( 'partner-newsletter', 'rss', 'wrong' )->status );
		$ok = $this->serve( 'partner-newsletter', 'rss', $token );
		$this->assertSame( 200, $ok->status );
		$this->assertSame( 'noindex', $ok->headers['X-Robots-Tag'] );
		$this->assertStringStartsWith( 'private', $ok->headers['Cache-Control'] );
		$this->assertSame( 200, $this->serve( 'partner-newsletter', 'json', '', array( 'authorization' => 'Bearer ' . $token ) )->status );

		$this->assertSame( 400, $this->call( 'POST', '/feeds/' . $feed['id'] . '/regenerate-token' )->get_status() );
		$new = $this->call( 'POST', '/feeds/' . $feed['id'] . '/regenerate-token', array( 'confirm' => true ) )->get_data();
		$this->assertNotSame( $token, $new['token'] );
		$this->assertSame( 401, $this->serve( 'partner-newsletter', 'rss', $token )->status );
		$this->assertSame( 200, $this->serve( 'partner-newsletter', 'rss', $new['token'] )->status );
		$this->assertStringContainsString( 'token=' . $new['token'], ( (array) $new['urls'] )['rss'] );

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'eorb_feeds', $feed['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- assertion.
		$this->assertSame( hash( 'sha256', $new['token'] ), $row['token_hash'] );
		$this->assertSame( substr( $new['token'], -4 ), $row['token_last4'] );
		$this->assertStringNotContainsString( $new['token'], (string) wp_json_encode( $row ) );
		$this->assertSame( substr( $new['token'], -4 ), $this->call( 'GET', '/feeds/' . $feed['id'] )->get_data()['token_last4'] );

		$log = (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE object_type = %s', $wpdb->prefix . 'eorb_activity', 'feed' ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- assertion.
		$this->assertStringContainsString( 'feed.token_regenerated', $log );
		$this->assertStringNotContainsString( $token, $log );
		$this->assertStringNotContainsString( $new['token'], $log );
	}

	/**
	 * TC-FEED-008c: a public feed has no token to regenerate.
	 *
	 * @covers TC-FEED-008c
	 */
	public function test_public_feed_has_no_token(): void {
		$feed = $this->create_feed();

		$this->assertSame( 409, $this->call( 'POST', '/feeds/' . $feed['id'] . '/regenerate-token', array( 'confirm' => true ) )->get_status() );
	}

	/**
	 * TC-FEED-006d, TC-FEED-006e: 304 on a match; the ETag and cache change with the post, the
	 * feed's settings and the format.
	 *
	 * @covers TC-FEED-006d
	 * @covers TC-FEED-006e
	 */
	public function test_conditional_requests_and_invalidation(): void {
		$post = $this->publish( 'Cached' );
		$feed = $this->create_feed();
		$id   = (int) $feed['id'];

		$first = $this->serve( 'partner-newsletter', 'rss' );
		$this->assertSame( 304, $this->serve( 'partner-newsletter', 'rss', '', array( 'if-none-match' => $first->headers['ETag'] ) )->status );
		$this->assertSame( 304, $this->serve( 'partner-newsletter', 'rss', '', array( 'if-modified-since' => $first->headers['Last-Modified'] ) )->status );
		$this->assertNotSame( $first->headers['ETag'], $this->serve( 'partner-newsletter', 'atom' )->headers['ETag'] );
		$this->assertNotFalse( get_transient( FeedCache::key( $id, 'rss' ) ) );

		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'Cached, edited',
			)
		);
		$this->assertFalse( get_transient( FeedCache::key( $id, 'rss' ) ), 'Post change drops the cache.' );
		$this->force_status( $post, 'publish' );
		$edited = $this->serve( 'partner-newsletter', 'rss' );
		$this->assertStringContainsString( 'Cached, edited', $edited->body );

		$this->call( 'PATCH', '/feeds/' . $id, array( 'item_count' => 5 ) );
		$this->assertFalse( get_transient( FeedCache::key( $id, 'rss' ) ), 'Saving the feed drops the cache.' );
		$this->assertNotSame( $edited->headers['ETag'], $this->serve( 'partner-newsletter', 'rss' )->headers['ETag'] );
	}

	/**
	 * TC-FEED-006f: only published posts; no drafts, password posts, preview copies or private data.
	 *
	 * @covers TC-FEED-006f
	 */
	public function test_only_public_posts(): void {
		$this->publish( 'Live' );
		$this->publish( 'Draft', array( 'post_status' => 'draft' ) );
		$this->publish( 'Locked', array( 'post_password' => 'x' ) );
		register_post_status( 'eorb-preview', array( 'public' => false ) );
		$this->publish( 'Preview copy', array( 'post_status' => 'eorb-preview' ) );
		$this->create_feed( array( 'content_mode' => 'full' ) );

		foreach ( array( 'rss', 'atom', 'json' ) as $format ) {
			$body = $this->serve( 'partner-newsletter', $format )->body;
			$this->assertStringContainsString( 'Live', $body, $format );
			foreach ( array( 'Draft', 'Locked', 'Preview copy', 'workflow', 'brief' ) as $needle ) {
				$this->assertStringNotContainsString( $needle, $body, $format . ': ' . $needle );
			}
		}
	}

	/**
	 * TC-FEED-006h (automated equivalent): RSS and Atom are well-formed with the expected roots and
	 * namespaces; JSON passes the offline JSON Feed 1.1 check (M4-T35).
	 *
	 * @covers TC-FEED-006h
	 */
	public function test_outputs_validate_offline(): void {
		$post  = $this->publish( 'Ampersand & <angle> "quotes"', array( 'post_content' => '<p>Has ]]> inside</p>' ) );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post );
		set_post_thumbnail( $post, $image );
		$this->create_feed( array( 'content_mode' => 'full' ) );

		$rss = new \DOMDocument();
		$this->assertTrue( $rss->loadXML( $this->serve( 'partner-newsletter', 'rss' )->body ) );
		$root = $rss->documentElement; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		$this->assertSame( 'rss', $root->nodeName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		$this->assertSame( '2.0', $root->getAttribute( 'version' ) );
		$this->assertSame( 1, $rss->getElementsByTagNameNS( 'http://www.w3.org/2005/Atom', 'link' )->length );
		$this->assertStringContainsString( 'Has ]]&gt; inside', $rss->getElementsByTagNameNS( 'http://purl.org/rss/1.0/modules/content/', 'encoded' )->item( 0 )->textContent );

		$atom = new \DOMDocument();
		$this->assertTrue( $atom->loadXML( $this->serve( 'partner-newsletter', 'atom' )->body ) );
		$this->assertSame( 'http://www.w3.org/2005/Atom', $atom->documentElement->namespaceURI ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		foreach ( array( 'id', 'title', 'updated' ) as $required ) {
			$this->assertGreaterThan( 0, $atom->getElementsByTagName( $required )->length, $required );
		}

		$json = json_decode( $this->serve( 'partner-newsletter', 'json' )->body, true );
		$this->assertSame( array(), JsonFeedSchema::errors( $json ) );
		$this->assertStringStartsWith( 'Ampersand & ', $json['items'][0]['title'], 'Decoded once, not double-escaped.' );
	}
}
