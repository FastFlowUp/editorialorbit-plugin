<?php
/**
 * What this server's image editor can read and write (images.md §2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use Closure;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * `Capabilities::detect()` asks WordPress's image editors which formats they handle and makes a
 * real 16×16 test encode for WebP and AVIF, because some Imagick builds list a format they can't
 * write (EO-IMG-001). The result is cached for a day in the transient `eorb_img_capabilities`.
 * A failed check never blocks an upload (business rule 4): callers get safe_result().
 *
 * @phpstan-type FormatCaps array{read: bool, write: bool, slow?: bool}
 * @phpstan-type CapsResult array{editor: string|null, editor_version: string|null, formats: array<string, FormatCaps>, max_pixels: int, checked_at: string, error?: bool}
 */
final class Capabilities {

	public const TRANSIENT = 'eorb_img_capabilities';

	/**
	 * Seconds an AVIF test encode may take before AVIF counts as slow (EO-IMG-010).
	 */
	public const AVIF_SLOW_SECONDS = 10.0;

	/**
	 * MIME per format key.
	 *
	 * @var array<string, string>
	 */
	public const MIMES = array(
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
		'webp' => 'image/webp',
		'avif' => 'image/avif',
		'heic' => 'image/heic',
	);

	/**
	 * A 16×16 RGB PNG used for the test encodes.
	 */
	private const TEST_PNG = 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAABlklEQVR42hXRURVEIQhFUSMYgQhGMAIRiGCEE8EIRiACEYhABCLMG7/ZrMt1jMEcyGAN9kAHNjgDBnfwBj6IQQ5q0IMxJnMikzXZE53Y5EyY3Mmb+CQmOalJzw8IUxBhCVtQwYQjIFzhCS6EkEIJLR9YzIUs1mIvdGGLs2BxF2/hi1jkoha9PrCZG9mszd7oxjZnw+Zu3sY3sclNbXp/QJmKKEvZiiqmHAXlKk9xJZRUSmn9gDENMZaxDTXMOAbGNZ7hRhhplNH2gcM8yGEd9kEPdjgHDvfwDn6IQx7q0OcD/wK/Sr4jv9hfkG/1N/x/Fx44BCQU9Pc94zIvclmXfdGLXc79j9/Lu/glLnmpS98PPOZDHuuxH/qwx3n/5ffxHv6IRz7q0e8DznTEWc521DHn+D/KdZ7jTjjplNP+gWAGEqxgBxpYcOIf/AYv8CCCDCro+EAyE0lWshNNLDn5P/MmL/Ekkkwq6fxAMQspVrELLaw49S/lFq/wIoosquj6QDMbaVazG22sOf2v8Dav8SaabKrp5geIAnAQC3NfwAAAAABJRU5ErkJggg==';

	/**
	 * True while a check runs: the test encode loads an image editor, which reads the allowed
	 * MIME types, which read our settings, whose defaults ask for this check again.
	 *
	 * @var bool
	 */
	private static bool $running = false;

	/**
	 * `( string $mime, list<string> $methods ): bool`, defaults to wp_image_editor_supports().
	 *
	 * @var Closure
	 */
	private Closure $supports;

	/**
	 * `( string $mime ): array{ok: bool, seconds: float}`, the real test encode.
	 *
	 * @var Closure
	 */
	private Closure $encode_test;

	/**
	 * `(): array{0: string|null, 1: string|null}`, the editor key and version.
	 *
	 * @var Closure
	 */
	private Closure $editor;

	/**
	 * Build the check. The closures are seams for tests.
	 *
	 * @param Closure|null $supports    `( string $mime, list<string> $methods ): bool`.
	 * @param Closure|null $encode_test `( string $mime ): array{ok: bool, seconds: float}`.
	 * @param Closure|null $editor      `(): array{0: string|null, 1: string|null}`.
	 */
	public function __construct( ?Closure $supports = null, ?Closure $encode_test = null, ?Closure $editor = null ) {
		$this->supports    = $supports ?? static fn( string $mime, array $methods ): bool => (bool) wp_image_editor_supports(
			array(
				'mime_type' => $mime,
				'methods'   => $methods,
			)
		);
		$this->encode_test = $encode_test ?? Closure::fromCallable( array( self::class, 'test_encode' ) );
		$this->editor      = $editor ?? Closure::fromCallable( array( self::class, 'chosen_editor' ) );
	}

