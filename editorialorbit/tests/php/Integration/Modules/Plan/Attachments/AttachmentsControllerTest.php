<?php
/**
 * Task files: uploads and Media Library items (M1-T75).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan\Attachments;

use EditorialOrbit\Tests\Integration\Modules\Plan\Watchers\TaskExtrasTestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * EO-PLAN-035.
 */
final class AttachmentsControllerTest extends TaskExtrasTestCase {

	/**
	 * A 1×1 PNG.
	 */
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	/**
	 * Temporary files to remove.
	 *
	 * @var list<string>
	 */
	private array $temp = array();

	public function tear_down(): void {
		foreach ( $this->temp as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test clean-up.
			}
		}
		parent::tear_down();
	}

	/**
	 * Upload one file and pick two Media Library items: three listed with thumbnail, name, size,
	 * who and when; the upload is a Media Library attachment. Also in `include[]=attachments`.
	 *
	 * @covers TC-PLAN-035
	 */
	public function test_upload_and_pick_library_items(): void {
		$writer = $this->sign_in( 'author' );
		$task   = $this->make_task();

		$uploaded = $this->upload( $task, 'cover.png', (string) base64_decode( self::PNG ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- test fixture.
		$this->assertSame( 201, $uploaded->get_status(), (string) wp_json_encode( $uploaded->get_data() ) );
		$item = $uploaded->get_data()[0];
		$this->assertSame( 'upload', $item['kind'] );
		$this->assertSame( 'image/png', $item['mime'] );
		$this->assertSame( 'cover', $item['title'] );
		$this->assertGreaterThan( 0, $item['size'] );
		$this->assertNotSame( '', $item['thumb'] );
		$this->assertSame( $writer, $item['added_by']['id'] );
		$this->assertNotNull( $item['created_at'] );
		$this->assertSame( 'attachment', get_post_type( $item['attachment_id'] ) );
		$this->assertArrayHasKey( 'expires_on', $item );
		$this->assertNull( $item['expires_on'] );
		$this->assertFalse( $item['expired'] );

		$media  = array(
			self::factory()->attachment->create(
				array(
					'post_mime_type' => 'application/pdf',
					'post_title'     => 'Brief.pdf',
				)
			),
			self::factory()->attachment->create(
				array(
					'post_mime_type' => 'image/jpeg',
					'post_title'     => 'Photo',
				)
			),
		);
		$picked = $this->call( 'POST', "/tasks/$task/attachments", array( 'attachment_ids' => $media ) );
		$this->assertSame( 201, $picked->get_status(), (string) wp_json_encode( $picked->get_data() ) );
		$this->assertSame( array( 'library', 'library' ), array_column( $picked->get_data(), 'kind' ) );

		$list = $this->call( 'GET', "/tasks/$task/attachments" )->get_data();
		$this->assertCount( 3, $list );
		$this->assertSame( array( 'cover', 'Brief.pdf', 'Photo' ), array_column( $list, 'title' ) );

		$this->assertCount( 3, $this->call( 'GET', "/tasks/$task", array( 'include' => array( 'attachments' ) ) )->get_data()['attachments'] );
		$this->assertSame( 3, count( array_keys( $this->actions( $task ), 'task.attachment_added', true ) ) );

		$again = $this->call( 'POST', "/tasks/$task/attachments", array( 'attachment_ids' => array( $media[0] ) ) );
		$this->assertSame( 201, $again->get_status() );
		$this->assertCount( 3, $this->call( 'GET', "/tasks/$task/attachments" )->get_data() ); // No duplicate row.
	}

	/**
	 * Over the site's upload limit: 413; a type the site doesn't accept: 415.
	 *
	 * @covers TC-PLAN-035b
	 */
	public function test_size_and_type_are_refused(): void {
		$this->sign_in( 'author' );
		$task = $this->make_task();
		add_filter( 'upload_size_limit', static fn(): int => 2 * MB_IN_BYTES );

		$big = $this->upload( $task, 'big.png', str_repeat( '0', 3 * MB_IN_BYTES ) );
		$this->assertSame( 413, $big->get_status() );
		$this->assertSame( 'eorb_file_too_large', $big->get_data()['code'] );

		$exe = $this->upload( $task, 'setup.exe', 'MZ not really a program' );
		$this->assertSame( 415, $exe->get_status() );
		$this->assertSame( 'eorb_file_type', $exe->get_data()['code'] );

		$this->assertSame( array(), $this->call( 'GET', "/tasks/$task/attachments" )->get_data() );
	}

	/**
	 * Removing unlinks the file from the task; it stays in the Media Library.
	 *
	 * @covers TC-PLAN-035c
	 */
	public function test_remove_keeps_media(): void {
		$this->sign_in( 'editor' );
		$task  = $this->make_task();
		$media = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$row   = $this->call( 'POST', "/tasks/$task/attachments", array( 'attachment_ids' => array( $media ) ) )->get_data()[0];

		$this->assertSame( array( 'deleted' => true ), $this->call( 'DELETE', "/tasks/$task/attachments/{$row['id']}" )->get_data() );
		$this->assertSame( array(), $this->call( 'GET', "/tasks/$task/attachments" )->get_data() );
		$this->assertSame( 'attachment', get_post_type( $media ) );
		$this->assertContains( 'task.attachment_removed', $this->actions( $task ) );
		$this->assertSame( 404, $this->call( 'DELETE', "/tasks/$task/attachments/{$row['id']}" )->get_status() );
	}

	/**
	 * Adding needs `upload_files`; a task the user can't see answers 404; signed out 401.
	 */
	public function test_permissions(): void {
		$this->sign_in( 'administrator' );
		$hidden = $this->make_task();

		$this->sign_in( 'contributor' ); // No upload_files.
		$own = $this->make_task( array( 'create_post' => false ) );
		$this->assertSame( 403, $this->call( 'POST', "/tasks/$own/attachments", array( 'attachment_ids' => array( 1 ) ) )->get_status() );
		$this->assertSame( 200, $this->call( 'GET', "/tasks/$own/attachments" )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', "/tasks/$hidden/attachments" )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', "/tasks/$own/attachments" )->get_status() );
	}

	/**
	 * Send a multipart upload.
	 *
	 * @param int    $task     Task ID.
	 * @param string $name     File name.
	 * @param string $contents File contents.
	 */
	private function upload( int $task, string $name, string $contents ): WP_REST_Response {
		$tmp = (string) wp_tempnam( $name );
		file_put_contents( $tmp, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$this->temp[] = $tmp;

		$request = new WP_REST_Request( 'POST', "/editorialorbit/v1/tasks/$task/attachments" );
		$request->set_file_params(
			array(
				'file' => array(
					'name'     => $name,
					'type'     => 'application/octet-stream',
					'tmp_name' => $tmp,
					'error'    => UPLOAD_ERR_OK,
					'size'     => strlen( $contents ),
				),
			)
		);

		return rest_get_server()->dispatch( $request );
	}
}
