<?php
/**
 * Allowed formats and the largest upload (images.md §3, EO-IMG-002, EO-IMG-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Narrows WordPress's upload rules for images; never widens them beyond HEIC (when this server
 * reads it) and sanitised SVG (for the chosen roles). The same filters run for the Media
 * Library, the media modal, the EditorialOrbit editor and `POST /wp/v2/media`.
 */
final class UploadPolicy {

	/**
	 * Format key => file extensions.
	 *
	 * @var array<string, list<string>>
	 */
	public const EXTENSIONS = array(
		'jpeg' => array( 'jpg', 'jpeg', 'jpe' ),
		'png'  => array( 'png' ),
		'webp' => array( 'webp' ),
		'avif' => array( 'avif' ),
		'gif'  => array( 'gif' ),
		'svg'  => array( 'svg' ),
		'heic' => array( 'heic', 'heif', 'heics', 'heifs' ),
	);

	/**
	 * Format key => MIME types.
	 *
	 * @var array<string, list<string>>
	 */
	public const FORMAT_MIMES = array(
		'jpeg' => array( 'image/jpeg', 'image/pjpeg' ),
		'png'  => array( 'image/png' ),
		'webp' => array( 'image/webp' ),
		'avif' => array( 'image/avif' ),
		'gif'  => array( 'image/gif' ),
		'svg'  => array( 'image/svg+xml' ),
		'heic' => array( 'image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence' ),
	);

	/**
	 * Settings reader.
	 *
	 * @var ImagesSettings
	 */
	private ImagesSettings $settings;

	/**
	 * Capability check.
	 *
	 * @var Capabilities
	 */
	private Capabilities $capabilities;

	/**
	 * SVG sanitiser.
	 *
	 * @var SvgSanitizer
	 */
	private SvgSanitizer $svg;

