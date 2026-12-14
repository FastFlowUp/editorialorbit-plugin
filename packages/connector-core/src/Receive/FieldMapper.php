<?php
/**
 * Writes SEO meta and custom fields of a publication (connector-protocol.md §6, R37, EO-HUB-012).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Receive;

defined( 'ABSPATH' ) || exit;

/**
 * SEO goes to the active plugin's own meta (Yoast, else Rank Math), else to EditorialOrbit's
 * fallback keys that SeoFallback prints. Keys EditorialOrbit wrote are listed in
 * `_eorb_seo_written`; a key missing from the next payload is deleted only when it is on that
 * list, so values set by hand on the site stay. Custom fields: ACF by field key
 * (`update_field`); `fields.meta` is matched by key (R750): each value is stored as post meta
 * under the same key, when the key is a custom field key (`[a-z0-9_]{1,64}`), isn't protected
 * (`is_protected_meta()`: no `_` keys of WordPress or other plugins), the acts-as user may edit
 * it (`edit_post_meta`), and it is either registered for the post type (sanitised by its own
 * callbacks) or not already holding a value EditorialOrbit didn't write. Keys written are
 * listed in `_eorb_hub_fields_written`; one the main site stops sending (the value was
 * cleared) is deleted. Anything refused is reported as a `field_ignored` warning.
 */
final class FieldMapper {

	public const YOAST     = 'yoast';
	public const RANK_MATH = 'rank_math';
	public const EO        = 'eo';

	public const WRITTEN_META = '_eorb_seo_written';

	/**
	 * Custom field keys EditorialOrbit wrote on a post (R750).
	 */
	public const FIELDS_WRITTEN_META = '_eorb_hub_fields_written';

	/**
	 * A custom field key (the main site's `eorb_fields.field_key`).
	 */
	public const FIELD_KEY_PATTERN = '/^[a-z0-9_]{1,64}$/';

	public const META_TITLE       = '_eorb_seo_title';
	public const META_DESCRIPTION = '_eorb_seo_description';
	public const META_KEYWORD     = '_eorb_seo_focus_keyword';
	public const META_CANONICAL   = '_eorb_canonical';
	public const META_NOINDEX     = '_eorb_seo_noindex';
	public const META_OG          = '_eorb_og';

	private const MAPS = array(
		self::YOAST     => array(
			'title'          => '_yoast_wpseo_title',
			'description'    => '_yoast_wpseo_metadesc',
			'focus_keyword'  => '_yoast_wpseo_focuskw',
			'canonical'      => '_yoast_wpseo_canonical',
			'og_title'       => '_yoast_wpseo_opengraph-title',
			'og_description' => '_yoast_wpseo_opengraph-description',
			'og_image'       => '_yoast_wpseo_opengraph-image',
			'og_image_id'    => '_yoast_wpseo_opengraph-image-id',
			'twitter_image'  => '_yoast_wpseo_twitter-image',
			'twitter_id'     => '_yoast_wpseo_twitter-image-id',
			'noindex'        => '_yoast_wpseo_meta-robots-noindex',
		),
		self::RANK_MATH => array(
			'title'          => 'rank_math_title',
			'description'    => 'rank_math_description',
			'focus_keyword'  => 'rank_math_focus_keyword',
			'canonical'      => 'rank_math_canonical_url',
			'og_title'       => 'rank_math_facebook_title',
			'og_description' => 'rank_math_facebook_description',
			'og_image'       => 'rank_math_facebook_image',
			'og_image_id'    => 'rank_math_facebook_image_id',
			'twitter_use_fb' => 'rank_math_twitter_use_facebook',
			'noindex'        => 'rank_math_robots',
		),
		self::EO        => array(
			'title'         => self::META_TITLE,
			'description'   => self::META_DESCRIPTION,
			'focus_keyword' => self::META_KEYWORD,
			'canonical'     => self::META_CANONICAL,
			'noindex'       => self::META_NOINDEX,
			'og'            => self::META_OG,
		),
	);

	/**
	 * The active SEO plugin: `yoast`, `rank_math` or null.
	 */
	public static function detect_seo_plugin(): ?string {
		$detected = null;
		if ( defined( 'WPSEO_VERSION' ) ) {
			$detected = self::YOAST;
		} elseif ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			$detected = self::RANK_MATH;
		}

		/**
		 * Filters which SEO plugin the connector writes to: `yoast`, `rank_math` or null for
		 * EditorialOrbit's own tags.
		 *
		 * @param string|null $detected The detected plugin.
		 */
		$filtered = apply_filters( 'eorb_hub_seo_plugin', $detected );

