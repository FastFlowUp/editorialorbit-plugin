<?php
/**
 * Focal point and crop previews on the featured image, and the focal point carried into an
 * edited version (M3-T61, M3-T63; EO-WF-040, EO-WF-046).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Modules\Images\ImagesServiceProvider;
use EditorialOrbit\Modules\Images\ImagesSettings;
use EditorialOrbit\Modules\Images\Presets\CropBox;
use EditorialOrbit\Modules\Images\Presets\FocalCarry;
use EditorialOrbit\Modules\Images\Presets\FocalCrop;
use EditorialOrbit\Modules\Images\Presets\PresetRegistry;
use EditorialOrbit\Modules\Images\Presets\Regenerator;
use EditorialOrbit\Modules\Images\Rest\ImagesController;
use EditorialOrbit\Modules\Library\Usage\UsageRepository;
use EditorialOrbit\Plugin;

/**
 * `GET /tasks/{id}/featured-image/previews`, `PUT /images/{id}/focal-point` and
 * `eorb_image_version_created` with Image optimisation on.
 *
 * @covers \EditorialOrbit\Modules\Images\Rest\FeaturedPreviewsController
 * @covers \EditorialOrbit\Modules\Images\Presets\FocalCarry
 */
final class FeaturedFocalPointTest extends WorkflowsTestCase {

	/**
	 * Attachments made by the test.
	 *
	 * @var list<int>
	 */
	private array $made = array();

