<?php
/**
 * `eorb_settings_images`: read with defaults, quality per preset and the settings hash.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

defined( 'ABSPATH' ) || exit;

/**
 * The Image optimisation settings (settings-schema.md §12d). Defaults that depend on the
 * server (AVIF and HEIC uploads, WebP versions) come from the capability check.
 *
 * @phpstan-type ImagePreset array{slug: string, name: string, width: int, height: int, crop: bool, use_for: list<string>, builtin: bool, enabled: bool}
 * @phpstan-type Settings array{formats: array<string, bool>, max_upload_mb: int, resize: array{on: bool, max_width: int, max_height: int}, quality: string, strip: array{on: bool, keep_in_original: bool}, webp: bool, avif: bool, webp_keep_jpeg: bool, heic_target: string, delivery: string, svg_roles: list<string>, presets: list<ImagePreset>, conflict?: array{plugin: string, at: string}}
 */
final class ImagesSettings {

	public const OPTION = 'eorb_settings_images';

	public const FORMATS = array( 'jpeg', 'png', 'webp', 'avif', 'gif', 'svg', 'heic' );

	public const PRESETS = array( 'balanced', 'high', 'smallest' );

	/**
	 * Quality per preset and MIME (images.md §4).
	 *
	 * @var array<string, array{jpeg: int, webp: int, avif: int}>
	 */
	public const QUALITY = array(
		'balanced' => array(
			'jpeg' => 82,
			'webp' => 80,
			'avif' => 60,
		),
		'high'     => array(
			'jpeg' => 90,
			'webp' => 88,
			'avif' => 72,
		),
		'smallest' => array(
			'jpeg' => 70,
			'webp' => 65,
			'avif' => 45,
		),
	);

	/**
	 * Built-in image sizes (images.md §5).
	 *
	 * @var list<ImagePreset>
	 */
	public const BUILTIN_PRESETS = array(
		array(
			'slug'    => 'social',
			'name'    => 'Social',
			'width'   => 1200,
			'height'  => 630,
			'crop'    => true,
			'use_for' => array( 'social' ),
			'builtin' => true,
			'enabled' => true,
		),
		array(
			'slug'    => 'hero',
			'name'    => 'Hero',
			'width'   => 1920,
			'height'  => 800,
			'crop'    => true,
			'use_for' => array(),
			'builtin' => true,
			'enabled' => true,
		),
		array(
			'slug'    => 'square',
			'name'    => 'Square',
			'width'   => 1080,
			'height'  => 1080,
			'crop'    => true,
			'use_for' => array(),
			'builtin' => true,
			'enabled' => true,
		),
	);

	/**
	 * Capability check.
	 *
	 * @var Capabilities
	 */
	private Capabilities $capabilities;

	/**
	 * Build the reader.
	 *
	 * @param Capabilities $capabilities Capability check.
	 */
	public function __construct( Capabilities $capabilities ) {
		$this->capabilities = $capabilities;
	}

	/**
	 * Defaults, with the server-dependent ones from the capability check.
	 *
	 * @return Settings
	 */
	public function defaults(): array {
		$caps = $this->capabilities->cached_or_safe();

		return array(
			'formats'        => array(
				'jpeg' => true,
				'png'  => true,
				'webp' => true,
				'avif' => ! empty( $caps['formats']['avif']['read'] ),
				'gif'  => true,
				'svg'  => false,
				'heic' => ! empty( $caps['formats']['heic']['read'] ),
			),
			'max_upload_mb'  => 20,
			'resize'         => array(
				'on'         => true,
				'max_width'  => 2560,
				'max_height' => 2560,
			),
			'quality'        => 'balanced',
			'strip'          => array(
				'on'               => true,
				'keep_in_original' => false,
			),
			'webp'           => ! empty( $caps['formats']['webp']['write'] ),
			'avif'           => false,
			'webp_keep_jpeg' => false,
			'heic_target'    => 'jpeg',
			'delivery'       => 'picture',
			'svg_roles'      => array( 'administrator', 'editor' ),
			'presets'        => self::BUILTIN_PRESETS,
		);
	}