	/**
	 * Build the policy.
	 *
	 * @param ImagesSettings $settings     Settings reader.
	 * @param Capabilities   $capabilities Capability check.
	 * @param SvgSanitizer   $svg          SVG sanitiser.
	 */
	public function __construct( ImagesSettings $settings, Capabilities $capabilities, SvgSanitizer $svg ) {
		$this->settings     = $settings;
		$this->capabilities = $capabilities;
		$this->svg          = $svg;
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'upload_mimes', array( $this, 'upload_mimes' ), 20, 2 );
		add_filter( 'wp_check_filetype_and_ext', array( $this, 'check_filetype' ), 20, 4 );
		add_filter( 'wp_handle_upload_prefilter', array( $this, 'prefilter' ), 5 );
		add_filter( 'wp_handle_sideload_prefilter', array( $this, 'prefilter' ), 5 );
		add_filter( 'plupload_default_settings', array( $this, 'plupload' ) );
		add_filter( 'plupload_init', array( $this, 'plupload' ) );
	}

	/**
	 * `plupload_default_settings` and `plupload_init`: let the browser send image formats this
	 * site refuses, so the media modal and the uploader show the server's sentence ("This site
	 * doesn't accept HEIC files. Allowed: …", EO-IMG-002) instead of WordPress's "This file
	 * cannot be processed by the web server.". The server still refuses them in `prefilter()`.
	 *
	 * @param mixed $settings Plupload settings.
	 * @return mixed
	 */
	public function plupload( $settings ) {
		if ( ! is_array( $settings ) || ! isset( $settings['filters']['mime_types'][0]['extensions'] ) || ! is_string( $settings['filters']['mime_types'][0]['extensions'] ) ) {
			return $settings;
		}
		$listed = array_filter( explode( ',', $settings['filters']['mime_types'][0]['extensions'] ) );
		foreach ( $this->settings->get()['formats'] as $format => $on ) {
			if ( ! $on && isset( self::EXTENSIONS[ $format ] ) ) {
				$listed = array_merge( $listed, self::EXTENSIONS[ $format ] );
			}
		}
		$settings['filters']['mime_types'][0]['extensions'] = implode( ',', array_values( array_unique( $listed ) ) );

		return $settings;
	}

	/**
	 * Plain format names.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'jpeg' => 'JPEG',
			'png'  => 'PNG',
			'webp' => 'WebP',
			'avif' => 'AVIF',
			'gif'  => 'GIF',
			'svg'  => 'SVG',
			'heic' => 'HEIC',
		);
	}

	/**
	 * The image format of a file name, or null for other files.
	 *
	 * @param string $name File name.
	 */
	public static function format_of( string $name ): ?string {
		$ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		foreach ( self::EXTENSIONS as $format => $extensions ) {
			if ( in_array( $ext, $extensions, true ) ) {
				return $format;
			}
		}

		return null;
	}

	/**
	 * Whether a user may upload SVG (format ticked and the user has one of the roles).
	 *
	 * @param WP_User|null $user User; null for the current one.
	 */
	public function svg_allowed_for( ?WP_User $user = null ): bool {
		$settings = $this->settings->get();
		if ( empty( $settings['formats']['svg'] ) ) {
			return false;
		}
		$user = $user ?? wp_get_current_user();

		return array() !== array_intersect( (array) $user->roles, $settings['svg_roles'] );
	}

	/**
	 * `upload_mimes`: remove unticked formats; add HEIC (readable) and SVG (allowed roles).
	 *
	 * @param mixed $mimes Extension regex => MIME.
	 * @param mixed $user  User, ID or null.
	 * @return mixed
	 */
	public function upload_mimes( $mimes, $user = null ) {
		if ( ! is_array( $mimes ) ) {
			return $mimes;
		}

		$formats = $this->settings->get()['formats'];

		foreach ( self::FORMAT_MIMES as $format => $types ) {
			if ( 'svg' === $format || ! empty( $formats[ $format ] ) ) {
				continue;
			}
			foreach ( $mimes as $exts => $mime ) {
				if ( in_array( $mime, $types, true ) ) {
					unset( $mimes[ $exts ] );
				}
			}
		}

		if ( ! empty( $formats['heic'] ) && $this->capabilities->can_read( 'heic' ) && ! in_array( 'image/heic', $mimes, true ) ) {
			$mimes['heic|heif'] = 'image/heic';
		}

		$user_object = $user instanceof WP_User ? $user : ( is_numeric( $user ) && (int) $user > 0 ? get_userdata( (int) $user ) : null );
		if ( $this->svg_allowed_for( $user_object instanceof WP_User ? $user_object : null ) ) {
			$mimes['svg'] = 'image/svg+xml';
		} else {
			foreach ( $mimes as $exts => $mime ) {
				if ( 'image/svg+xml' === $mime ) {
					unset( $mimes[ $exts ] );
				}
			}
		}

		return $mimes;
	}

	/**
	 * `wp_check_filetype_and_ext`: confirm SVG and HEIC by their content (images.md §3).
	 *
	 * @param mixed $data     `{ext, type, proper_filename}`.
	 * @param mixed $file     Full path.
	 * @param mixed $filename File name.
	 * @param mixed $mimes    Allowed MIME types.
	 * @return mixed
	 */
	public function check_filetype( $data, $file, $filename, $mimes = null ) {
		if ( ! is_array( $data ) || ! is_string( $file ) || ! is_string( $filename ) ) {
			return $data;
		}

		$format = self::format_of( $filename );
		if ( 'svg' !== $format && 'heic' !== $format ) {
			return $data;
		}

		$allowed = is_array( $mimes ) ? $mimes : get_allowed_mime_types();
		$type    = 'svg' === $format ? 'image/svg+xml' : 'image/heic';
		if ( ! in_array( $type, $allowed, true ) ) {
			return $data;
		}

		$real = 'svg' === $format ? self::looks_like_svg( $file ) : 'image/heic' === Capabilities::sniff( $file );
		if ( ! $real ) {
			return array(
				'ext'             => false,
				'type'            => false,
				'proper_filename' => false,
			);
		}

		return array(
			'ext'             => strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) ),
			'type'            => $type,
			'proper_filename' => $data['proper_filename'] ?? false,
		);
	}

	/**
	 * Whether a file's root element is `<svg>` (after an XML prolog, comments or a DOCTYPE).
	 *
	 * @param string $path File path.
	 */
	public static function looks_like_svg( string $path ): bool {
		if ( ! is_readable( $path ) ) {
			return false;
		}
		$head = (string) file_get_contents( $path, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload.
		$head = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $head );
		$head = (string) preg_replace( '/<\?xml.*?\?>|<!--.*?-->|<!DOCTYPE[^>\[]*(\[.*?\])?\s*>/s', '', $head );

		return 1 === preg_match( '/^\s*<svg[\s>]/i', $head );
	}

	/**
	 * `wp_handle_upload_prefilter` (p5): size, format and SVG checks before anything is written.
	 *
	 * @param mixed $file `$_FILES` entry.
	 * @return mixed
	 */
	public function prefilter( $file ) {
		if ( ! is_array( $file ) || ! isset( $file['name'] ) || ! is_string( $file['name'] ) || ! empty( $file['error'] ) ) {
			return $file;
		}

		$format = self::format_of( $file['name'] );
		if ( null === $format ) {
			return $file;
		}

		$settings = $this->settings->get();

		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
		if ( $size <= 0 && isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) && is_file( $file['tmp_name'] ) ) {
			$size = (int) filesize( $file['tmp_name'] );
		}
		$limit = $settings['max_upload_mb'] * MB_IN_BYTES;
		if ( $size > $limit ) {
			$file['error'] = sprintf(
				/* translators: 1: file size in MB, 2: limit in MB. */
				__( 'This image is %1$d MB. The limit is %2$d MB.', 'editorialorbit' ),
				(int) ceil( $size / MB_IN_BYTES ),
				$settings['max_upload_mb']
			);
			return $file;
		}

		$allowed = 'svg' === $format ? $this->svg_allowed_for() : ! empty( $settings['formats'][ $format ] );
		if ( ! $allowed ) {
			$file['error'] = self::not_accepted_message( $format, $settings['formats'] );
			return $file;
		}

		if ( 'heic' === $format && ! $this->capabilities->can_read( 'heic' ) ) {
			$file['error'] = __( 'Your server can\'t read HEIC photos.', 'editorialorbit' );
			return $file;
		}

		if ( 'svg' === $format && isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ) {
			if ( ! self::looks_like_svg( $file['tmp_name'] ) || ! $this->svg->sanitize_file( $file['tmp_name'] ) ) {
				$file['error'] = __( 'This SVG has content we can\'t make safe.', 'editorialorbit' );
				return $file;
			}
			clearstatcache( true, $file['tmp_name'] );
			$file['size'] = (int) filesize( $file['tmp_name'] );
		}

		return $file;
	}

	/**
	 * "This site doesn't accept HEIC files. Allowed: JPEG, PNG, WebP, GIF."
	 *
	 * @param string              $format  Refused format.
	 * @param array<string, bool> $formats Allowed formats.
	 */
	public static function not_accepted_message( string $format, array $formats ): string {
		$labels  = self::labels();
		$allowed = array();
		foreach ( $labels as $key => $label ) {
			if ( ! empty( $formats[ $key ] ) ) {
				$allowed[] = $label;
			}
		}

		return sprintf(
			/* translators: 1: format, e.g. "HEIC", 2: comma-separated allowed formats. */
			__( 'This site doesn\'t accept %1$s files. Allowed: %2$s.', 'editorialorbit' ),
			$labels[ $format ] ?? strtoupper( $format ),
			implode( ', ', $allowed )
		);
	}
}
