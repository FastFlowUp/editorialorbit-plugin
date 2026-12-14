<?php
/**
 * `/images/*`: server tools, image sizes, Optimise existing images and one image's panel
 * (rest-api.md §13d).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Images\Bulk\BulkOptimiser;
use EditorialOrbit\Modules\Images\Capabilities;
use EditorialOrbit\Modules\Images\ConflictDetector;
use EditorialOrbit\Modules\Images\ImageRepository;
use EditorialOrbit\Modules\Images\ImagesTab;
use EditorialOrbit\Modules\Images\ImageState;
use EditorialOrbit\Modules\Images\Optimiser;
use EditorialOrbit\Modules\Images\Pipeline;
use EditorialOrbit\Modules\Images\Presets\CropBox;
use EditorialOrbit\Modules\Images\Presets\FocalCrop;
use EditorialOrbit\Modules\Images\Presets\PresetRegistry;
use EditorialOrbit\Modules\Images\Presets\Regenerator;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Settings routes need `eorb_manage_settings`; an image's own routes need `edit_post` on it
 * (business rule 9). Everything runs on this server; nothing calls out.
 */
final class ImagesController extends RestController {

	/**
	 * Capability check.
	 *
	 * @var Capabilities
	 */
	private Capabilities $capabilities;

	/**
	 * Image sizes.
	 *
	 * @var PresetRegistry
	 */
	private PresetRegistry $presets;

	/**
	 * Size regeneration.
	 *
	 * @var Regenerator
	 */
	private Regenerator $regenerator;

	/**
	 * Optimise existing images.
	 *
	 * @var BulkOptimiser
	 */
	private BulkOptimiser $bulk;

	/**
	 * One image.
	 *
	 * @var Optimiser
	 */
	private Optimiser $optimiser;

	/**
	 * Image attachments.
	 *
	 * @var ImageRepository
	 */
	private ImageRepository $images;

	/**
	 * Build the controller.
	 *
	 * @param Capabilities    $capabilities Capability check.
	 * @param PresetRegistry  $presets      Image sizes.
	 * @param Regenerator     $regenerator  Size regeneration.
	 * @param BulkOptimiser   $bulk         Optimise existing images.
	 * @param Optimiser       $optimiser    One image.
	 * @param ImageRepository $images       Image attachments.
	 */
	public function __construct( Capabilities $capabilities, PresetRegistry $presets, Regenerator $regenerator, BulkOptimiser $bulk, Optimiser $optimiser, ImageRepository $images ) {
		parent::__construct();
		$this->capabilities = $capabilities;
		$this->presets      = $presets;
		$this->regenerator  = $regenerator;
		$this->bulk         = $bulk;
		$this->optimiser    = $optimiser;
		$this->images       = $images;
		$this->rest_base    = 'images';
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$settings = array( $this, 'can_manage' );
		$slug     = '(?P<slug>[a-z0-9-]{2,40})';
		$id       = '(?P<id>\d+)';

		$this->route( '/capabilities', WP_REST_Server::READABLE, 'get_capabilities', $settings );
		$this->route( '/capabilities/refresh', WP_REST_Server::CREATABLE, 'refresh_capabilities', $settings );

		register_rest_route(
			self::NAMESPACE,
			'/images/presets',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_presets' ),
					'permission_callback' => array( $this, 'can_upload' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_preset' ),
					'permission_callback' => $settings,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/images/presets/' . $slug,
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_preset' ),
					'permission_callback' => $settings,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_preset' ),
					'permission_callback' => $settings,
				),
			)
		);
		$this->route( '/presets/' . $slug . '/generate', WP_REST_Server::CREATABLE, 'generate_preset', $settings );