	/**
	 * Run the check now (not cached).
	 *
	 * @return CapsResult
	 */
	public function detect(): array {
		$editor  = ( $this->editor )();
		$formats = array();

		foreach ( self::MIMES as $key => $mime ) {
			$read  = null !== $editor[0] && ( $this->supports )( $mime, array() );
			$write = $read && 'heic' !== $key && ( $this->supports )( $mime, array( 'resize', 'save' ) );

			$formats[ $key ] = array(
				'read'  => $read,
				'write' => $write,
			);

			if ( 'webp' === $key || 'avif' === $key ) {
				$slow = false;
				if ( $write ) {
					$test  = ( $this->encode_test )( $mime );
					$write = ! empty( $test['ok'] );
					$slow  = $write && (float) ( $test['seconds'] ?? 0 ) > self::AVIF_SLOW_SECONDS;
				}
				$formats[ $key ]['write'] = $write;
				if ( 'avif' === $key ) {
					$formats[ $key ]['slow'] = $slow;
				}
			}
		}

		return array(
			'editor'         => $editor[0],
			'editor_version' => $editor[1],
			'formats'        => $formats,
			'max_pixels'     => self::max_pixels(),
			'checked_at'     => gmdate( 'c' ),
		);
	}

	/**
	 * The cached result, or a fresh one (cached for a day). A check that throws gives
	 * safe_result() with `error: true` and isn't cached.
	 *
	 * @return CapsResult
	 */
	public function get(): array {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['formats'] ) && is_array( $cached['formats'] ) ) {
			/**
			 * Cached result.
			 *
			 * @var CapsResult $cached
			 */
			return $cached;
		}

		return $this->refresh();
	}

	/**
	 * Clear the cache and check again (**Check again**, `eorb_img_capability_refresh`).
	 *
	 * @return CapsResult
	 */
	public function refresh(): array {
		if ( self::$running ) {
			return self::safe_result();
		}
		delete_transient( self::TRANSIENT );

		self::$running = true;
		try {
			$result = $this->detect();
		} catch ( Throwable $error ) {
			return self::safe_result();
		} finally {
			self::$running = false;
		}

		set_transient( self::TRANSIENT, $result, DAY_IN_SECONDS );

		return $result;
	}

	/**
	 * The cached result when there is one; otherwise get(). Never throws.
	 *
	 * @return CapsResult
	 */
	public function cached_or_safe(): array {
		try {
			return $this->get();
		} catch ( Throwable $error ) {
			return self::safe_result();
		}
	}

	/**
	 * Whether the server can write a format now (cached check).
	 *
	 * @param string $format Format key (`webp`, `avif`, …).
	 */
	public function can_write( string $format ): bool {
		$caps = $this->cached_or_safe();

		return ! empty( $caps['formats'][ $format ]['write'] );
	}

	/**
	 * Whether the server can read a format now (cached check).
	 *
	 * @param string $format Format key.
	 */
	public function can_read( string $format ): bool {
		$caps = $this->cached_or_safe();

		return ! empty( $caps['formats'][ $format ]['read'] );
	}

	/**
	 * Whether AVIF encodes are slow here (they then run in the background).
	 */
	public function avif_slow(): bool {
		$caps = $this->cached_or_safe();

		return ! empty( $caps['formats']['avif']['slow'] );
	}

	/**
	 * Whether WordPress has any image editor (Imagick or GD).
	 */
	public static function has_editor(): bool {
		return null !== self::chosen_editor()[0];
	}

	/**
	 * A result that claims nothing (a failed check).
	 *
	 * @return CapsResult
	 */
	public static function safe_result(): array {
		$formats = array();
		foreach ( array_keys( self::MIMES ) as $key ) {
			$formats[ $key ] = array(
				'read'  => false,
				'write' => false,
			);
		}
		$formats['avif']['slow'] = false;

		return array(
			'editor'         => null,
			'editor_version' => null,
			'formats'        => $formats,
			'max_pixels'     => self::max_pixels(),
			'checked_at'     => gmdate( 'c' ),
			'error'          => true,
		);
	}

	/**
	 * The editor WordPress would use, and its version.
	 *
	 * @return array{0: string|null, 1: string|null}
	 */
	public static function chosen_editor(): array {
		if ( ! function_exists( '_wp_image_editor_choose' ) ) {
			require_once ABSPATH . 'wp-includes/media.php';
		}

		$class = _wp_image_editor_choose( array( 'methods' => array( 'resize', 'save' ) ) );

		if ( false === $class ) {
			return array( null, null );
		}

		if ( is_a( $class, 'WP_Image_Editor_Imagick', true ) && class_exists( 'Imagick' ) ) {
			$version = \Imagick::getVersion();
			$string  = (string) $version['versionString'];
			$matched = preg_match( '/ImageMagick ([0-9.\-]+)/', $string, $match );

			return array( 'imagick', 1 === $matched ? $match[1] : null );
		}

		if ( is_a( $class, 'WP_Image_Editor_GD', true ) && function_exists( 'gd_info' ) ) {
			$info = gd_info();

			return array( 'gd', isset( $info['GD Version'] ) ? (string) $info['GD Version'] : null );
		}

		return array( strtolower( (string) $class ), null );
	}

	/**
	 * Encode the 16×16 PNG to a MIME and check the result's magic bytes.
	 *
	 * @param string $mime `image/webp` or `image/avif`.
	 * @return array{ok: bool, seconds: float}
	 */
	public static function test_encode( string $mime ): array {
		// REST and front-end requests don't load wp-admin's file helpers (wp_tempnam()).
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$dir = get_temp_dir();
		$src = wp_tempnam( 'eorb-img-test.png', $dir );
		$ok  = false;
		$out = '';

		$started = microtime( true );
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a bundled test image.
			if ( false !== file_put_contents( $src, base64_decode( self::TEST_PNG ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- temp file.
				$editor = wp_get_image_editor( $src );
				if ( ! is_wp_error( $editor ) ) {
					$out   = $src . ( 'image/avif' === $mime ? '.avif' : '.webp' );
					$saved = $editor->save( $out, $mime );
					if ( ! is_wp_error( $saved ) ) {
						$out = (string) $saved['path'];
						$ok  = self::sniff( $out ) === $mime;
					}
				}
			}
		} catch ( Throwable $error ) {
			$ok = false;
		}
		$seconds = microtime( true ) - $started;

		wp_delete_file( $src );
		if ( '' !== $out ) {
			wp_delete_file( $out );
		}

		return array(
			'ok'      => $ok,
			'seconds' => $seconds,
		);
	}

	/**
	 * The format of a file from its first bytes: JPEG, PNG, GIF, WebP, AVIF or HEIC.
	 *
	 * @param string $path File path.
	 * @return string|null MIME type, or null.
	 */
	public static function sniff( string $path ): ?string {
		if ( ! is_readable( $path ) ) {
			return null;
		}

		$head = (string) file_get_contents( $path, false, null, 0, 32 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.

		return self::sniff_bytes( $head );
	}

	/**
	 * The format from a file's first bytes.
	 *
	 * @param string $head At least 16 bytes.
	 * @return string|null MIME type, or null.
	 */
	public static function sniff_bytes( string $head ): ?string {
		if ( str_starts_with( $head, "\xFF\xD8\xFF" ) ) {
			return 'image/jpeg';
		}
		if ( str_starts_with( $head, "\x89PNG" ) ) {
			return 'image/png';
		}
		if ( str_starts_with( $head, 'GIF8' ) ) {
			return 'image/gif';
		}
		if ( str_starts_with( $head, 'RIFF' ) && 'WEBP' === substr( $head, 8, 4 ) ) {
			return 'image/webp';
		}
		if ( 'ftyp' === substr( $head, 4, 4 ) ) {
			$brand = substr( $head, 8, 4 );
			if ( 'avif' === $brand || 'avis' === $brand ) {
				return 'image/avif';
			}
			if ( in_array( $brand, array( 'heic', 'heix', 'mif1', 'msf1', 'heim', 'heis', 'hevc' ), true ) ) {
				return 'image/heic';
			}
		}

		return null;
	}

	/**
	 * Largest image (pixels) that fits in WordPress's image memory limit (`× 4 × 1.8`).
	 */
	public static function max_pixels(): int {
		$limit = defined( 'WP_MAX_MEMORY_LIMIT' ) ? (string) WP_MAX_MEMORY_LIMIT : '256M';
		$bytes = (int) wp_convert_hr_to_bytes( $limit );
		if ( $bytes <= 0 ) {
			return PHP_INT_MAX;
		}

		return (int) floor( $bytes / ( 4 * 1.8 ) );
	}
}
