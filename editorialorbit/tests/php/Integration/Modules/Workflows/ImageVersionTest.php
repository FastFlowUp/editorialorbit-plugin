<?php
/**
 * Edit image back end: crop, resize, rotate, flip as a new version (M1-T135, R66, EO-WF-045).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Media\ImageVersionService;

/**
 * `POST /images/{id}/edit` with real image files: the original never changes (bytes, metadata,
 * backup sizes), the new version is rotated, flipped, cropped and resized, named
 * `{name}-edited-{n}`, linked with `_eorb_edited_from`, and with `set_featured` becomes the
 * task's featured image with the same alt text and caption.
 *
 * @covers TC-WF-045b
 * @covers TC-WF-045c
 * @covers TC-WF-045
 */
final class ImageVersionTest extends WorkflowsTestCase {

	/**
	 * Attachments made by the test (files deleted in tear_down).
	 *
	 * @var list<int>
	 */
	private array $made = array();

	public function tear_down(): void {
		foreach ( $this->made as $id ) {
			wp_delete_attachment( $id, true );
		}
		$this->made = array();
		remove_all_actions( 'eorb_image_version_created' );
		parent::tear_down();
	}

	/**
	 * A 400 × 200 PNG in the Library: left half red, right half blue, a green square at the top
	 * left, so rotation and flips can be seen.
	 *
	 * @param string $name File name.
	 */
	private function upload_png( string $name = '' ): int {
		$name  = '' === $name ? 'lumen-dashboard-' . strtolower( wp_generate_password( 6, false, false ) ) . '.png' : $name;
		$image = imagecreatetruecolor( 400, 200 );
		imagefilledrectangle( $image, 0, 0, 199, 199, (int) imagecolorallocate( $image, 255, 0, 0 ) );
		imagefilledrectangle( $image, 200, 0, 399, 199, (int) imagecolorallocate( $image, 0, 0, 255 ) );
		imagefilledrectangle( $image, 0, 0, 39, 39, (int) imagecolorallocate( $image, 0, 255, 0 ) );
		$file = get_temp_dir() . $name;
		imagepng( $image, $file );

		return $this->upload_file( $file, 'Lumen onboarding dashboard' );
	}

