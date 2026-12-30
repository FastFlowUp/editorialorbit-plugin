<?php
/**
 * Edit image: crop, resize, rotate and flip saved as a new version (R66, EO-WF-045, images.md §5.2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Media;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use WP_Error;
use WP_Image_Editor;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Loads the **original** file (`wp_get_original_image_path()`, so an image scaled on upload is
 * edited from its source; EXIF orientation applied) with `wp_get_image_editor()` and applies, in
 * order: rotate, flip, crop (coordinates in the rotated, flipped original), resize (never
 * larger than the crop). The result is a **new** attachment `{name}-edited-{n}.{ext}` in the
 * current uploads folder, made like any upload (`wp_generate_attachment_metadata`), titled
 * "{title} (edited)", with the alt text and caption copied and `_eorb_edited_from`. The original
 * attachment, its files and its metadata are never written.
 */
final class ImageVersionService {

	/**
	 * Activity action.
	 */
	public const ACTIVITY = 'image.version_created';

	/**
	 * Attachment meta linking a version to the image it was made from.
	 */
	public const EDITED_FROM_META = '_eorb_edited_from';

	/**
	 * Editor methods an edit needs.
	 *
	 * @var list<string>
	 */
	public const METHODS = array( 'rotate', 'flip', 'crop', 'resize', 'save' );

	/**
	 * Smallest and largest result side, in pixels.
	 */
	public const MIN_SIDE = 16;
	public const MAX_SIDE = 6000;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Build the service.
	 *
	 * @param ActivityLogger $activity Activity log.
	 */
	public function __construct( ActivityLogger $activity ) {
		$this->activity = $activity;
	}

	/**
	 * Whether this server can edit an image, why not, and the size of the original the crop is
	 * measured in (for the dialog: **Edit image** is disabled with the reason).
	 *
	 * @param int $attachment_id Attachment.
	 * @return array{editable: bool, reason: string|null, width: int, height: int}
	 */
	public static function support( int $attachment_id ): array {
		$none = array(
			'editable' => false,
			'reason'   => null,
			'width'    => 0,
			'height'   => 0,
		);

		$mime = (string) get_post_mime_type( $attachment_id );
		if ( ! str_starts_with( $mime, 'image/' ) ) {
			return array( 'reason' => __( 'Only images can be edited.', 'editorialorbit' ) ) + $none;
		}
		if ( 'image/svg+xml' === $mime ) {
			return array( 'reason' => __( 'SVG images can\'t be edited here.', 'editorialorbit' ) ) + $none;
		}

		$file = self::source_file( $attachment_id );
		if ( '' === $file ) {
			return array( 'reason' => __( 'The image file is missing.', 'editorialorbit' ) ) + $none;
		}
		if ( 'image/gif' === $mime && self::is_animated_gif( $file ) ) {
			return array( 'reason' => __( 'Animated GIFs can\'t be edited here.', 'editorialorbit' ) ) + $none;
		}
		if ( ! wp_image_editor_supports(
			array(
				'mime_type' => $mime,
				'methods'   => self::METHODS,
			)
		) ) {
			$type = strtoupper( (string) wp_get_default_extension_for_mime_type( $mime ) );
			/* translators: %s: image type such as AVIF. */
			return array( 'reason' => sprintf( __( 'This server can\'t edit %s images.', 'editorialorbit' ), '' === $type ? $mime : $type ) ) + $none;
		}

		$size = self::source_size( $attachment_id, $file );

		return array(
			'editable' => true,
			'reason'   => null,
			'width'    => $size[0],
			'height'   => $size[1],
		);
	}

