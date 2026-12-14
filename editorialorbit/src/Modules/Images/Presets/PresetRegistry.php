<?php
/**
 * Named image sizes: `eorb-<slug>` registered with WordPress, and their changes (EO-IMG-012).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images\Presets;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Images\ImagesSettings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST errors).

/**
 * Reads `eorb_settings_images.presets[]` and registers each enabled size with
 * `add_image_size( 'eorb-' . $slug, … )`, offered in the block editor's size picker through
 * `image_size_names_choose`. Built-ins (Social, Hero, Square) can be changed or turned off but
 * not deleted; only one size holds the Social share image role.
 *
 * @phpstan-import-type ImagePreset from ImagesSettings
 */
final class PresetRegistry {

	public const PREFIX = 'eorb-';

	/**
	 * Settings reader.
	 *
	 * @var ImagesSettings
	 */
	private ImagesSettings $settings;

	/**
	 * Build the registry.
	 *
	 * @param ImagesSettings $settings Settings reader.
	 */
	public function __construct( ImagesSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		if ( did_action( 'after_setup_theme' ) ) {
			$this->add_sizes();
		} else {
			add_action( 'after_setup_theme', array( $this, 'add_sizes' ), 20 );
		}
		add_filter( 'image_size_names_choose', array( $this, 'size_names' ) );
		add_filter( 'eorb_share_image_sizes', array( $this, 'share_sizes' ) );
	}

	/**
	 * Every image size, built-ins first.
	 *
	 * @return list<ImagePreset>
	 */
	public function all(): array {
		return $this->settings->get()['presets'];
	}

	/**
	 * One image size, or null.
	 *
	 * @param string $slug Slug.
	 * @return ImagePreset|null
	 */
	public function find( string $slug ): ?array {
		foreach ( $this->all() as $preset ) {
			if ( $preset['slug'] === $slug ) {
				return $preset;
			}
		}

		return null;
	}

	/**
	 * Register the enabled sizes with WordPress.
	 */
	public function add_sizes(): void {
		foreach ( $this->all() as $preset ) {
			if ( $preset['enabled'] ) {
				add_image_size( self::PREFIX . $preset['slug'], $preset['width'], $preset['height'], $preset['crop'] );
			} else {
				remove_image_size( self::PREFIX . $preset['slug'] );
			}
		}
	}

	/**
	 * `image_size_names_choose`: our sizes with their names.
	 *
	 * @param mixed $names Size => label.
	 * @return mixed
	 */
	public function size_names( $names ) {
		if ( ! is_array( $names ) ) {
			return $names;
		}
		foreach ( $this->all() as $preset ) {
			if ( $preset['enabled'] ) {
				$names[ self::PREFIX . $preset['slug'] ] = $preset['name'];
			}
		}

		return $names;
	}

	/**
	 * `eorb_share_image_sizes`: the size marked Social share image goes first.
	 *
	 * @param mixed $sizes Sizes tried in order.
	 * @return mixed
	 */
	public function share_sizes( $sizes ) {
		if ( ! is_array( $sizes ) ) {
			return $sizes;
		}
		foreach ( $this->all() as $preset ) {
			if ( $preset['enabled'] && in_array( 'social', $preset['use_for'], true ) ) {
				return array_values( array_unique( array_merge( array( self::PREFIX . $preset['slug'] ), $sizes ) ) );
			}
		}

		return $sizes;
	}

	/**
	 * Crop sizes (core and ours) that exist now: name => [width, height].
	 *
	 * @return array<string, array{0: int, 1: int}>
	 */
	public static function crop_sizes(): array {
		$out = array();
		foreach ( wp_get_registered_image_subsizes() as $name => $size ) {
			if ( ! empty( $size['crop'] ) && (int) $size['width'] > 0 && (int) $size['height'] > 0 ) {
				$out[ (string) $name ] = array( (int) $size['width'], (int) $size['height'] );
			}
		}

		return $out;
	}

