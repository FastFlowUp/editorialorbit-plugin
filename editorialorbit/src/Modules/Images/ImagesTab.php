<?php
/**
 * Settings › Publishing › Images: `GET|PUT /settings/images` (settings-schema.md §12d).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST inline errors); the screen escapes them.

/**
 * The stored tab for `eorb_settings_images`. Image sizes (`presets`) and the conflict note are
 * read here but change through `/images/presets` and the conflict check.
 *
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class ImagesTab implements TabSchema {

	public const KEY = 'images';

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
	 * Build the tab.
	 *
	 * @param ImagesSettings $settings     Settings reader.
	 * @param Capabilities   $capabilities Capability check.
	 */
	public function __construct( ImagesSettings $settings, Capabilities $capabilities ) {
		$this->settings     = $settings;
		$this->capabilities = $capabilities;
	}

	/**
	 * The REST tab key.
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * `eorb_manage_settings`.
	 */
	public function capability(): string {
		return 'eorb_manage_settings';
	}

	/**
	 * Module `images`.
	 */
	public function module(): ?string {
		return 'images';
	}

	/**
	 * The server's upload limit in MB (`upload_max_filesize`, `post_max_size`), at least 1.
	 */
	public static function server_limit_mb(): int {
		return max( 1, (int) floor( wp_max_upload_size() / MB_IN_BYTES ) );
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		$default = fn( string $key ) => fn() => $this->settings->defaults()[ $key ];
		$merged  = fn( string $key ) => fn( $stored ) => ImagesSettings::merge( $this->settings->defaults(), array( $key => $stored ) )[ $key ];

		return array(
			'formats'        => array(
				'type'      => 'custom',
				'default'   => $default( 'formats' ),
				'validate'  => array( $this, 'validate_formats' ),
				'normalize' => $merged( 'formats' ),
			),
			'max_upload_mb'  => array(
				'type'     => 'custom',
				'default'  => $default( 'max_upload_mb' ),
				'validate' => static function ( $value ): int {
					if ( is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) ) {
						$value = (int) $value;
					}
					$server = self::server_limit_mb();
					if ( ! is_int( $value ) || $value < 1 || $value > min( 200, $server ) ) {
						throw new InvalidArgumentException(
							sprintf(
								/* translators: 1: largest value in MB, 2: server limit in MB. */
								__( 'Enter 1 to %1$d MB. Your server allows up to %2$d MB.', 'editorialorbit' ),
								min( 200, $server ),
								$server
							)
						);
					}
					return $value;
				},
			),
			'resize'         => array(
				'type'      => 'custom',
				'default'   => $default( 'resize' ),
				'validate'  => array( self::class, 'validate_resize' ),
				'normalize' => $merged( 'resize' ),
			),
			'quality'        => array(
				'type'     => 'custom',
				'default'  => $default( 'quality' ),
				'validate' => static fn( $value ): string => self::enum( $value, ImagesSettings::PRESETS ),
			),
			'strip'          => array(
				'type'      => 'custom',
				'default'   => $default( 'strip' ),
				'validate'  => static function ( $value ): array {
					if ( ! is_array( $value ) || ! is_bool( $value['on'] ?? null ) || ! is_bool( $value['keep_in_original'] ?? false ) ) {
						throw new InvalidArgumentException( __( 'Choose on or off.', 'editorialorbit' ) );
					}
					return array(
						'on'               => $value['on'],
						'keep_in_original' => (bool) ( $value['keep_in_original'] ?? false ),
					);
				},
				'normalize' => $merged( 'strip' ),
			),
			'webp'           => array(
				'type'     => 'custom',
				'default'  => $default( 'webp' ),
				'validate' => fn( $value ): bool => $this->validate_writable( $value, 'webp' ),
			),
			'avif'           => array(
				'type'     => 'custom',
				'default'  => $default( 'avif' ),
				'validate' => fn( $value ): bool => $this->validate_writable( $value, 'avif' ),
			),
			'webp_keep_jpeg' => array(
				'type'    => 'bool',
				'default' => $default( 'webp_keep_jpeg' ),
			),
			'heic_target'    => array(
				'type'     => 'custom',
				'default'  => $default( 'heic_target' ),
				'validate' => static fn( $value ): string => self::enum( $value, array( 'jpeg', 'webp' ) ),
			),
			'delivery'       => array(
				'type'     => 'custom',
				'default'  => $default( 'delivery' ),
				'validate' => static fn( $value ): string => self::enum( $value, array( 'picture', 'replace' ) ),
			),
			'svg_roles'      => array(
				'type'     => 'custom',
				'default'  => $default( 'svg_roles' ),
				'validate' => static function ( $value ): array {
					$roles = function_exists( 'wp_roles' ) ? array_keys( wp_roles()->roles ) : array();
					if ( ! is_array( $value ) || array() !== array_diff( array_map( 'strval', $value ), $roles ) ) {
						throw new InvalidArgumentException( __( 'Choose roles that exist on this site.', 'editorialorbit' ) );
					}
					return array_values( array_unique( array_map( 'strval', $value ) ) );
				},
			),
			// Changed through /images/presets (SCR-IMG-02); read-only here.
			'presets'        => array(
				'type'      => 'custom',
				'default'   => $default( 'presets' ),
				'normalize' => $merged( 'presets' ),
			),
		);
	}

	/**
	 * `formats`: bools; AVIF and HEIC only when this server reads them.
	 *
	 * @param mixed $value Submitted.
	 * @return array<string, bool>
	 * @throws InvalidArgumentException With the inline message.
	 */
	public function validate_formats( $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( __( 'Choose which formats can be uploaded.', 'editorialorbit' ) );
		}

		$clean = array();
		foreach ( ImagesSettings::FORMATS as $format ) {
			$on = $value[ $format ] ?? false;
			if ( ! is_bool( $on ) ) {
				throw new InvalidArgumentException( __( 'Choose on or off.', 'editorialorbit' ) );
			}
			$clean[ $format ] = $on;
		}

		if ( $clean['heic'] && ! $this->capabilities->can_read( 'heic' ) ) {
			throw new InvalidArgumentException( __( 'Your server can\'t read HEIC photos.', 'editorialorbit' ) );
		}
		if ( $clean['avif'] && ! $this->capabilities->can_read( 'avif' ) ) {
			throw new InvalidArgumentException( __( 'Your server can\'t read AVIF files.', 'editorialorbit' ) );
		}
		if ( ! in_array( true, $clean, true ) ) {
			throw new InvalidArgumentException( __( 'Allow at least one format.', 'editorialorbit' ) );
		}

		return $clean;
	}

	/**
	 * `resize`: `{on, max_width, max_height}`, 640–8000 px.
	 *
	 * @param mixed $value Submitted.
	 * @return array{on: bool, max_width: int, max_height: int}
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_resize( $value ): array {
		if ( ! is_array( $value ) || ! is_bool( $value['on'] ?? null ) ) {
			throw new InvalidArgumentException( __( 'Choose on or off.', 'editorialorbit' ) );
		}
		$clean = array(
			'on'         => $value['on'],
			'max_width'  => 0,
			'max_height' => 0,
		);
		foreach ( array( 'max_width', 'max_height' ) as $side ) {
			$px = $value[ $side ] ?? null;
			if ( is_string( $px ) && 1 === preg_match( '/^\d+$/', $px ) ) {
				$px = (int) $px;
			}
			if ( ! is_int( $px ) || $px < 640 || $px > 8000 ) {
				throw new InvalidArgumentException( __( 'Use 640 to 8000 pixels.', 'editorialorbit' ) );
			}
			$clean[ $side ] = $px;
		}

		return $clean;
	}

	/**
	 * A bool that can be true only when the server writes the format.
	 *
	 * @param mixed  $value  Submitted.
	 * @param string $format `webp` or `avif`.
	 * @throws InvalidArgumentException With the capability sentence.
	 */
	private function validate_writable( $value, string $format ): bool {
		if ( ! is_bool( $value ) ) {
			throw new InvalidArgumentException( __( 'Choose on or off.', 'editorialorbit' ) );
		}
		if ( $value && ! $this->capabilities->can_write( $format ) ) {
			throw new InvalidArgumentException( self::cant_write_sentence( $format ) );
		}

		return $value;
	}

	/**
	 * "Your server can't make AVIF files. Ask your host to add AVIF support to Imagick or GD."
	 *
	 * @param string $format `webp` or `avif`.
	 */
	public static function cant_write_sentence( string $format ): string {
		return 'avif' === $format
			? __( 'Your server can\'t make AVIF files. Ask your host to add AVIF support to Imagick or GD.', 'editorialorbit' )
			: __( 'Your server can\'t make WebP files. Ask your host to add WebP support to Imagick or GD.', 'editorialorbit' );
	}

	/**
	 * One of a list.
	 *
	 * @param mixed $value   Submitted.
	 * @param array $allowed Values.
	 * @phpstan-param list<string> $allowed
	 * @throws InvalidArgumentException When it isn't one of them.
	 */
	private static function enum( $value, array $allowed ): string {
		if ( ! is_string( $value ) || ! in_array( $value, $allowed, true ) ) {
			throw new InvalidArgumentException( __( 'Choose one of the options.', 'editorialorbit' ) );
		}

		return $value;
	}
}