	/**
	 * Make a new version (`POST /images/{id}/edit`).
	 *
	 * @param int                  $attachment_id Original attachment (already checked: `read_post`).
	 * @param array<string, mixed> $input         `crop {x, y, w, h}`, `rotate?`, `flip? {h, v}`, `resize? {width, height}`, `preset?`.
	 * @param array<string, mixed> $context       Extra activity meta (`task_id`).
	 * @return array{attachment_id: int, edited_from: int, url: string, width: int, height: int, mime: string, file: string}
	 * @throws RestError `404 eorb_attachment_not_found`, `415 eorb_image_not_editable`, `400 rest_invalid_param`,
	 *                   `400 eorb_crop_out_of_bounds`, `400 eorb_resize_too_large`, `500 eorb_image_edit_failed`.
	 */
	public function create( int $attachment_id, array $input, array $context = array() ): array {
		$original = get_post( $attachment_id );
		if ( ! $original instanceof WP_Post || 'attachment' !== $original->post_type || 'trash' === $original->post_status ) {
			throw new RestError( 'eorb_attachment_not_found', __( 'We couldn\'t find that image in the Library.', 'editorialorbit' ), 404 );
		}

		$support = self::support( $attachment_id );
		if ( ! $support['editable'] ) {
			throw new RestError( 'eorb_image_not_editable', (string) $support['reason'], 415 );
		}

		$ops  = self::valid_ops( $input );
		$mime = (string) $original->post_mime_type;
		$file = self::source_file( $attachment_id );

		$editor = wp_get_image_editor( $file, array( 'mime_type' => $mime ) );
		if ( $editor instanceof WP_Error ) {
			self::fail_edit();
		}
		$editor->maybe_exif_rotate();

		if ( 0 !== $ops['rotate'] ) {
			self::ok( $editor->rotate( -$ops['rotate'] ) );
		}
		if ( $ops['flip']['h'] || $ops['flip']['v'] ) {
			// WP_Image_Editor::flip( $horz, $vert ) flips along the horizontal axis first (upside down).
			self::ok( $editor->flip( $ops['flip']['v'], $ops['flip']['h'] ) );
		}

		$size = $editor->get_size();
		$crop = $ops['crop'];
		if ( $crop['x'] + $crop['w'] > (int) $size['width'] || $crop['y'] + $crop['h'] > (int) $size['height'] ) {
			/* translators: 1: width, 2: height in pixels. */
			throw new RestError( 'eorb_crop_out_of_bounds', sprintf( __( 'The crop goes outside the image (%1$d × %2$d).', 'editorialorbit' ), (int) $size['width'], (int) $size['height'] ), 400 );
		}

		if ( null !== $ops['resize'] && ( $ops['resize']['width'] > $crop['w'] || $ops['resize']['height'] > $crop['h'] ) ) {
			/* translators: 1: width, 2: height in pixels. */
			throw new RestError( 'eorb_resize_too_large', sprintf( __( 'Can\'t be larger than the crop (%1$d × %2$d).', 'editorialorbit' ), $crop['w'], $crop['h'] ), 400 );
		}

		$whole = 0 === $crop['x'] && 0 === $crop['y'] && $crop['w'] === (int) $size['width'] && $crop['h'] === (int) $size['height'];
		if ( ! $whole ) {
			self::ok( $editor->crop( $crop['x'], $crop['y'], $crop['w'], $crop['h'] ) );
		}
		if ( null !== $ops['resize'] && ( $ops['resize']['width'] < $crop['w'] || $ops['resize']['height'] < $crop['h'] ) ) {
			self::ok( $editor->resize( $ops['resize']['width'], $ops['resize']['height'], false ) );
		}

		$target = self::target_path( $attachment_id, $mime );
		$saved  = $editor->save( $target, $mime );
		if ( $saved instanceof WP_Error || ! is_file( (string) $saved['path'] ) ) {
			self::fail_edit();
		}

		$new_id = $this->insert( $original, (string) $saved['path'], (string) $saved['mime-type'] );

		/**
		 * Fires after an image was edited into a new version (EO-WF-045).
		 *
		 * @param int                  $new_attachment_id The new version.
		 * @param int                  $original_id       The image it was made from (never changed).
		 * @param array<string, mixed> $ops               `crop`, `rotate`, `flip`, `resize`, `preset`.
		 */
		do_action( 'eorb_image_version_created', $new_id, $attachment_id, $ops );

		$args = array(
			'meta' => array(
				'original_id' => $attachment_id,
				'ops'         => $ops,
			),
		);
		if ( isset( $context['task_id'] ) && (int) $context['task_id'] > 0 ) {
			$args['task_id'] = (int) $context['task_id'];
		}
		$this->activity->log( self::ACTIVITY, 'attachment', $new_id, $args );

		$meta = wp_get_attachment_metadata( $new_id );

		return array(
			'attachment_id' => $new_id,
			'edited_from'   => $attachment_id,
			'url'           => (string) wp_get_attachment_url( $new_id ),
			'width'         => is_array( $meta ) ? (int) $meta['width'] : (int) $saved['width'],
			'height'        => is_array( $meta ) ? (int) $meta['height'] : (int) $saved['height'],
			'mime'          => (string) $saved['mime-type'],
			'file'          => wp_basename( (string) $saved['path'] ),
		);
	}