	/**
	 * Validate a submitted size. `$current` is the size being edited, or null when adding.
	 *
	 * @param array<string, mixed> $input   Submitted `{name, width, height, crop, use_for, enabled}`.
	 * @param ImagePreset|null     $current Size being edited.
	 * @return ImagePreset
	 * @throws RestError `400 rest_invalid_param` with `data.params`.
	 */
	public function validate( array $input, ?array $current ): array {
		$errors = array();

		$name = isset( $input['name'] ) && is_string( $input['name'] ) ? trim( sanitize_text_field( $input['name'] ) ) : ( $current['name'] ?? '' );
		if ( mb_strlen( $name ) < 2 || mb_strlen( $name ) > 40 ) {
			$errors['name'] = __( 'Use 2 to 40 characters.', 'editorialorbit' );
		} else {
			foreach ( $this->all() as $other ) {
				if ( ( null === $current || $other['slug'] !== $current['slug'] ) && 0 === strcasecmp( $other['name'], $name ) ) {
					/* translators: %s: size name. */
					$errors['name'] = sprintf( __( 'There\'s already a size called %s.', 'editorialorbit' ), $other['name'] );
				}
			}
		}

		$dims = array();
		foreach ( array( 'width', 'height' ) as $side ) {
			$value = $input[ $side ] ?? ( $current[ $side ] ?? null );
			if ( is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) ) {
				$value = (int) $value;
			}
			if ( ! is_int( $value ) || $value < 16 || $value > 6000 ) {
				$errors[ $side ] = 'width' === $side
					? __( 'Width must be between 16 and 6000', 'editorialorbit' )
					: __( 'Height must be between 16 and 6000', 'editorialorbit' );
				continue;
			}
			$dims[ $side ] = $value;
		}

		$use_for = $input['use_for'] ?? ( $current['use_for'] ?? array() );
		if ( ! is_array( $use_for ) || array() !== array_diff( array_map( 'strval', $use_for ), array( 'social', 'featured_sites', 'blocks' ) ) ) {
			$errors['use_for'] = __( 'Choose where this size is used.', 'editorialorbit' );
			$use_for           = array();
		}

		if ( array() !== $errors ) {
			throw new RestError(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) ),
				400,
				array( 'params' => $errors )
			);
		}

		return array(
			'slug'    => $current['slug'] ?? $this->unique_slug( $name ),
			'name'    => $name,
			'width'   => $dims['width'],
			'height'  => $dims['height'],
			'crop'    => array_key_exists( 'crop', $input ) ? (bool) $input['crop'] : (bool) ( $current['crop'] ?? true ),
			'use_for' => array_values( array_unique( array_map( 'strval', $use_for ) ) ),
			'builtin' => (bool) ( $current['builtin'] ?? false ),
			'enabled' => array_key_exists( 'enabled', $input ) ? (bool) $input['enabled'] : (bool) ( $current['enabled'] ?? true ),
		);
	}

	/**
	 * Save one size (added or changed). Marking it Social share image takes the role from the others.
	 *
	 * @param array $preset Clean size.
	 * @phpstan-param ImagePreset $preset
	 */
	public function put( array $preset ): void {
		$list  = array();
		$found = false;
		foreach ( $this->all() as $existing ) {
			if ( in_array( 'social', $preset['use_for'], true ) && $existing['slug'] !== $preset['slug'] ) {
				$existing['use_for'] = array_values( array_diff( $existing['use_for'], array( 'social' ) ) );
			}
			if ( $existing['slug'] === $preset['slug'] ) {
				$existing = $preset;
				$found    = true;
			}
			$list[] = $existing;
		}
		if ( ! $found ) {
			$list[] = $preset;
		}
		$this->settings->update( array( 'presets' => $list ) );
		$this->add_sizes();
	}

	/**
	 * Remove a custom size from the list.
	 *
	 * @param string $slug Slug.
	 */
	public function remove( string $slug ): void {
		$list = array_values( array_filter( $this->all(), static fn( array $preset ): bool => $preset['slug'] !== $slug ) );
		$this->settings->update( array( 'presets' => $list ) );
		remove_image_size( self::PREFIX . $slug );
	}

	/**
	 * Site names that use a size (EO-IMG-016), through `eorb_img_preset_sites`.
	 *
	 * @param string $slug Slug.
	 * @return list<string>
	 */
	public static function sites_using( string $slug ): array {
		/**
		 * Filters the connected sites that use an image size (names), so it can't be deleted.
		 *
		 * @param array $sites Site names.
	 * @phpstan-param list<string> $sites
		 * @param string       $slug  Size slug.
		 */
		$sites = apply_filters( 'eorb_img_preset_sites', array(), $slug );

		return is_array( $sites ) ? array_values( array_map( 'strval', $sites ) ) : array(); // @phpstan-ignore ternary.elseUnreachable (a filter may return anything)
	}

	/**
	 * A unique slug from a name.
	 *
	 * @param string $name Name.
	 */
	private function unique_slug( string $name ): string {
		$base = substr( trim( (string) preg_replace( '/[^a-z0-9-]+/', '-', sanitize_title( $name ) ), '-' ), 0, 36 );
		$base = strlen( $base ) < 2 ? 'size' : $base;
		$slug = $base;
		$n    = 2;
		while ( null !== $this->find( $slug ) ) {
			$slug = $base . '-' . $n;
			++$n;
		}

		return $slug;
	}
}