		register_rest_route(
			self::NAMESPACE,
			'/images/bulk',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_bulk' ),
					'permission_callback' => $settings,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'post_bulk' ),
					'permission_callback' => $settings,
					'args'                => array(
						'action' => array(
							'type'     => 'string',
							'enum'     => array( 'start', 'pause', 'resume', 'cancel' ),
							'required' => true,
						),
						'again'  => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
		$this->route( '/bulk/failures', WP_REST_Server::READABLE, 'get_failures', $settings );

		$this->route( '/' . $id, WP_REST_Server::READABLE, 'get_image', array( $this, 'can_read_image' ) );
		$this->route( '/' . $id . '/focal-point', 'PUT', 'put_focal_point', array( $this, 'can_edit_image' ) );
		$this->route( '/' . $id . '/restore', WP_REST_Server::CREATABLE, 'restore', array( $this, 'can_edit_image' ) );
		$this->route( '/' . $id . '/optimise', WP_REST_Server::CREATABLE, 'optimise', array( $this, 'can_edit_image' ) );
	}

	/**
	 * Register one route under /images.
	 *
	 * @param string   $path       Path after /images.
	 * @param string   $methods    Methods.
	 * @param string   $callback   Method name.
	 * @param callable $permission Permission callback.
	 */
	private function route( string $path, string $methods, string $callback, $permission ): void {
		register_rest_route(
			self::NAMESPACE,
			'/images' . $path,
			array(
				'methods'             => $methods,
				'callback'            => array( $this, $callback ),
				'permission_callback' => $permission,
			)
		);
	}