	/**
	 * Validate the edit body.
	 *
	 * @param array<string, mixed> $input Body.
	 * @return array{crop: array{x: int, y: int, w: int, h: int}, rotate: int, flip: array{h: bool, v: bool}, resize: array{width: int, height: int}|null, preset: string|null}
	 * @throws RestError `400 rest_invalid_param`.
	 */
	public static function valid_ops( array $input ): array {
		$crop = $input['crop'] ?? null;
		if ( ! is_array( $crop ) ) {
			self::fail_invalid( 'crop', __( 'Choose the part of the image to keep.', 'editorialorbit' ) );
		}
		$box = array();
		foreach ( array( 'x', 'y', 'w', 'h' ) as $key ) {
			$value = $crop[ $key ] ?? null;
			if ( ! self::is_whole( $value ) ) {
				self::fail_invalid( 'crop', __( 'Choose the part of the image to keep.', 'editorialorbit' ) );
			}
			$box[ $key ] = (int) $value;
		}
		if ( $box['x'] < 0 || $box['y'] < 0 ) {
			throw new RestError( 'eorb_crop_out_of_bounds', __( 'The crop goes outside the image.', 'editorialorbit' ), 400 );
		}
		if ( $box['w'] < 1 || $box['h'] < 1 ) {
			self::fail_invalid( 'crop', __( 'The crop needs a width and a height.', 'editorialorbit' ) );
		}

		$rotate = $input['rotate'] ?? 0;
		if ( ! self::is_whole( $rotate ) || ! in_array( (int) $rotate, array( 0, 90, 180, 270 ), true ) ) {
			self::fail_invalid( 'rotate', __( 'Turn the image by 0, 90, 180 or 270 degrees.', 'editorialorbit' ) );
		}

		$flip = $input['flip'] ?? array();
		if ( ! is_array( $flip ) ) {
			self::fail_invalid( 'flip', __( 'Say which way to flip the image.', 'editorialorbit' ) );
		}

		$resize = $input['resize'] ?? null;
		$size   = null;
		if ( null !== $resize ) {
			if ( ! is_array( $resize ) || ! self::is_whole( $resize['width'] ?? null ) || ! self::is_whole( $resize['height'] ?? null ) ) {
				self::fail_invalid( 'resize', __( 'Give a width and a height in pixels.', 'editorialorbit' ) );
			}
			$size = array(
				'width'  => (int) $resize['width'],
				'height' => (int) $resize['height'],
			);
			foreach ( $size as $side ) {
				if ( $side < self::MIN_SIDE || $side > self::MAX_SIDE ) {
					/* translators: 1: smallest, 2: largest size in pixels. */
					self::fail_invalid( 'resize', sprintf( __( 'Use sizes from %1$d to %2$d pixels.', 'editorialorbit' ), self::MIN_SIDE, self::MAX_SIDE ) );
				}
			}
		}

		$preset = $input['preset'] ?? null;

		return array(
			'crop'   => $box,
			'rotate' => (int) $rotate,
			'flip'   => array(
				'h' => self::truthy( $flip['h'] ?? false ),
				'v' => self::truthy( $flip['v'] ?? false ),
			),
			'resize' => $size,
			'preset' => is_string( $preset ) && 1 === preg_match( '/^eorb-[a-z0-9-]{1,40}$/', $preset ) ? $preset : null,
		);
	}

	/**
	 * Insert the new file as an attachment with the original's alt text and caption.
	 *
	 * @param WP_Post $original Original attachment.
	 * @param string  $path     New file.
	 * @param string  $mime     Its type.
	 * @throws RestError `500 eorb_image_edit_failed`.
	 */
	private function insert( WP_Post $original, string $path, string $mime ): int {
		$uploads = wp_upload_dir( null, false );
		$url     = str_replace( (string) $uploads['basedir'], (string) $uploads['baseurl'], $path );
		$title   = '' !== trim( $original->post_title ) ? $original->post_title : pathinfo( wp_basename( $path ), PATHINFO_FILENAME );

		$new_id = wp_insert_attachment(
			array(
				/* translators: %s: title of the original image. */
				'post_title'     => sprintf( __( '%s (edited)', 'editorialorbit' ), $title ),
				'post_excerpt'   => $original->post_excerpt,
				'post_mime_type' => $mime,
				'post_status'    => 'inherit',
				'guid'           => $url,
			),
			$path,
			0,
			true
		);
		if ( $new_id instanceof WP_Error ) {
			wp_delete_file( $path );
			self::fail_edit();
		}
		$new_id = (int) $new_id;

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		wp_update_attachment_metadata( $new_id, wp_generate_attachment_metadata( $new_id, $path ) );

		$alt = (string) get_post_meta( $original->ID, '_wp_attachment_image_alt', true );
		if ( '' !== $alt ) {
			update_post_meta( $new_id, '_wp_attachment_image_alt', $alt );
		}
		update_post_meta( $new_id, self::EDITED_FROM_META, $original->ID );

		return $new_id;
	}

	/**
	 * The original file: the source of an image scaled or rotated on upload.
	 *
	 * @param int $attachment_id Attachment.
	 * @return string Absolute path, or '' when missing.
	 */
	public static function source_file( int $attachment_id ): string {
		$file = wp_get_original_image_path( $attachment_id );
		if ( ! is_string( $file ) || ! is_file( $file ) ) {
			$file = get_attached_file( $attachment_id );
		}

		return is_string( $file ) && is_file( $file ) ? $file : '';
	}