	/**
	 * The stored settings over the defaults, normalised.
	 *
	 * @return Settings
	 */
	public function get(): array {
		$stored = get_option( self::OPTION, array() );

		return self::merge( $this->defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Save a whole settings array (already validated).
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	public function save( array $settings ): void {
		update_option( self::OPTION, $settings );
	}

	/**
	 * Change some keys and save.
	 *
	 * @param array<string, mixed> $changes Keys to change.
	 */
	public function update( array $changes ): void {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		foreach ( $changes as $key => $value ) {
			if ( null === $value ) {
				unset( $stored[ $key ] );
			} else {
				$stored[ $key ] = $value;
			}
		}

		update_option( self::OPTION, $stored );
	}

	/**
	 * Stored values over defaults, every key typed.
	 *
	 * @param array<string, mixed> $defaults Defaults.
	 * @param array<string, mixed> $stored   Stored.
	 * @return Settings
	 */
	public static function merge( array $defaults, array $stored ): array {
		$out = $defaults;

		if ( isset( $stored['formats'] ) && is_array( $stored['formats'] ) ) {
			foreach ( self::FORMATS as $format ) {
				if ( array_key_exists( $format, $stored['formats'] ) ) {
					$out['formats'][ $format ] = (bool) $stored['formats'][ $format ];
				}
			}
		}
		if ( isset( $stored['max_upload_mb'] ) && is_numeric( $stored['max_upload_mb'] ) ) {
			$out['max_upload_mb'] = max( 1, min( 200, (int) $stored['max_upload_mb'] ) );
		}
		if ( isset( $stored['resize'] ) && is_array( $stored['resize'] ) ) {
			$resize = $stored['resize'];
			if ( array_key_exists( 'on', $resize ) ) {
				$out['resize']['on'] = (bool) $resize['on'];
			}
			foreach ( array( 'max_width', 'max_height' ) as $side ) {
				if ( isset( $resize[ $side ] ) && is_numeric( $resize[ $side ] ) ) {
					$out['resize'][ $side ] = max( 640, min( 8000, (int) $resize[ $side ] ) );
				}
			}
		}
		if ( isset( $stored['quality'] ) && in_array( $stored['quality'], self::PRESETS, true ) ) {
			$out['quality'] = (string) $stored['quality'];
		}
		if ( isset( $stored['strip'] ) && is_array( $stored['strip'] ) ) {
			foreach ( array( 'on', 'keep_in_original' ) as $key ) {
				if ( array_key_exists( $key, $stored['strip'] ) ) {
					$out['strip'][ $key ] = (bool) $stored['strip'][ $key ];
				}
			}
		}
		foreach ( array( 'webp', 'avif', 'webp_keep_jpeg' ) as $key ) {
			if ( array_key_exists( $key, $stored ) ) {
				$out[ $key ] = (bool) $stored[ $key ];
			}
		}
		if ( isset( $stored['heic_target'] ) && in_array( $stored['heic_target'], array( 'jpeg', 'webp' ), true ) ) {
			$out['heic_target'] = (string) $stored['heic_target'];
		}
		if ( isset( $stored['delivery'] ) && in_array( $stored['delivery'], array( 'picture', 'replace' ), true ) ) {
			$out['delivery'] = (string) $stored['delivery'];
		}
		if ( isset( $stored['svg_roles'] ) && is_array( $stored['svg_roles'] ) ) {
			$out['svg_roles'] = array_values( array_filter( array_map( 'strval', $stored['svg_roles'] ), static fn( string $role ): bool => '' !== $role ) );
		}
		if ( isset( $stored['presets'] ) && is_array( $stored['presets'] ) ) {
			$out['presets'] = self::merge_presets( $stored['presets'] );
		}
		if ( isset( $stored['conflict'] ) && is_array( $stored['conflict'] ) && isset( $stored['conflict']['plugin'] ) ) {
			$out['conflict'] = array(
				'plugin' => (string) $stored['conflict']['plugin'],
				'at'     => (string) ( $stored['conflict']['at'] ?? '' ),
			);
		}

		/**
		 * Every key typed above.
		 *
		 * @var Settings $out
		 */
		return $out;
	}

	/**
	 * Stored image sizes; the built-ins are always there (they can be turned off, not deleted).
	 *
	 * @param array<mixed> $stored Stored list.
	 * @return list<ImagePreset>
	 */
	private static function merge_presets( array $stored ): array {
		$by_slug = array();
		foreach ( self::BUILTIN_PRESETS as $preset ) {
			$by_slug[ $preset['slug'] ] = $preset;
		}

		foreach ( $stored as $row ) {
			$preset = self::clean_preset( $row );
			if ( null === $preset ) {
				continue;
			}
			if ( isset( $by_slug[ $preset['slug'] ] ) && $by_slug[ $preset['slug'] ]['builtin'] ) {
				$preset['builtin'] = true;
			} else {
				$preset['builtin'] = false;
			}
			$by_slug[ $preset['slug'] ] = $preset;
		}

		return array_values( $by_slug );
	}

	/**
	 * One stored image size, or null when it is malformed.
	 *
	 * @param mixed $row Stored row.
	 * @return ImagePreset|null
	 */
	public static function clean_preset( $row ): ?array {
		if ( ! is_array( $row ) || ! isset( $row['slug'], $row['width'], $row['height'] ) || ! is_string( $row['slug'] ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/^[a-z0-9-]{2,40}$/', $row['slug'] ) ) {
			return null;
		}

		$use_for = isset( $row['use_for'] ) && is_array( $row['use_for'] )
			? array_values( array_intersect( array( 'social', 'featured_sites', 'blocks' ), array_map( 'strval', $row['use_for'] ) ) )
			: array();

		return array(
			'slug'    => $row['slug'],
			'name'    => isset( $row['name'] ) && is_string( $row['name'] ) && '' !== $row['name'] ? $row['name'] : $row['slug'],
			'width'   => max( 16, min( 6000, (int) $row['width'] ) ),
			'height'  => max( 16, min( 6000, (int) $row['height'] ) ),
			'crop'    => ! empty( $row['crop'] ),
			'use_for' => $use_for,
			'builtin' => ! empty( $row['builtin'] ),
			'enabled' => ! array_key_exists( 'enabled', $row ) || ! empty( $row['enabled'] ),
		);
	}

	/**
	 * Quality for a preset and MIME, through `eorb_img_quality`. Null for PNG and GIF (lossless).
	 *
	 * @param string $preset Preset key.
	 * @param string $mime   MIME type.
	 */
	public static function quality( string $preset, string $mime ): ?int {
		$table = self::QUALITY[ $preset ] ?? self::QUALITY['balanced'];
		$map   = array(
			'image/jpeg' => 'jpeg',
			'image/webp' => 'webp',
			'image/avif' => 'avif',
		);

		if ( ! isset( $map[ $mime ] ) ) {
			return null;
		}

		/**
		 * Filters the quality used for one MIME type and preset (EO-IMG-004).
		 *
		 * @param int    $quality Quality 1–100.
		 * @param string $mime    MIME type.
		 * @param string $preset  `balanced`, `high` or `smallest`.
		 */
		$quality = apply_filters( 'eorb_img_quality', $table[ $map[ $mime ] ], $mime, $preset );

		return max( 1, min( 100, (int) $quality ) );
	}

	/**
	 * Hash of the settings that change output (resize, quality, strip, formats, sizes), so bulk
	 * optimise knows which images were done with older settings (images.md §7).
	 *
	 * @param array<string, mixed> $settings Settings from get().
	 */
	public static function hash( array $settings ): string {
		$sizes = array();
		foreach ( (array) ( $settings['presets'] ?? array() ) as $preset ) {
			if ( is_array( $preset ) && ! empty( $preset['enabled'] ) ) {
				$sizes[] = array( $preset['slug'] ?? '', $preset['width'] ?? 0, $preset['height'] ?? 0, ! empty( $preset['crop'] ) );
			}
		}

		$relevant = array(
			'resize'  => $settings['resize'] ?? null,
			'quality' => $settings['quality'] ?? null,
			'strip'   => $settings['strip'] ?? null,
			'webp'    => $settings['webp'] ?? null,
			'avif'    => $settings['avif'] ?? null,
			'sizes'   => $sizes,
		);

		return sha1( (string) wp_json_encode( $relevant ) );
	}
}