	/**
	 * `eorb_manage_settings`.
	 *
	 * @return true|WP_Error
	 */
	public function can_manage() {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * `upload_files`.
	 *
	 * @return true|WP_Error
	 */
	public function can_upload() {
		return $this->authorize( 'upload_files' );
	}

	/**
	 * `read_post` on the image (the size line); 404 when it isn't an image.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_read_image( $request ) {
		$id = (int) $request['id'];
		if ( ! wp_attachment_is_image( $id ) && 'image/svg+xml' !== get_post_mime_type( $id ) ) {
			return is_user_logged_in() ? $this->not_found() : $this->forbidden();
		}

		return $this->authorize( 'upload_files', 'read_post', $id );
	}

	/**
	 * `upload_files` and `edit_post` on the image: 403 when the user can see it but not edit it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_edit_image( $request ) {
		$read = $this->can_read_image( $request );
		if ( true !== $read ) {
			return $read;
		}

		return current_user_can( 'edit_post', (int) $request['id'] ) ? true : $this->forbidden();
	}

	/**
	 * `GET /images/capabilities`.
	 *
	 * @return WP_REST_Response
	 */
	public function get_capabilities(): WP_REST_Response {
		return rest_ensure_response( $this->capabilities_payload( $this->capabilities->cached_or_safe() ) );
	}

	/**
	 * `POST /images/capabilities/refresh`.
	 *
	 * @return WP_REST_Response
	 */
	public function refresh_capabilities(): WP_REST_Response {
		return rest_ensure_response( $this->capabilities_payload( $this->capabilities->refresh() ) );
	}

	/**
	 * The capability result plus what the screen needs around it.
	 *
	 * @param array<string, mixed> $caps Result.
	 * @return array<string, mixed>
	 */
	private function capabilities_payload( array $caps ): array {
		$caps['server_upload_mb'] = ImagesTab::server_limit_mb();
		$caps['conflict']         = ConflictDetector::active();

		return $caps;
	}

	/**
	 * `GET /images/presets`.
	 *
	 * @return WP_REST_Response
	 */
	public function get_presets(): WP_REST_Response {
		return rest_ensure_response( array_map( array( $this, 'preset_out' ), $this->presets->all() ) );
	}

	/**
	 * `POST /images/presets`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_preset( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$preset = $this->presets->validate( (array) $request->get_json_params() + $request->get_params(), null );
				$this->presets->put( $preset );

				$response = rest_ensure_response( $this->preset_out( $preset ) );
				$response->set_status( 201 );
				return $response;
			}
		);
	}

	/**
	 * `PUT /images/presets/{slug}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_preset( $request ) {
		$current = $this->presets->find( (string) $request['slug'] );
		if ( null === $current ) {
			return $this->not_found();
		}

		return $this->respond(
			function () use ( $request, $current ): array {
				$preset = $this->presets->validate( $request->get_params(), $current );
				$this->presets->put( $preset );

				return $this->preset_out( $preset );
			}
		);
	}

	/**
	 * `DELETE /images/presets/{slug}`: built-ins can't be deleted; sizes a site uses can't either.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_preset( $request ) {
		$preset = $this->presets->find( (string) $request['slug'] );
		if ( null === $preset ) {
			return $this->not_found();
		}
		if ( $preset['builtin'] ) {
			return $this->error( 'eorb_image_size_builtin', __( 'This is a built-in size. You can change it or turn it off, but not delete it.', 'editorialorbit' ), 400 );
		}
		$sites = PresetRegistry::sites_using( $preset['slug'] );
		if ( array() !== $sites ) {
			return $this->error(
				'eorb_image_size_in_use',
				/* translators: %s: site name, e.g. "emea.lumen.com". */
				sprintf( __( '%s uses this size. Choose another size for it first.', 'editorialorbit' ), $sites[0] ),
				409,
				array( 'sites' => $sites )
			);
		}

		$this->presets->remove( $preset['slug'] );
		$this->regenerator->queue_size( PresetRegistry::PREFIX . $preset['slug'], true );

		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * `POST /images/presets/{slug}/generate`: Make this size for existing images.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function generate_preset( $request ) {
		$preset = $this->presets->find( (string) $request['slug'] );
		if ( null === $preset ) {
			return $this->not_found();
		}
		if ( ! $preset['enabled'] ) {
			return $this->error( 'eorb_image_size_off', __( 'Turn this size on first.', 'editorialorbit' ), 409 );
		}
		$this->presets->add_sizes();
		$this->regenerator->queue_size( PresetRegistry::PREFIX . $preset['slug'] );

		return rest_ensure_response( array( 'queued' => true ) );
	}

	/**
	 * A preset as the API returns it.
	 *
	 * @param array<string, mixed> $preset Preset.
	 * @return array<string, mixed>
	 */
	public function preset_out( array $preset ): array {
		$preset['size']  = PresetRegistry::PREFIX . $preset['slug'];
		$preset['sites'] = PresetRegistry::sites_using( (string) $preset['slug'] );

		return $preset;
	}

	/**
	 * `GET /images/bulk`.
	 *
	 * @return WP_REST_Response
	 */
	public function get_bulk(): WP_REST_Response {
		return rest_ensure_response( $this->bulk_out() );
	}

	/**
	 * `POST /images/bulk {action, again}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function post_bulk( $request ) {
		$action = (string) $request['action'];
		if ( in_array( $action, array( 'start', 'resume' ), true ) ) {
			$plugin = ConflictDetector::active();
			if ( null !== $plugin ) {
				return $this->error(
					'eorb_module_conflict',
					/* translators: %s: plugin name. */
					sprintf( __( 'Image optimisation stays off while %s is active. Two optimisers would compress your images twice.', 'editorialorbit' ), $plugin ),
					409,
					array( 'plugin' => $plugin )
				);
			}
		}
		$this->bulk->act( $action, (bool) $request['again'] );

		return rest_ensure_response( array( 'bulk' => $this->bulk_out() ) );
	}

	/**
	 * Progress and counts for SCR-IMG-04.
	 *
	 * @return array<string, mixed>
	 */
	private function bulk_out(): array {
		$state  = BulkOptimiser::state();
		$counts = $this->bulk->counts();

		$running = in_array( $state['state'], array( 'running', 'paused' ), true );

		return array(
			'state'         => $state['state'],
			'done'          => $state['done'],
			'remaining'     => $running ? max( 0, $state['total'] - $state['done'] - $state['failed'] ) : $counts['never'] + $counts['failed'],
			'skipped'       => $state['skipped'],
			'failed'        => $running ? $state['failed'] : $counts['failed'],
			'total'         => $state['total'],
			'saved_bytes'   => $state['saved_bytes'],
			'before_bytes'  => $state['before_bytes'],
			'eta_seconds'   => $state['eta'],
			'latest'        => $state['latest'],
			'stale_count'   => $counts['stale'],
			'not_optimised' => $counts['never'],
			'images'        => $counts['total'],
			'again'         => $state['again'],
			'error'         => $state['error'],
			'storage'       => self::storage_name(),
		);
	}

	/**
	 * The storage provider's name while Storage & CDN is on (for "New versions are moved to …").
	 */
	private static function storage_name(): ?string {
		/**
		 * Filters the name of the storage images are moved to, or null when Storage & CDN is off.
		 *
		 * @param string|null $name Provider name, e.g. "Cloudflare R2".
		 */
		$name = apply_filters( 'eorb_img_storage_name', null );

		return is_string( $name ) && '' !== $name ? $name : null;
	}

	/**
	 * `GET /images/bulk/failures`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_failures( $request ): WP_REST_Response {
		$page   = max( 1, (int) ( $request['page'] ?? 1 ) );
		$failed = $this->images->failed( $page, 20 );
		$items  = array();
		foreach ( $failed['ids'] as $id ) {
			$state   = ImageState::get( $id );
			$error   = null !== $state && array() !== $state['errors'] ? $state['errors'][0] : null;
			$items[] = array(
				'attachment_id' => $id,
				'title'         => (string) get_the_title( $id ),
				'code'          => null !== $error ? $error['code'] : '',
				'message'       => null !== $error ? $error['message'] : '',
				'at'            => null !== $state ? $state['optimised_at'] : '',
			);
		}

		return $this->with_pagination( rest_ensure_response( $items ), $failed['total'], 20 );
	}

	/**
	 * `GET /images/{id}`: the image's state for File details (SCR-IMG-03, SCR-IMG-05, SCR-LIB-03).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_image( $request ): WP_REST_Response {
		$id       = (int) $request['id'];
		$state    = ImageState::get( $id );
		$metadata = wp_get_attachment_metadata( $id );
		$metadata = is_array( $metadata ) ? $metadata : array();
		$mime     = (string) get_post_mime_type( $id );
		$can_edit = current_user_can( 'edit_post', $id );

		$original = null;
		if ( Optimiser::has_original( $id ) ) {
			$path     = wp_get_original_image_path( $id );
			$size     = is_string( $path ) ? wp_getimagesize( $path ) : false;
			$original = array(
				'url'    => (string) wp_get_original_image_url( $id ),
				'bytes'  => is_string( $path ) && is_file( $path ) ? (int) filesize( $path ) : 0,
				'width'  => is_array( $size ) ? (int) $size[0] : 0,
				'height' => is_array( $size ) ? (int) $size[1] : 0,
				'mime'   => is_string( $path ) ? (string) wp_check_filetype( $path )['type'] : '',
			);
		}

		$main = get_attached_file( $id );
		$out  = array(
			'id'            => $id,
			'state'         => null !== $state ? $state['state'] : null,
			'preset'        => null !== $state ? $state['preset'] : null,
			'before_bytes'  => null !== $state ? $state['before_bytes'] : null,
			'after_bytes'   => null !== $state ? $state['after_bytes'] : null,
			'saved_bytes'   => null !== $state ? $state['saved_bytes'] : null,
			'formats'       => null !== $state ? $state['formats'] : array(),
			'errors'        => null !== $state ? $state['errors'] : array(),
			'original'      => $original,
			'optimised'     => array(
				'url'    => (string) wp_get_attachment_url( $id ),
				'bytes'  => is_string( $main ) && is_file( $main ) ? (int) filesize( $main ) : 0,
				'width'  => (int) ( $metadata['width'] ?? 0 ),
				'height' => (int) ( $metadata['height'] ?? 0 ),
				'mime'   => $mime,
			),
			'focal_point'   => FocalCrop::get( $id ),
			'croppable'     => in_array( $mime, Pipeline::RASTER, true ),
			'can_edit'      => $can_edit,
			'previews_from' => self::preview_image( $id ),
			'crop_sizes'    => $this->crop_sizes_for( $id, $metadata ),
		);

		return rest_ensure_response( $out );
	}

	/**
	 * The image the focal-point previews are cut from (`large`, else the full image).
	 *
	 * @param int $id Attachment ID.
	 * @return array{url: string, width: int, height: int}|null
	 */
	private static function preview_image( int $id ): ?array {
		$src = wp_get_attachment_image_src( $id, 'large' );
		if ( ! is_array( $src ) ) {
			$src = wp_get_attachment_image_src( $id, 'full' );
		}

		return is_array( $src ) ? array(
			'url'    => (string) $src[0],
			'width'  => (int) $src[1],
			'height' => (int) $src[2],
		) : null;
	}

	/**
	 * Crop sizes with the original's dimensions, for the live previews.
	 *
	 * @param int                  $id       Attachment ID.
	 * @param array<string, mixed> $metadata Metadata.
	 * @return list<array{size: string, name: string, width: int, height: int}>
	 */
	private function crop_sizes_for( int $id, array $metadata ): array {
		$names = array();
		foreach ( $this->presets->all() as $preset ) {
			$names[ PresetRegistry::PREFIX . $preset['slug'] ] = $preset['name'];
		}
		$out = array();
		foreach ( PresetRegistry::crop_sizes() as $size => $dims ) {
			$out[] = array(
				'size'   => $size,
				'name'   => $names[ $size ] ?? ucwords( str_replace( array( '-', '_' ), ' ', $size ) ),
				'width'  => $dims[0],
				'height' => $dims[1],
			);
		}
		unset( $id, $metadata );

		return $out;
	}

	/**
	 * `PUT /images/{id}/focal-point {x, y}`: save and make the crop sizes again.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function put_focal_point( $request ) {
		$id = (int) $request['id'];
		if ( ! in_array( get_post_mime_type( $id ), Pipeline::RASTER, true ) ) {
			return $this->error( 'eorb_image_not_croppable', __( 'This image can\'t have a focal point.', 'editorialorbit' ), 400 );
		}

		$x      = $request['x'];
		$y      = $request['y'];
		$errors = array();
		foreach ( array(
			'x' => $x,
			'y' => $y,
		) as $key => $value ) {
			if ( ! is_numeric( $value ) || (float) $value < 0 || (float) $value > 1 ) {
				$errors[ $key ] = __( 'Use a number from 0 to 1.', 'editorialorbit' );
			}
		}
		if ( array() !== $errors ) {
			return $this->invalid_params( $errors );
		}

		$point = FocalCrop::save( $id, (float) $x, (float) $y );
		$sizes = array_keys( PresetRegistry::crop_sizes() );
		$this->regenerator->queue_image( $id, $sizes );

		return rest_ensure_response(
			array(
				'focal_point'  => $point,
				'regenerating' => true,
				'sizes'        => $sizes,
			)
		);
	}

	/**
	 * `POST /images/{id}/restore`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore( $request ) {
		$id = (int) $request['id'];

		return $this->respond(
			function () use ( $id ): array {
				$this->optimiser->restore( $id, get_current_user_id() );
				return array( 'state' => ImageState::RESTORED );
			}
		);
	}

	/**
	 * `POST /images/{id}/optimise`: Optimise now, Optimise again, Try again.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function optimise( $request ) {
		$id     = (int) $request['id'];
		$result = $this->optimiser->optimise( $id, 'upload' );
		if ( ! $result['ok'] ) {
			return $this->error( 'eorb_optimise_failed', $result['message'], 422, array( 'reason' => $result['code'] ) );
		}
		$state = ImageState::get( $id );

		return rest_ensure_response( array( 'state' => null !== $state ? $state['state'] : ImageState::OPTIMISED ) );
	}

	/**
	 * Crop boxes of every crop size for a focal point (used by tests and the featured image previews).
	 *
	 * @param int                            $orig_w Original width.
	 * @param int                            $orig_h Original height.
	 * @param array{x: float, y: float}|null $focal  Focal point.
	 * @return array<string, mixed>
	 */
	public static function boxes( int $orig_w, int $orig_h, ?array $focal ): array {
		$out = array();
		foreach ( PresetRegistry::crop_sizes() as $size => $dims ) {
			$out[ $size ] = CropBox::compute( $orig_w, $orig_h, $dims[0], $dims[1], $focal );
		}

		return $out;
	}
}