	/**
	 * The original's size the way the editor sees it (EXIF orientation applied).
	 *
	 * @param int    $attachment_id Attachment.
	 * @param string $file          Original file.
	 * @return array{0: int, 1: int}
	 */
	public static function source_size( int $attachment_id, string $file ): array {
		$size = wp_getimagesize( $file );
		if ( ! is_array( $size ) ) {
			$meta = wp_get_attachment_metadata( $attachment_id );
			return is_array( $meta ) ? array( (int) $meta['width'], (int) $meta['height'] ) : array( 0, 0 );
		}

		$width  = (int) $size[0];
		$height = (int) $size[1];
		if ( 'image/jpeg' === ( $size['mime'] ?? '' ) && function_exists( 'exif_read_data' ) ) {
			$exif        = @exif_read_data( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- broken EXIF is ignored.
			$orientation = is_array( $exif ) ? (int) ( $exif['Orientation'] ?? 1 ) : 1;
			if ( $orientation >= 5 && $orientation <= 8 ) {
				return array( $height, $width );
			}
		}

		return array( $width, $height );
	}

	/**
	 * Where the new version goes: `{name}-edited-{n}.{ext}` in this month's MediaFolder, with
	 * `-scaled`, `-rotated`, WordPress's own edit suffix and an earlier `-edited-{n}` taken off.
	 *
	 * @param int    $attachment_id Original attachment.
	 * @param string $mime          Output type.
	 * @throws RestError `500 eorb_image_edit_failed` when the folder can't be used.
	 */
	private static function target_path( int $attachment_id, string $mime ): string {
		$media = MediaFolder::open();
		if ( null === $media ) {
			self::fail_edit();
		}

		$attached = (string) get_attached_file( $attachment_id );
		$name     = pathinfo( wp_basename( $attached ), PATHINFO_FILENAME );
		$name     = (string) preg_replace( '/(-e\d{13})+$/', '', $name );
		$name     = (string) preg_replace( '/-(scaled|rotated)$/', '', $name );
		$name     = (string) preg_replace( '/-edited-\d+$/', '', $name );
		$name     = '' === $name ? 'image' : $name;

		$extension = (string) wp_get_default_extension_for_mime_type( $mime );
		$current   = strtolower( (string) pathinfo( $attached, PATHINFO_EXTENSION ) );
		if ( '' !== $current && wp_check_filetype( 'x.' . $current )['type'] === $mime ) {
			$extension = $current;
		}

		$folder = $media['path'];
		$number = 1;
		while ( array() !== (array) glob( $folder . '/' . self::glob_escape( $name ) . '-edited-' . $number . '.*' ) ) {
			++$number;
		}

		return $folder . '/' . $name . '-edited-' . $number . '.' . $extension;
	}

	/**
	 * Whether a GIF has more than one frame.
	 *
	 * @param string $file GIF file.
	 */
	public static function is_animated_gif( string $file ): bool {
		$bytes = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local upload.
		if ( false === $bytes ) {
			return false;
		}

		return preg_match_all( '#\x00\x21\xF9\x04.{4}\x00(\x2C|\x21)#s', $bytes ) > 1;
	}

	/**
	 * Escape glob characters in a file name.
	 *
	 * @param string $name Name.
	 */
	private static function glob_escape( string $name ): string {
		return (string) preg_replace( '/([*?\[\]])/', '[$1]', $name );
	}

	/**
	 * Fail when an editor step returned an error.
	 *
	 * @param mixed $result Editor result.
	 * @throws RestError `500 eorb_image_edit_failed`.
	 */
	private static function ok( $result ): void {
		if ( $result instanceof WP_Error ) {
			self::fail_edit();
		}
	}

	/**
	 * A whole number (an int, or a string or float holding one).
	 *
	 * @param mixed $value Value.
	 */
	private static function is_whole( $value ): bool {
		if ( is_int( $value ) ) {
			return true;
		}
		if ( is_float( $value ) ) {
			return floor( $value ) === $value;
		}

		return is_string( $value ) && 1 === preg_match( '/^-?\d+$/', $value );
	}

	/**
	 * A JSON or form boolean.
	 *
	 * @param mixed $value Value.
	 */
	private static function truthy( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'true' ), true );
	}

	/**
	 * Fail with `400 rest_invalid_param` for one field.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 * @throws RestError Always.
	 */
	private static function fail_invalid( string $field, string $message ): never {
		/* translators: %s: field name. */
		throw new RestError( 'rest_invalid_param', sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), $field ), 400, array( 'params' => array( $field => $message ) ) );
	}

	/**
	 * Fail with `500 eorb_image_edit_failed`.
	 *
	 * @throws RestError Always.
	 */
	private static function fail_edit(): never {
		throw new RestError( 'eorb_image_edit_failed', __( 'We couldn\'t save the edited image. Try again.', 'editorialorbit' ), 500 );
	}
}
