<?php
/**
 * Rights expiry for the editors (EO-LIB-005 AC3, EO-LIB-010): `eorb_expiry` on the media
 * modal's attachment JSON and on `/wp/v2/media`, and the block editor script.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Library;

use WP_REST_Request;
use WP_REST_Response;

/**
 * What the editors read to warn and badge.
 */
final class EditorExpiryTest extends LibraryTestCase {

	/**
	 * The media modal's attachment JSON carries the expiry the insert warning reads.
	 *
	 * @covers TC-LIB-005e
	 */
	public function test_attachment_json_carries_the_expiry(): void {
		$this->sign_in( 'author' );
		$expired = $this->attachment( 'old-hero.png' );
		$plain   = $this->attachment( 'plain.png' );
		$this->assets()->upsert( $expired, array( 'expires_on' => '2026-11-30' ) );

		$json = wp_prepare_attachment_for_js( $expired );
		$this->assertIsArray( $json );
		$this->assertSame( '2026-11-30', $json['eorb_expiry']['expires_on'] );
		$this->assertSame( current_datetime()->format( 'Y-m-d' ) > '2026-11-30', $json['eorb_expiry']['expired'] );

		$json = wp_prepare_attachment_for_js( $plain );
		$this->assertIsArray( $json );
		$this->assertArrayHasKey( 'eorb_expiry', $json );
		$this->assertNull( $json['eorb_expiry'] );
	}

	/**
	 * `/wp/v2/media` carries `eorb_expiry` for people who can upload files, for the block
	 * editor and the Write tab badge; others get null.
	 *
	 * @covers TC-LIB-010
	 */
	public function test_media_rest_field(): void {
		$this->sign_in( 'editor' );
		$expired = $this->attachment( 'old-hero.png' );
		$soon    = $this->attachment( 'new-hero.png' );
		$this->assets()->upsert( $expired, array( 'expires_on' => current_datetime()->modify( '-1 day' )->format( 'Y-m-d' ) ) );
		$this->assets()->upsert( $soon, array( 'expires_on' => current_datetime()->modify( '+10 days' )->format( 'Y-m-d' ) ) );

		$response = $this->media( $expired );
		$this->assertSame( 200, $response->get_status() );
		$data = (array) $response->get_data();
		$this->assertTrue( $data['eorb_expiry']['expired'] );
		$this->assertSame( 'expired', $data['eorb_expiry']['state'] );

		$data = (array) $this->media( $soon )->get_data();
		$this->assertFalse( $data['eorb_expiry']['expired'] );
		$this->assertSame( 'expiring', $data['eorb_expiry']['state'] );
		$this->assertSame( 10, $data['eorb_expiry']['days'] );

		wp_set_current_user( 0 );
		$data = (array) $this->media( $expired )->get_data();
		$this->assertNull( $data['eorb_expiry'] ?? null );
	}

	/**
	 * The block editor gets the expired-image script only for people who can upload files.
	 *
	 * @covers TC-LIB-005e
	 */
	public function test_block_editor_script(): void {
		set_current_screen( 'post' );
		$this->sign_in( 'contributor' );
		do_action( 'enqueue_block_editor_assets' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook under test.
		$this->assertFalse( wp_script_is( 'editorialorbit-library-editor', 'enqueued' ) );

		$this->sign_in( 'author' );
		do_action( 'enqueue_block_editor_assets' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook under test.
		$this->assertTrue( wp_script_is( 'editorialorbit-library-editor', 'enqueued' ) );
		wp_dequeue_script( 'editorialorbit-library-editor' );
		set_current_screen( 'front' );
	}

	/**
	 * `GET /wp/v2/media/{id}`.
	 *
	 * @param int $id Attachment.
	 */
	private function media( int $id ): WP_REST_Response {
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/media/' . $id ) );
	}
}