	/**
	 * Upload a file into the Library.
	 *
	 * @param string $file  Path.
	 * @param string $title Title.
	 */
	private function upload_file( string $file, string $title ): int {
		$id = (int) self::factory()->attachment->create_upload_object( $file );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_title'   => $title,
				'post_excerpt' => 'The new dashboard',
			)
		);
		update_post_meta( $id, '_wp_attachment_image_alt', 'Lumen onboarding dashboard' );
		$this->made[] = $id;

		return $id;
	}

	/**
	 * RGB of a pixel of an image file.
	 *
	 * @param string $file File.
	 * @param int    $x    X.
	 * @param int    $y    Y.
	 * @return array{0: int, 1: int, 2: int}
	 */
	private static function rgb( string $file, int $x, int $y ): array {
		$image = imagecreatefromstring( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test read.
		$color = imagecolorat( $image, $x, $y );

		return array( ( $color >> 16 ) & 0xff, ( $color >> 8 ) & 0xff, $color & 0xff );
	}

	/**
	 * Whether a colour is near another.
	 *
	 * @param array{0: int, 1: int, 2: int} $expected Expected.
	 * @param array{0: int, 1: int, 2: int} $actual   Actual.
	 * @param string                        $message  Message.
	 */
	private function assertColor( array $expected, array $actual, string $message ): void {
		foreach ( array( 0, 1, 2 ) as $channel ) {
			$this->assertEqualsWithDelta( $expected[ $channel ], $actual[ $channel ], 30, $message . ' ' . implode( ',', $actual ) );
		}
	}

	/**
	 * Everything about the original that must never change.
	 *
	 * @param int $id Attachment.
	 * @return array<string, mixed>
	 */
	private static function fingerprint( int $id ): array {
		$file  = (string) get_attached_file( $id );
		$sizes = array();
		$meta  = wp_get_attachment_metadata( $id );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			$path                   = dirname( $file ) . '/' . $size['file'];
			$sizes[ $size['file'] ] = hash_file( 'sha256', $path );
		}

		return array(
			'file'         => hash_file( 'sha256', $file ),
			'original'     => hash_file( 'sha256', (string) wp_get_original_image_path( $id ) ),
			'sizes'        => $sizes,
			'meta'         => $meta,
			'backup_sizes' => get_post_meta( $id, '_wp_attachment_backup_sizes', true ),
			'attached'     => get_post_meta( $id, '_wp_attached_file', true ),
			'post'         => get_post( $id )->to_array(),
			'alt'          => get_post_meta( $id, '_wp_attachment_image_alt', true ),
		);
	}

	public function test_a_new_version_is_made_and_the_original_never_changes(): void {
		$this->sign_in( 'editor' );
		$original = $this->upload_png();
		$posts    = array( self::factory()->post->create(), self::factory()->post->create() );
		foreach ( $posts as $post_id ) {
			set_post_thumbnail( $post_id, $original );
		}
		$before = self::fingerprint( $original );

		$hooked = array();
		add_action(
			'eorb_image_version_created',
			static function ( $new_id, $original_id, $ops ) use ( &$hooked ): void {
				$hooked = array( $new_id, $original_id, $ops );
			},
			10,
			3
		);

		// Rotate right (400 × 200 becomes 200 × 400), mirror, then keep the top half.
		$response = $this->call(
			'POST',
			'/images/' . $original . '/edit',
			array(
				'crop'   => array(
					'x' => 0,
					'y' => 0,
					'w' => 200,
					'h' => 200,
				),
				'rotate' => 90,
				'flip'   => array(
					'h' => true,
					'v' => false,
				),
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data         = $response->get_data();
		$new_id       = (int) $data['attachment_id'];
		$this->made[] = $new_id;
		$base         = pathinfo( (string) get_attached_file( $original ), PATHINFO_FILENAME );

		$this->assertSame( $original, $data['edited_from'] );
		$this->assertSame( 200, $data['width'] );
		$this->assertSame( 200, $data['height'] );
		$this->assertSame( $base . '-edited-1.png', $data['file'] );
		$this->assertSame( 'image/png', get_post_mime_type( $new_id ) );
		$this->assertSame( $original, (int) get_post_meta( $new_id, ImageVersionService::EDITED_FROM_META, true ) );
		$this->assertSame( 'Lumen onboarding dashboard (edited)', get_the_title( $new_id ) );
		$this->assertSame( 'Lumen onboarding dashboard', get_post_meta( $new_id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'The new dashboard', get_post_field( 'post_excerpt', $new_id ) );
		$this->assertNotEmpty( wp_get_attachment_metadata( $new_id )['file'] ?? '', 'Made like any upload.' );

		// Rotated clockwise, the green top-left corner is at the top right; mirrored, it is back at
		// the top left. The kept top half is the red (left) half of the original.
		$file = (string) get_attached_file( $new_id );
		$this->assertColor( array( 0, 255, 0 ), self::rgb( $file, 5, 5 ), 'Green corner, top left.' );
		$this->assertColor( array( 255, 0, 0 ), self::rgb( $file, 100, 150 ), 'Red half.' );
		$this->assertColor( array( 255, 0, 0 ), self::rgb( $file, 190, 100 ), 'Red half.' );

		// The original: same bytes, metadata, backup sizes; the other posts still use it.
		$this->assertSame( $before, self::fingerprint( $original ) );
		foreach ( $posts as $post_id ) {
			$this->assertSame( $original, (int) get_post_thumbnail_id( $post_id ) );
		}

		$this->assertSame( $new_id, $hooked[0] );
		$this->assertSame( $original, $hooked[1] );
		$this->assertSame( 90, $hooked[2]['rotate'] );
		$this->assertSame(
			array(
				'h' => true,
				'v' => false,
			),
			$hooked[2]['flip']
		);

		// A second version takes the next number, also when edited from the first version.
		$second = $this->call(
			'POST',
			'/images/' . $new_id . '/edit',
			array(
				'crop'   => array(
					'x' => 0,
					'y' => 0,
					'w' => 200,
					'h' => 200,
				),
				'resize' => array(
					'width'  => 100,
					'height' => 100,
				),
			)
		);
		$this->assertSame( 201, $second->get_status(), (string) wp_json_encode( $second->get_data() ) );
		$this->made[] = (int) $second->get_data()['attachment_id'];
		$this->assertSame( $base . '-edited-2.png', $second->get_data()['file'] );
		$this->assertSame( 100, $second->get_data()['width'] );
		$this->assertSame( 100, $second->get_data()['height'] );
		$this->assertSame( $new_id, (int) get_post_meta( (int) $second->get_data()['attachment_id'], ImageVersionService::EDITED_FROM_META, true ) );
	}

	public function test_set_featured_moves_the_task_image_with_its_text(): void {
		$this->sign_in( 'editor' );
		$id       = $this->make_task( array( 'title' => 'How Lumen cut onboarding time by 40%' ) );
		$original = $this->upload_png();

		$put = $this->call(
			'PUT',
			'/tasks/' . $id . '/featured-image',
			array(
				'attachment_id' => $original,
				'alt'           => 'Lumen dashboard on a laptop',
				'caption'       => 'Lumen, 2026',
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );
		$shape = $put->get_data();
		$this->assertTrue( $shape['edit']['editable'] );
		$this->assertNull( $shape['edit']['reason'] );
		$this->assertSame( 400, $shape['edit']['width'] );
		$this->assertSame( 200, $shape['edit']['height'] );

		$response = $this->call(
			'POST',
			'/images/' . $original . '/edit',
			array(
				'crop'         => array(
					'x' => 10,
					'y' => 0,
					'w' => 382,
					'h' => 200,
				),
				'set_featured' => true,
				'task_id'      => $id,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data         = $response->get_data();
		$this->made[] = (int) $data['attachment_id'];
		$featured     = $data['featured_image'];
		$this->assertSame( $data['attachment_id'], $featured['attachment_id'] );
		$this->assertSame( 'edit', $featured['source'] );
		$this->assertSame( 'Lumen dashboard on a laptop', $featured['alt'] );
		$this->assertSame( 'Lumen, 2026', $featured['caption'] );
		$this->assertSame( $original, $featured['edited_from']['attachment_id'] );
		$this->assertSame( wp_basename( (string) get_attached_file( $original ) ), $featured['edited_from']['file'] );
		$this->assertSame( (int) $data['attachment_id'], (int) get_post_thumbnail_id( (int) $this->task( $id )->post_id ) );
		$this->assertContains( 'featured_image.set', $this->actions( $id ) );
		$this->assertContains( ImageVersionService::ACTIVITY, $this->actions( $id ) );

		// Undo is a PUT of the original: the version stays in the Library.
		$undo = $this->call(
			'PUT',
			'/tasks/' . $id . '/featured-image',
			array(
				'attachment_id' => $original,
				'alt'           => 'Lumen dashboard on a laptop',
				'caption'       => 'Lumen, 2026',
				'source'        => 'library',
			)
		);
		$this->assertSame( 200, $undo->get_status() );
		$this->assertNotNull( get_post( (int) $data['attachment_id'] ) );
	}

	public function test_limits_and_types_that_cannot_be_edited(): void {
		$this->sign_in( 'editor' );
		$original = $this->upload_png();
		$crop     = array(
			'x' => 0,
			'y' => 0,
			'w' => 400,
			'h' => 200,
		);

		$too_big = $this->call(
			'POST',
			'/images/' . $original . '/edit',
			array(
				'crop'   => $crop,
				'resize' => array(
					'width'  => 500,
					'height' => 250,
				),
			)
		);
		$this->assertSame( 400, $too_big->get_status() );
		$this->assertSame( 'eorb_resize_too_large', $too_big->get_data()['code'] );
		$this->assertSame( 'Can\'t be larger than the crop (400 × 200).', $too_big->get_data()['message'] );

		$outside = $this->call(
			'POST',
			'/images/' . $original . '/edit',
			array(
				'crop' => array(
					'x' => 300,
					'y' => 0,
					'w' => 200,
					'h' => 200,
				),
			)
		);
		$this->assertSame( 400, $outside->get_status() );
		$this->assertSame( 'eorb_crop_out_of_bounds', $outside->get_data()['code'] );

		$rotated_outside = $this->call(
			'POST',
			'/images/' . $original . '/edit',
			array(
				'crop'   => $crop,
				'rotate' => 90,
			)
		);
		$this->assertSame( 'eorb_crop_out_of_bounds', $rotated_outside->get_data()['code'], 'Turned, the image is 200 × 400.' );

		foreach ( array(
			array( 'rotate' => 45 ),
			array( 'crop' => 'all' ),
			array(
				'resize' => array(
					'width'  => 8,
					'height' => 8,
				),
			),
		) as $bad ) {
			$response = $this->call( 'POST', '/images/' . $original . '/edit', $bad + array( 'crop' => $crop ) );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $bad ) );
		}

		// SVG and an animated GIF can't be edited.
		$svg          = self::factory()->attachment->create_object(
			'logo.svg',
			0,
			array(
				'post_mime_type' => 'image/svg+xml',
				'post_title'     => 'Logo',
			)
		);
		$svg_response = $this->call( 'POST', '/images/' . $svg . '/edit', array( 'crop' => $crop ) );
		$this->assertSame( 415, $svg_response->get_status() );
		$this->assertSame( 'eorb_image_not_editable', $svg_response->get_data()['code'] );

		$frame = "\x21\xF9\x04\x00\x0A\x00\x00\x00\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
		$gif   = get_temp_dir() . 'spinner.gif';
		file_put_contents( $gif, "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00" . $frame . $frame . "\x3B" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test file.
		$this->assertTrue( ImageVersionService::is_animated_gif( $gif ) );
		$animated     = $this->upload_file( $gif, 'Spinner' );
		$gif_response = $this->call(
			'POST',
			'/images/' . $animated . '/edit',
			array(
				'crop' => array(
					'x' => 0,
					'y' => 0,
					'w' => 1,
					'h' => 1,
				),
			)
		);
		$this->assertSame( 415, $gif_response->get_status() );
		$this->assertSame( 'eorb_image_not_editable', $gif_response->get_data()['code'] );
		$this->assertSame( 'Animated GIFs can\'t be edited here.', $gif_response->get_data()['message'] );
		$this->assertFalse( ImageVersionService::support( $animated )['editable'] );
	}

	/**
	 * `eorb_edit` on `wp/v2/media` (M1-T136): Choose featured image's Edit image knows whether the
	 * server can edit a Library image and the original's size; people without `upload_files` get null.
	 *
	 * @covers TC-WF-045f
	 */
	public function test_media_field_says_whether_edit_image_works(): void {
		$this->sign_in( 'editor' );
		$original = $this->upload_png();

		$get = static function ( int $id ): array {
			$request = new \WP_REST_Request( 'GET', '/wp/v2/media/' . $id );
			$request->set_query_params( array( '_fields' => 'id,eorb_edit' ) );
			$data = rest_get_server()->response_to_data( rest_do_request( $request ), false );

			return is_array( $data ) ? $data : array();
		};

		$this->assertSame(
			array(
				'editable' => true,
				'reason'   => null,
				'width'    => 400,
				'height'   => 200,
			),
			$get( $original )['eorb_edit']
		);

		$this->sign_in( 'contributor' );
		$this->assertNull( $get( $original )['eorb_edit'] ?? null, 'No upload_files.' );
	}

	public function test_permissions(): void {
		$this->sign_in( 'editor' );
		$original = $this->upload_png();
		$crop     = array(
			'crop' => array(
				'x' => 0,
				'y' => 0,
				'w' => 10,
				'h' => 10,
			),
		);

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/images/' . $original . '/edit', $crop )->get_status() );

		$this->sign_in( 'contributor' );
		$this->assertSame( 403, $this->call( 'POST', '/images/' . $original . '/edit', $crop )->get_status(), 'No upload_files.' );

		$this->sign_in( 'author' );
		$this->assertSame( 404, $this->call( 'POST', '/images/999999/edit', $crop )->get_status() );

		// Moving a task's image needs the task's edit rights; the body is checked after.
		$this->sign_in( 'editor' );
		$task = $this->make_task( array( 'title' => 'Someone else\'s task' ) );
		$this->sign_in( 'subscriber' );
		$this->assertSame(
			403,
			$this->call(
				'POST',
				'/images/' . $original . '/edit',
				$crop + array(
					'set_featured' => true,
					'task_id'      => $task,
				)
			)->get_status()
		);
		$this->sign_in( 'editor' );
		$missing = $this->call( 'POST', '/images/' . $original . '/edit', $crop + array( 'set_featured' => true ) );
		$this->assertSame( 400, $missing->get_status() );
	}
}
