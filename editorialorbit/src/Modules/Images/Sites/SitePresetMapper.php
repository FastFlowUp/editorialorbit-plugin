<?php
/**
 * Image sizes per connected site (EO-IMG-016).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images\Sites;

use EditorialOrbit\Modules\Images\Delivery\PictureFilter;
use EditorialOrbit\Modules\Images\Presets\PresetRegistry;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * A connected site may use one of the main site's image sizes for its featured image and its
 * share image (`eorb_sites.settings.images = {featured_size, share_size}`, slugs or null for the
 * site's own sizes). On `eorb_publish_target_payload` the featured image and `seo.og.image` become
 * that size, cut around the focal point, with the size's versions when media mode is `link`.
 * While the Sites module is off nothing here runs and the choices are kept.
 */
final class SitePresetMapper {

	/**
	 * Content images whose version URLs are sent (the protocol allows 200).
	 */
	public const MAX_CONTENT_IMAGES = 200;

	/**
	 * `(): ?SiteRepository`.
	 *
	 * @var \Closure
	 */
	private \Closure $sites;

	/**
	 * Build the mapper.
	 *
	 * @param \Closure $sites `(): ?SiteRepository`, null when Sites is off.
	 */
	public function __construct( \Closure $sites ) {
		$this->sites = $sites;
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'eorb_publish_target_payload', array( $this, 'payload' ), 20, 2 );
		add_filter( 'eorb_img_preset_sites', array( $this, 'sites_using' ), 10, 2 );
	}

	/**
	 * A site's choices.
	 *
	 * @param Site $site Site.
	 * @return array{featured_size: string|null, share_size: string|null}
	 */
	public static function choices( Site $site ): array {
		$images = is_array( $site->settings['images'] ?? null ) ? $site->settings['images'] : array();
		$pick   = static fn( $value ): ?string => is_string( $value ) && 1 === preg_match( '/^[a-z0-9-]{2,40}$/', $value ) ? $value : null;

		return array(
			'featured_size' => $pick( $images['featured_size'] ?? null ),
			'share_size'    => $pick( $images['share_size'] ?? null ),
		);
	}

	/**
	 * `eorb_img_preset_sites`: names of connected sites that use a size.
	 *
	 * @param mixed $names Earlier names.
	 * @param mixed $slug  Size slug.
	 * @return mixed
	 */
	public function sites_using( $names, $slug ) {
		$repository = $this->repository();
		if ( null === $repository || ! is_array( $names ) || ! is_string( $slug ) ) {
			return $names;
		}
		foreach ( $repository->connected() as $site ) {
			if ( in_array( $slug, self::choices( $site ), true ) ) {
				$names[] = $site->label();
			}
		}

		return $names;
	}

	/**
	 * Connected sites by the image sizes they use (featured or share), for the featured image's
	 * crop previews (EO-WF-040): slug => `[{id, name, icon_url}]`. With `$site_id`, only that
	 * site; an unknown or unconnected site gives an empty map.
	 *
	 * @param int|null $site_id Only this site.
	 * @return array<string, list<array{id: int, name: string, icon_url: string|null}>>
	 */
	public function sites_by_size( ?int $site_id = null ): array {
		$repository = $this->repository();
		if ( null === $repository ) {
			return array();
		}
		$out = array();
		foreach ( $repository->connected() as $site ) {
			if ( null !== $site_id && $site->id !== $site_id ) {
				continue;
			}
			foreach ( array_unique( array_filter( self::choices( $site ) ) ) as $slug ) {
				$out[ (string) $slug ][] = array(
					'id'       => $site->id,
					'name'     => $site->label(),
					'icon_url' => $site->icon_url,
				);
			}
		}

		return $out;
	}

	/**
	 * `eorb_publish_target_payload`.
	 *
	 * @param mixed $payload Payload.
	 * @param mixed $target  Publish target.
	 * @return mixed
	 */
	public function payload( $payload, $target ) {
		$repository = $this->repository();
		if ( null === $repository || ! is_array( $payload ) || ! is_object( $target ) || ! isset( $target->site_id ) ) {
			return $payload;
		}
		$site = $repository->find( (int) $target->site_id );
		if ( null === $site ) {
			return $payload;
		}
		$choices = self::choices( $site );

		$featured = $payload['featured_image'] ?? null;
		if ( is_array( $featured ) && isset( $featured['master_attachment_id'] ) ) {
			$id   = (int) $featured['master_attachment_id'];
			$link = 'link' === ( $featured['mode'] ?? '' );
			if ( null !== $choices['featured_size'] ) {
				$size = self::size( $id, $choices['featured_size'] );
				if ( null !== $size ) {
					$featured['url']    = $size['url'];
					$featured['width']  = $size['width'];
					$featured['height'] = $size['height'];
					$featured['size']   = PresetRegistry::PREFIX . $choices['featured_size'];
					if ( $link ) {
						$featured['sources'] = self::source_list( $size['sources'] );
					}
				}
			} elseif ( $link ) {
				$featured['sources'] = self::source_list( self::sources_of_url( $id, (string) ( $featured['url'] ?? '' ) ) );
			}
			$payload['featured_image'] = $featured;

			if ( null !== $choices['share_size'] && isset( $payload['seo']['og'] ) && is_array( $payload['seo']['og'] ) ) {
				$share = self::size( $id, $choices['share_size'] );
				if ( null !== $share ) {
					$payload['seo']['og']['image']        = $share['url'];
					$payload['seo']['og']['image_width']  = $share['width'];
					$payload['seo']['og']['image_height'] = $share['height'];
				}
			}
		}

		// Images in the content keep the main site's addresses in `link` mode, so the site gets
		// their version URLs too and prints the same `<picture>` (EO-IMG-007).
		if ( 'link' === ( $payload['media_mode'] ?? '' ) && is_string( $payload['content_html'] ?? null ) ) {
			$content = self::content_sources( $payload['content_html'] );
			if ( array() !== $content ) {
				$payload['content_sources'] = $content;
			}
		}

		return $payload;
	}

	/**
	 * Version URLs of every image in content HTML that has versions: `[{url, sources: [{mime,
	 * url}]}]`, keyed by the `<img>` `src` exactly as the HTML has it (at most 200 images).
	 *
	 * @param string $html Content HTML.
	 * @return list<array{url: string, sources: list<array{mime: string, url: string}>}>
	 */
	public static function content_sources( string $html ): array {
		if ( ! str_contains( $html, '<img' ) || ! preg_match_all( '/<img\b[^>]*>/i', $html, $tags ) ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( $tags[0] as $img ) {
			$src = PictureFilter::attribute( $img, 'src' );
			if ( null === $src || '' === $src || isset( $seen[ $src ] ) || count( $out ) >= self::MAX_CONTENT_IMAGES ) {
				continue;
			}
			$seen[ $src ] = true;
			$id           = 1 === preg_match( '/wp-image-(\d+)/', $img, $match ) ? (int) $match[1] : attachment_url_to_postid( html_entity_decode( $src ) );
			if ( $id <= 0 || 'attachment' !== get_post_type( $id ) ) {
				continue;
			}
			$sources = self::source_list( self::sources_of_url( $id, html_entity_decode( $src ) ) );
			if ( array() !== $sources ) {
				$out[] = array(
					'url'     => html_entity_decode( $src ),
					'sources' => $sources,
				);
			}
		}

		return $out;
	}

	/**
	 * `{mime: url}` as the protocol's list `[{mime, url}]`, best format first.
	 *
	 * @param array<string, string> $sources Version URLs by MIME.
	 * @return list<array{mime: string, url: string}>
	 */
	private static function source_list( array $sources ): array {
		$out = array();
		foreach ( array( 'image/avif', 'image/webp', 'image/jpeg' ) as $mime ) {
			if ( isset( $sources[ $mime ] ) && '' !== $sources[ $mime ] ) {
				$out[] = array(
					'mime' => $mime,
					'url'  => $sources[ $mime ],
				);
			}
		}

		return $out;
	}

	/**
	 * One `eorb-*` size of an image: URL, dimensions and version URLs.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $slug          Size slug.
	 * @return array{url: string, width: int, height: int, sources: array<string, string>}|null
	 */
	public static function size( int $attachment_id, string $slug ): ?array {
		$found = image_get_intermediate_size( $attachment_id, PresetRegistry::PREFIX . $slug );
		if ( ! is_array( $found ) || empty( $found['url'] ) ) {
			return null;
		}

		return array(
			'url'     => (string) $found['url'],
			'width'   => (int) $found['width'],
			'height'  => (int) $found['height'],
			'sources' => self::sources_of_url( $attachment_id, (string) $found['url'] ),
		);
	}

	/**
	 * Version URLs (`{mime: url}`) of the file an URL points at.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $url           File URL.
	 * @return array<string, string>
	 */
	private static function sources_of_url( int $attachment_id, string $url ): array {
		if ( '' === $url ) {
			return array();
		}
		$versions = PictureFilter::versions_for_tag( '<img src="' . esc_attr( $url ) . '">', $attachment_id );
		$out      = array();
		foreach ( $versions as $mime => $version ) {
			$first = reset( $version['map'] );
			if ( is_string( $first ) ) {
				$out[ $mime ] = $first;
			}
		}

		return $out;
	}

	/**
	 * The site repository while Sites is on.
	 */
	private function repository(): ?SiteRepository {
		try {
			$repository = ( $this->sites )();
		} catch ( Throwable $error ) {
			return null;
		}

		return $repository instanceof SiteRepository ? $repository : null;
	}
}