	public function set_up(): void {
		parent::set_up();

		$container = Plugin::instance()->container();
		$existing  = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof ImagesServiceProvider ) {
				$existing = $provider;
			}
		}
		if ( null === $existing ) {
			Plugin::instance()->add_provider( new ImagesServiceProvider() );
		} else {
			if ( ! $container->has( ImagesController::class ) ) {
				$existing->register( $container );
			}
			$existing->boot();
		}
		$switches           = (array) get_option( ModuleLoader::OPTION, array() );
		$switches['images'] = true;
		update_option( ModuleLoader::OPTION, $switches );
		delete_option( ImagesSettings::OPTION );
		$container->get( PresetRegistry::class )->add_sizes();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		foreach ( $this->made as $id ) {
			wp_delete_attachment( $id, true );
		}
		$this->made = array();
		delete_option( ImagesSettings::OPTION );
		parent::tear_down();
	}

	/**
	 * A real PNG in the Library.
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 */
	private function png( int $width, int $height ): int {
		$image = imagecreatetruecolor( $width, $height );
		imagefilledrectangle( $image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate( $image, 40, 90, 200 ) );
		$file = get_temp_dir() . 'lumen-onboarding-dashboard-' . strtolower( wp_generate_password( 6, false, false ) ) . '.png';
		imagepng( $image, $file );
		$id = (int) self::factory()->attachment->create_upload_object( $file );
		update_post_meta( $id, '_wp_attachment_image_alt', 'Lumen onboarding dashboard' );
		$this->made[] = $id;

		return $id;
	}

	/**
	 * A task with this featured image.
	 *
	 * @param int $image Attachment.
	 */
	private function task_with( int $image ): int {
		$task = $this->make_task( array( 'title' => 'How Lumen cut onboarding time by 40%' ) );
		$put  = $this->call(
			'PUT',
			'/tasks/' . $task . '/featured-image',
			array(
				'attachment_id' => $image,
				'alt'           => 'Lumen onboarding dashboard',
				'source'        => 'library',
			)
		);
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );

		return $task;
	}

	/**
	 * Previews list Social, Hero and Square with `CropBox` boxes; the usage count is there before
	 * saving; saving queues `eorb_img_regenerate` for crop sizes only; previews then follow it.
	 *
	 * @covers TC-WF-040c
	 */
	public function test_previews_follow_the_saved_focal_point(): void {
		$this->sign_in( 'editor' );
		$image = $this->png( 1600, 1000 );
		$task  = $this->task_with( $image );
		$usage = new UsageRepository();
		foreach ( array( self::factory()->post->create(), self::factory()->post->create(), self::factory()->post->create() ) as $post ) {
			$usage->replace_for_post( $post, array( $image => 'content' ) );
		}

		$before = $this->call( 'GET', '/tasks/' . $task . '/featured-image/previews' );
		$this->assertSame( 200, $before->get_status(), (string) wp_json_encode( $before->get_data() ) );
		$data = $before->get_data();
		$this->assertSame( $image, $data['attachment_id'] );
		$this->assertSame( 3, $data['usage_count'] );
		$this->assertSame(
			array( 'Social', 'Hero', 'Square' ),
			array_column( $data['sizes'], 'name' )
		);
		$this->assertSame( array( 'social' ), $data['sizes'][0]['use_for'] );
		$hero = $data['sizes'][1];
		$this->assertFalse( $hero['upscaled'], 'The original is smaller than 1920 × 800.' );
		$this->assertSame(
			array(
				'width'  => 1600,
				'height' => 800,
			),
			$hero['delivered']
		);

		$saved = $this->call(
			'PUT',
			'/images/' . $image . '/focal-point',
			array(
				'x' => 0.58,
				'y' => 0.42,
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$pending = Plugin::instance()->container()->get( JobScheduler::class )->pending( Regenerator::JOB, array( 'attachment_id' => $image ), 'images' );
		$this->assertNotEmpty( $pending );
		$sizes = (array) reset( $pending )['payload']['sizes'];
		$this->assertSame( array_keys( PresetRegistry::crop_sizes() ), $sizes, 'Crop sizes only.' );
		$this->assertNotContains( 'medium', $sizes );

		$after = $this->call( 'GET', '/tasks/' . $task . '/featured-image/previews' )->get_data();
		$this->assertEqualsWithDelta( 0.58, $after['focal_point']['x'], 0.0001 );
		foreach ( $after['sizes'] as $size ) {
			$this->assertSame(
				CropBox::compute(
					1600,
					1000,
					$size['width'],
					$size['height'],
					array(
						'x' => 0.58,
						'y' => 0.42,
					)
				)['box'],
				$size['box'],
				$size['name']
			);
		}
	}

	/**
	 * No featured image answers 409; a task the user can't see 404 (or 403 without the Plan).
	 *
	 * @covers TC-WF-040c
	 */
	public function test_refusals(): void {
		$this->sign_in( 'editor' );
		$task = $this->make_task();
		$none = $this->call( 'GET', '/tasks/' . $task . '/featured-image/previews' );
		$this->assertSame( 409, $none->get_status() );
		$this->assertSame( 'eorb_no_featured_image', $none->as_error()->get_error_code() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertContains( $this->call( 'GET', '/tasks/' . $task . '/featured-image/previews' )->get_status(), array( 403, 404 ) );
	}

	/**
	 * Edit with the Square size around the focal point: the box is `CropBox::compute`'s, the new
	 * version's focal point is the mapped one; a crop without it gives the centre.
	 *
	 * @covers TC-WF-046b
	 */
	public function test_the_focal_point_moves_into_the_new_version(): void {
		$this->sign_in( 'editor' );
		$image = $this->png( 2000, 1500 );
		FocalCrop::save( $image, 0.58, 0.42 );
		$box = CropBox::compute(
			2000,
			1500,
			1080,
			1080,
			array(
				'x' => 0.58,
				'y' => 0.42,
			)
		)['box'];
		$this->assertSame(
			array(
				'x' => 410,
				'y' => 0,
				'w' => 1500,
				'h' => 1500,
			),
			$box
		);

		$made = $this->call(
			'POST',
			'/images/' . $image . '/edit',
			array(
				'crop'   => $box,
				'preset' => 'eorb-square',
			)
		);
		$this->assertSame( 201, $made->get_status(), (string) wp_json_encode( $made->get_data() ) );
		$new          = (int) $made->get_data()['attachment_id'];
		$this->made[] = $new;
		$point        = FocalCrop::get( $new );
		$this->assertNotNull( $point );
		$this->assertEqualsWithDelta( 0.5, $point['x'], 0.001 );
		$this->assertEqualsWithDelta( 0.42, $point['y'], 0.001 );
		$this->assertNotEmpty( Plugin::instance()->container()->get( JobScheduler::class )->pending( Regenerator::JOB, array( 'attachment_id' => $new ), 'images' ), 'Its crop sizes are made again around it.' );

		$outside = $this->call(
			'POST',
			'/images/' . $image . '/edit',
			array(
				'crop' => array(
					'x' => 0,
					'y' => 0,
					'w' => 400,
					'h' => 300,
				),
			)
		);
		$this->assertSame( 201, $outside->get_status() );
		$this->made[] = (int) $outside->get_data()['attachment_id'];
		$this->assertSame(
			array(
				'x' => 0.5,
				'y' => 0.5,
			),
			FocalCrop::get( (int) $outside->get_data()['attachment_id'] )
		);
	}

	/**
	 * Turning and mirroring move the point the same way as the pixels.
	 *
	 * @covers TC-WF-046b
	 */
	public function test_the_map_follows_turns_and_mirrors(): void {
		$focal = array(
			'x' => 0.2,
			'y' => 0.1,
		);
		$whole = static fn( int $w, int $h ): array => array(
			'x' => 0,
			'y' => 0,
			'w' => $w,
			'h' => $h,
		);
		$this->assertEqualsWithDelta(
			array(
				'x' => 0.9,
				'y' => 0.2,
			),
			FocalCarry::map(
				$focal,
				400,
				200,
				array(
					'rotate' => 90,
					'crop'   => $whole( 200, 400 ),
				)
			),
			0.0001
		);
		$this->assertEqualsWithDelta(
			array(
				'x' => 0.8,
				'y' => 0.9,
			),
			FocalCarry::map(
				$focal,
				400,
				200,
				array(
					'rotate' => 180,
					'crop'   => $whole( 400, 200 ),
				)
			),
			0.0001
		);
		$this->assertEqualsWithDelta(
			array(
				'x' => 0.1,
				'y' => 0.8,
			),
			FocalCarry::map(
				$focal,
				400,
				200,
				array(
					'rotate' => 270,
					'crop'   => $whole( 200, 400 ),
				)
			),
			0.0001
		);
		$this->assertEqualsWithDelta(
			array(
				'x' => 0.8,
				'y' => 0.9,
			),
			FocalCarry::map(
				$focal,
				400,
				200,
				array(
					'flip' => array(
						'h' => true,
						'v' => true,
					),
					'crop' => $whole( 400, 200 ),
				)
			),
			0.0001
		);
	}
}
