<?php
/**
 * `GET /tasks/{id}/featured-image/previews`: the featured image's crop previews (EO-WF-040,
 * images.md §5.1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Images\Pipeline;
use EditorialOrbit\Modules\Images\Presets\CropBox;
use EditorialOrbit\Modules\Images\Presets\FocalCrop;
use EditorialOrbit\Modules\Images\Presets\PresetRegistry;
use EditorialOrbit\Modules\Images\Sites\SitePresetMapper;
use EditorialOrbit\Modules\Library\Usage\UsageRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\FeaturedImage\FeaturedImageService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Every enabled cropping image size (Social, Hero, Square, then custom ones) with its crop box
 * around the image's focal point (`CropBox::compute`, the same maths as `FocalCrop`), the sizes'
 * connected sites and how many posts use the image. Needs `eorb_view_plan` + `eorb_view_task`;
 * registered only while Image optimisation is on (no plan is read, ADR-024).
 */
final class FeaturedPreviewsController extends RestController {

	/**
	 * Build it.
	 *
	 * @param PresetRegistry   $presets Image sizes.
	 * @param SitePresetMapper $sites   Sizes used by connected sites.
	 * @param \Closure         $deps    `(): array{0: ?TaskRepository, 1: ?FeaturedImageService, 2: ?UsageRepository}`.
	 */
	public function __construct( private PresetRegistry $presets, private SitePresetMapper $sites, private \Closure $deps ) {
		parent::__construct();
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/featured-image/previews',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_item' ),
				'permission_callback' => array( $this, 'get_item_permissions_check' ),
				'args'                => array(
					'id'      => array(
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
					'site_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * `eorb_view_plan` + `eorb_view_task` (404 for a task the user can't see).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan', MetaCaps::VIEW_TASK, (int) $request['id'] );
	}

	/**
	 * The previews.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		list( $tasks, $featured, $usage ) = ( $this->deps )();
		$task                             = null === $tasks ? null : $tasks->get( (int) $request['id'] );
		if ( null === $task || null === $featured ) {
			return $this->not_found();
		}
		$image = $featured->current( $task );
		if ( null === $image ) {
			return $this->error( 'eorb_no_featured_image', __( 'This task has no featured image yet.', 'editorialorbit' ), 409 );
		}

		$id       = $image->attachment_id;
		$site_id  = isset( $request['site_id'] ) ? (int) $request['site_id'] : null;
		$metadata = wp_get_attachment_metadata( $id );
		$metadata = is_array( $metadata ) ? $metadata : array();

		return rest_ensure_response(
			self::shape(
				$id,
				$metadata,
				FocalCrop::get( $id ),
				$this->croppable_presets(),
				$this->sites->sites_by_size( $site_id ),
				null !== $site_id,
				null === $usage ? 0 : count( array_unique( array_column( $usage->posts_using( $id ), 'post_id' ) ) )
			)
		);
	}

	/**
	 * Enabled cropping sizes that WordPress has registered, built-ins first.
	 *
	 * @return list<array{slug: string, name: string, width: int, height: int, use_for: list<string>}>
	 */
	private function croppable_presets(): array {
		$registered = PresetRegistry::crop_sizes();
		$out        = array();
		foreach ( $this->presets->all() as $preset ) {
			if ( $preset['enabled'] && $preset['crop'] && isset( $registered[ PresetRegistry::PREFIX . $preset['slug'] ] ) ) {
				$out[] = array(
					'slug'    => $preset['slug'],
					'name'    => $preset['name'],
					'width'   => $preset['width'],
					'height'  => $preset['height'],
					'use_for' => $preset['use_for'],
				);
			}
		}

		return $out;
	}

	/**
	 * The response body.
	 *
	 * @param int                                                                                     $id        Attachment.
	 * @param array<string, mixed>                                                                    $metadata  Its metadata.
	 * @param array{x: float, y: float}|null                                                          $focal     Saved focal point.
	 * @param list<array{slug: string, name: string, width: int, height: int, use_for: list<string>}> $presets   Sizes.
	 * @param array<string, list<array{id: int, name: string, icon_url: string|null}>>                $sites     Sites by size slug.
	 * @param bool                                                                                    $one_site  Only the sizes of the asked site.
	 * @param int                                                                                     $usage     Posts using the image.
	 * @return array<string, mixed>
	 */
	public static function shape( int $id, array $metadata, ?array $focal, array $presets, array $sites, bool $one_site, int $usage ): array {
		$width  = (int) ( $metadata['width'] ?? 0 );
		$height = (int) ( $metadata['height'] ?? 0 );
		$large  = wp_get_attachment_image_src( $id, 'large' );

		$sizes = array();
		if ( in_array( get_post_mime_type( $id ), Pipeline::RASTER, true ) ) {
			foreach ( $presets as $preset ) {
				$used = $sites[ $preset['slug'] ] ?? array();
				if ( $one_site && array() === $used ) {
					continue;
				}
				$result = CropBox::compute( $width, $height, $preset['width'], $preset['height'], $focal );
				if ( null === $result ) {
					continue;
				}
				$sizes[] = array(
					'slug'      => $preset['slug'],
					'size'      => PresetRegistry::PREFIX . $preset['slug'],
					'name'      => $preset['name'],
					'width'     => $preset['width'],
					'height'    => $preset['height'],
					'crop'      => true,
					'use_for'   => $preset['use_for'],
					'sites'     => $used,
					'box'       => $result['box'],
					'upscaled'  => $result['upscaled'],
					'delivered' => array(
						'width'  => $result['delivered']['w'],
						'height' => $result['delivered']['h'],
					),
				);
			}
		}

		return array(
			'attachment_id' => $id,
			'original'      => array(
				'width'  => $width,
				'height' => $height,
				'url'    => is_array( $large ) ? (string) $large[0] : (string) wp_get_attachment_url( $id ),
			),
			'focal_point'   => $focal ?? array(
				'x' => 0.5,
				'y' => 0.5,
			),
			'focal_saved'   => null !== $focal,
			'can_edit'      => current_user_can( 'edit_post', $id ),
			'usage_count'   => $usage,
			'sizes'         => $sizes,
		);
	}
}