		return in_array( $filtered, array( self::YOAST, self::RANK_MATH ), true ) ? $filtered : null;
	}

	/**
	 * Meta keys per field for a plugin.
	 *
	 * @param string $plugin `yoast`, `rank_math` or `eo`.
	 * @return array<string, string>
	 */
	public static function map( string $plugin ): array {
		return self::MAPS[ $plugin ] ?? self::MAPS[ self::EO ];
	}

	/**
	 * Write the SEO block.
	 *
	 * @param int                  $post_id  Post.
	 * @param array<string, mixed> $seo      Payload `seo`.
	 * @param int                  $og_image Attachment ID of the sideloaded Open Graph image (0 for none or link mode).
	 * @return array{plugin: string, written: list<string>}
	 */
	public function write_seo( int $post_id, array $seo, int $og_image = 0 ): array {
		$plugin = self::detect_seo_plugin() ?? self::EO;
		$values = self::EO === $plugin ? self::eo_values( $seo, $og_image ) : self::plugin_values( $plugin, $seo, $og_image );
		$map    = self::map( $plugin );

		$before  = get_post_meta( $post_id, self::WRITTEN_META, true );
		$before  = is_array( $before ) ? array_values( array_filter( $before, 'is_string' ) ) : array();
		$written = array();

		foreach ( $map as $field => $key ) {
			$value = $values[ $field ] ?? '';
			if ( '' === $value || array() === $value ) {
				continue;
			}
			update_post_meta( $post_id, $key, is_string( $value ) ? wp_slash( $value ) : $value );
			$written[] = $key;
		}

		foreach ( array_diff( $before, $written ) as $key ) {
			delete_post_meta( $post_id, $key );
		}

		sort( $written );
		if ( array() === $written ) {
			delete_post_meta( $post_id, self::WRITTEN_META );
		} else {
			update_post_meta( $post_id, self::WRITTEN_META, $written );
		}

		return array(
			'plugin'  => $plugin,
			'written' => $written,
		);
	}

	/**
	 * Write custom fields.
	 *
	 * @param int                  $post_id   Post.
	 * @param string               $post_type Post type.
	 * @param array<string, mixed> $fields    Payload `fields` (`acf`, `meta`).
	 * @return list<array{code: string, field: string}> Warnings.
	 */
	public function write_fields( int $post_id, string $post_type, array $fields ): array {
		$warnings = array();

		$acf = is_array( $fields['acf'] ?? null ) ? $fields['acf'] : array();
		foreach ( $acf as $key => $value ) {
			$key = (string) $key;
			if ( function_exists( 'update_field' ) && 1 === preg_match( '/^field_[A-Za-z0-9]+$/', $key ) ) {
				update_field( $key, $value, $post_id );
				continue;
			}
			$warnings[] = array(
				'code'  => 'field_ignored',
				'field' => 'acf.' . $key,
			);
		}

		$meta    = is_array( $fields['meta'] ?? null ) ? $fields['meta'] : array();
		$before  = get_post_meta( $post_id, self::FIELDS_WRITTEN_META, true );
		$before  = is_array( $before ) ? array_values( array_filter( $before, 'is_string' ) ) : array();
		$written = array();
		foreach ( $meta as $key => $value ) {
			$key = (string) $key;
			if ( null !== $value && self::may_write_meta( $post_id, $post_type, $key, $before ) ) {
				update_post_meta( $post_id, $key, wp_slash( $value ) );
				$written[] = $key;
				continue;
			}
			if ( in_array( $key, $before, true ) ) {
				$written[] = $key; // Still ours: refused this time, not cleared.
			}
			$warnings[] = array(
				'code'  => 'field_ignored',
				'field' => 'meta.' . $key,
			);
		}

		// A field the main site no longer sends was cleared there.
		foreach ( array_diff( $before, array_map( 'strval', array_keys( $meta ) ) ) as $key ) {
			if ( self::may_write_meta( $post_id, $post_type, $key, $before ) ) {
				delete_post_meta( $post_id, $key );
			}
		}

		$written = array_values( array_unique( $written ) );
		sort( $written );
		if ( array() === $written ) {
			delete_post_meta( $post_id, self::FIELDS_WRITTEN_META );
		} else {
			update_post_meta( $post_id, self::FIELDS_WRITTEN_META, $written );
		}

		return $warnings;
	}

	/**
	 * Whether a custom field value may be stored under `$key` (R750): a field key, never a
	 * protected key, only when the acts-as user may edit that meta, and only a key registered
	 * for the post type, one EditorialOrbit wrote before, or one the post has no value for.
	 *
	 * @param int      $post_id   Post.
	 * @param string   $post_type Post type.
	 * @param string   $key       Meta key.
	 * @param string[] $ours      Keys EditorialOrbit wrote on this post.
	 */
	private static function may_write_meta( int $post_id, string $post_type, string $key, array $ours ): bool {
		if ( 1 !== preg_match( self::FIELD_KEY_PATTERN, $key ) || is_protected_meta( $key, 'post' ) ) {
			return false;
		}
		if ( get_current_user_id() > 0 && ! current_user_can( 'edit_post_meta', $post_id, $key ) ) {
			return false;
		}

		return registered_meta_key_exists( 'post', $key, $post_type )
			|| registered_meta_key_exists( 'post', $key, '' )
			|| in_array( $key, $ours, true )
			|| ! metadata_exists( 'post', $post_id, $key );
	}

	/**
	 * Values for Yoast or Rank Math.
	 *
	 * @param string               $plugin   Plugin.
	 * @param array<string, mixed> $seo      SEO block.
	 * @param int                  $og_image Sideloaded OG image ID.
	 * @return array<string, mixed>
	 */
	private static function plugin_values( string $plugin, array $seo, int $og_image ): array {
		$og      = is_array( $seo['og'] ?? null ) ? $seo['og'] : array();
		$image   = self::text( $og['image'] ?? null );
		$noindex = true === ( $seo['noindex'] ?? null );
		if ( $og_image > 0 ) {
			$local = wp_get_attachment_image_url( $og_image, 'full' );
			$image = is_string( $local ) && '' !== $local ? $local : $image;
		}

		$values = array(
			'title'          => self::text( $seo['title'] ?? null ),
			'description'    => self::text( $seo['description'] ?? null ),
			'focus_keyword'  => self::text( $seo['focus_keyword'] ?? null ),
			'canonical'      => self::text( $seo['canonical'] ?? null ),
			'og_title'       => self::text( $og['title'] ?? null ),
			'og_description' => self::text( $og['description'] ?? null ),
			'og_image'       => $image,
			'og_image_id'    => $og_image > 0 ? (string) $og_image : '',
		);

		if ( self::YOAST === $plugin ) {
			$values['twitter_image'] = $image;
			$values['twitter_id']    = $values['og_image_id'];
			$values['noindex']       = $noindex ? '1' : '';
		} else {
			$values['twitter_use_fb'] = '' !== $image ? 'on' : '';
			$values['noindex']        = $noindex ? array( 'noindex' ) : '';
		}

		return $values;
	}

	/**
	 * Values for EditorialOrbit's fallback keys.
	 *
	 * @param array<string, mixed> $seo      SEO block.
	 * @param int                  $og_image Sideloaded OG image ID.
	 * @return array<string, mixed>
	 */
	private static function eo_values( array $seo, int $og_image ): array {
		$og  = is_array( $seo['og'] ?? null ) ? $seo['og'] : array();
		$out = array(
			'title'         => self::text( $seo['title'] ?? null ),
			'description'   => self::text( $seo['description'] ?? null ),
			'focus_keyword' => self::text( $seo['focus_keyword'] ?? null ),
			'canonical'     => self::text( $seo['canonical'] ?? null ),
			'noindex'       => true === ( $seo['noindex'] ?? null ) ? '1' : '',
			'og'            => '',
		);

		$eo = array();
		foreach ( array( 'title', 'description', 'image', 'image_alt' ) as $key ) {
			if ( '' !== self::text( $og[ $key ] ?? null ) ) {
				$eo[ $key ] = self::text( $og[ $key ] );
			}
		}
		foreach ( array( 'image_width', 'image_height' ) as $key ) {
			if ( is_int( $og[ $key ] ?? null ) && $og[ $key ] > 0 ) {
				$eo[ $key ] = $og[ $key ];
			}
		}
		if ( $og_image > 0 ) {
			$eo['image_id'] = $og_image;
			$local          = wp_get_attachment_image_url( $og_image, 'full' );
			if ( is_string( $local ) && '' !== $local ) {
				$eo['image'] = $local;
			}
		}
		if ( array() !== $eo ) {
			$out['og'] = (string) wp_json_encode( $eo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		return $out;
	}

	/**
	 * Trimmed string or "".
	 *
	 * @param mixed $value Value.
	 */
	private static function text( mixed $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}
}
