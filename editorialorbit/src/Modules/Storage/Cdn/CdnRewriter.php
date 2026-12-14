<?php
/**
 * Serve offloaded media from the CDN or the bucket, at output time only (providers.md §2.7,
 * EO-STO-007, STO rule 4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\Cdn;

use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Storage\S3\SigV4Signer;
use EditorialOrbit\Modules\Storage\StorageService;
use EditorialOrbit\Providers\Contracts\CdnRewrite;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/**
 * Id `cdn_host` when a CDN URL is set, `bucket` otherwise. Post content in the database is
 * never edited: attachment URLs, `srcset`, image blocks and content HTML are rewritten as they
 * are output, so turning the module off brings back local URLs. Attachments not offloaded keep
 * their local URL.
 *
 * @phpstan-type AssetRow array<string, string|int|null>
 */
class CdnRewriter implements CdnRewrite {

	/**
	 * Extensions an image and its versions can have.
	 */
	private const IMAGE_EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'webp', 'avif', 'gif', 'heic', 'heif' );

	/**
	 * Rows read this request, by attachment ID (false = not offloaded).
	 *
	 * @var array<int, AssetRow|false>
	 */
	private array $rows = array();

	/**
	 * Attachment IDs by their `_wp_attached_file`, this request.
	 *
	 * @var array<string, int>
	 */
	private array $by_file = array();

	/**
	 * Build it.
	 *
	 * @param StorageService      $storage Settings.
	 * @param AssetMetaRepository $assets  Asset meta.
	 */
	public function __construct( private StorageService $storage, private AssetMetaRepository $assets ) {}

	/**
	 * Hook the output filters.
	 */
	public function boot(): void {
		add_filter( 'wp_get_attachment_url', array( $this, 'attachment_url' ), 99, 2 );
		add_filter( 'wp_calculate_image_srcset', array( $this, 'srcset' ), 99, 5 );
		add_filter( 'the_content', array( $this, 'filter_html' ), 100 );
		add_filter( 'render_block', array( $this, 'render_block' ), 99, 2 );
	}

	/**
	 * `cdn_host` or `bucket`.
	 */
	public function id(): string {
		return '' === $this->cdn_base() ? 'bucket' : 'cdn_host';
	}

	/**
	 * Whether rewriting runs (not while WP Offload Media is active).
	 */
	public function is_active(): bool {
		return $this->storage->rewrite_active();
	}

	/**
	 * Visitor URL of an object.
	 *
	 * @param string $object_key Key.
	 */
	public function url_for( string $object_key ): string {
		$cdn = $this->cdn_base();
		if ( '' !== $cdn ) {
			return $cdn . '/' . SigV4Signer::encode_key( $object_key );
		}

		return $this->storage->provider()->public_url( $object_key );
	}

	/**
	 * URL of an object in a given row's bucket.
	 *
	 * @param array  $row Row.
	 * @param string $key Key.
	 * @phpstan-param AssetRow $row
	 */
	private function url_for_row( array $row, string $key ): string {
		$cdn = $this->cdn_base();
		if ( '' !== $cdn ) {
			return $cdn . '/' . SigV4Signer::encode_key( $key );
		}
		$bucket = null === $row['bucket'] ? null : (string) $row['bucket'];

		return $this->storage->provider( $this->storage->config( array(), $bucket ) )->public_url( $key );
	}

	/**
	 * `wp_get_attachment_url`.
	 *
	 * @param mixed $url           URL.
	 * @param mixed $attachment_id Attachment.
	 * @return mixed
	 */
	public function attachment_url( $url, $attachment_id ) {
		if ( ! is_string( $url ) || ! is_numeric( $attachment_id ) || ! $this->is_active() ) {
			return $url;
		}
		$row = $this->row( (int) $attachment_id );
		if ( false === $row || null === $row['object_key'] ) {
			return $url;
		}

		/**
		 * The URL visitors get for an offloaded attachment (EO-STO-007).
		 *
		 * @param string $url           URL.
		 * @param int    $attachment_id Attachment.
		 * @param string $object_key    Object key.
		 */
		return (string) apply_filters( 'eorb_cdn_url', $this->url_for_row( $row, (string) $row['object_key'] ), (int) $attachment_id, (string) $row['object_key'] );
	}

	/**
	 * `wp_calculate_image_srcset`: rewrite each source.
	 *
	 * @param mixed $sources       Sources.
	 * @param mixed $size_array    Size.
	 * @param mixed $image_src     Src.
	 * @param mixed $image_meta    Meta.
	 * @param mixed $attachment_id Attachment.
	 * @return mixed
	 */
	public function srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		unset( $size_array, $image_src, $image_meta );
		if ( ! is_array( $sources ) || ! is_numeric( $attachment_id ) || ! $this->is_active() ) {
			return $sources;
		}
		foreach ( $sources as $width => $source ) {
			if ( is_array( $source ) && isset( $source['url'] ) && is_string( $source['url'] ) ) {
				$sources[ $width ]['url'] = $this->rewrite_url( $source['url'], (int) $attachment_id );
			}
		}

		return $sources;
	}

	/**
	 * `render_block` for media blocks.
	 *
	 * @param mixed $content Block HTML.
	 * @param mixed $block   Block.
	 * @return mixed
	 */
	public function render_block( $content, $block ) {
		$name = is_array( $block ) ? (string) ( $block['blockName'] ?? '' ) : '';
		if ( ! is_string( $content ) || ! in_array( $name, array( 'core/image', 'core/cover', 'core/gallery', 'core/media-text', 'core/file', 'core/video', 'core/audio' ), true ) ) {
			return $content;
		}

		return $this->rewrite_html( $content );
	}

	/**
	 * `the_content` (priority 100).
	 *
	 * @param mixed $html HTML.
	 * @return mixed
	 */
	public function filter_html( $html ) {
		return is_string( $html ) ? $this->rewrite_html( $html ) : $html;
	}

	/**
	 * Rewrite upload URLs of offloaded attachments in `src`, `srcset`, `href`, `poster`.
	 *
	 * @param string $html HTML.
	 */
	public function rewrite_html( string $html ): string {
		if ( '' === $html || ! $this->is_active() || ! class_exists( WP_HTML_Tag_Processor::class ) ) {
			return $html;
		}
		$base = self::uploads_base();
		if ( ! str_contains( $html, $base ) ) {
			return $html;
		}

		$this->prime( $html, $base );
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			foreach ( array( 'src', 'href', 'poster' ) as $attribute ) {
				$value = $tags->get_attribute( $attribute );
				if ( is_string( $value ) && str_starts_with( $value, $base ) ) {
					$tags->set_attribute( $attribute, $this->rewrite_url( $value ) );
				}
			}
			$srcset = $tags->get_attribute( 'srcset' );
			if ( is_string( $srcset ) && str_contains( $srcset, $base ) ) {
				$parts = array();
				foreach ( explode( ',', $srcset ) as $candidate ) {
					$bits    = preg_split( '/\s+/', trim( $candidate ), 2 );
					$url     = is_array( $bits ) ? (string) $bits[0] : '';
					$parts[] = trim( $this->rewrite_url( $url ) . ( isset( $bits[1] ) ? ' ' . $bits[1] : '' ) );
				}
				$tags->set_attribute( 'srcset', implode( ', ', $parts ) );
			}
		}

		return $tags->get_updated_html();
	}

	/**
	 * Rewrite one local upload URL when its attachment is offloaded.
	 *
	 * @param string   $url           URL.
	 * @param int|null $attachment_id Attachment, when known.
	 */
	public function rewrite_url( string $url, ?int $attachment_id = null ): string {
		$base = self::uploads_base();
		if ( ! str_starts_with( $url, $base ) ) {
			return $url;
		}
		$relative = ltrim( (string) substr( strtok( $url, '?#' ) ?: $url, strlen( $base ) ), '/' ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- strtok returns false only for an empty string.
		$id       = $attachment_id ?? $this->id_for_file( $relative );
		if ( null === $id ) {
			return $url;
		}
		$row = $this->row( $id );
		if ( false === $row || null === $row['object_key'] ) {
			return $url;
		}

		$attached = (string) get_post_meta( $id, '_wp_attached_file', true );
		$prefix   = substr( (string) $row['object_key'], 0, max( 0, strlen( (string) $row['object_key'] ) - strlen( $attached ) ) );

		/** This filter is documented in attachment_url(). */
		return (string) apply_filters( 'eorb_cdn_url', $this->url_for_row( $row, $prefix . rawurldecode( $relative ) ), $id, (string) $row['object_key'] );
	}

	/**
	 * Load rows for every attachment an HTML string mentions (one query each way).
	 *
	 * @param string $html HTML.
	 * @param string $base Uploads base URL.
	 */
	private function prime( string $html, string $base ): void {
		if ( ! preg_match_all( '~' . preg_quote( $base, '~' ) . '/([^"\'\s?#,]+)~', $html, $m ) ) {
			return;
		}
		$files = array();
		foreach ( $m[1] as $relative ) {
			$files[] = self::original_file( rawurldecode( $relative ) );
		}
		$files = array_values( array_diff( array_unique( $files ), array_keys( $this->by_file ) ) );
		if ( array() === $files ) {
			return;
		}
		$this->look_up( $files );
		$ids = array_values( array_filter( $this->by_file ) );
		foreach ( $this->assets->find_many( array_values( array_diff( $ids, array_keys( $this->rows ) ) ) ) as $id => $row ) {
			$this->rows[ $id ] = 'offloaded' === $row['offload_state'] ? $row : false;
		}
	}

	/**
	 * The attachment of an uploads-relative path (sizes map to their original).
	 *
	 * @param string $relative Relative path.
	 */
	private function id_for_file( string $relative ): ?int {
		$file = self::original_file( rawurldecode( $relative ) );
		if ( ! array_key_exists( $file, $this->by_file ) ) {
			$this->look_up( array( $file ) );
		}

		return $this->by_file[ $file ] > 0 ? $this->by_file[ $file ] : null;
	}

	/**
	 * Find the attachments of files in one query. A WebP, AVIF or JPEG version of an image
	 * (`photo-300x200.webp` next to `photo.jpg`, EO-IMG-009) belongs to the attachment with the
	 * same name and another image extension.
	 *
	 * @param array $files Relative paths without size suffixes.
	 * @phpstan-param list<string> $files
	 */
	private function look_up( array $files ): void {
		$wanted = array();
		foreach ( $files as $file ) {
			$wanted[ $file ] = array( $file );
			$ext             = strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
			if ( in_array( $ext, self::IMAGE_EXTENSIONS, true ) ) {
				$stem = substr( $file, 0, - strlen( $ext ) - 1 );
				foreach ( self::IMAGE_EXTENSIONS as $other ) {
					if ( $other !== $ext ) {
						$wanted[ $file ][] = $stem . '.' . $other;
					}
					// Big images are attached as `photo-scaled.jpg` (`big_image_size_threshold`).
					$wanted[ $file ][] = $stem . '-scaled.' . $other;
				}
			}
		}
		$found = $this->assets->ids_by_attached_files( array_values( array_unique( array_merge( ...array_values( $wanted ) ) ) ) );
		foreach ( $wanted as $file => $candidates ) {
			$this->by_file[ $file ] = 0;
			foreach ( $candidates as $candidate ) {
				if ( isset( $found[ $candidate ] ) ) {
					$this->by_file[ $file ] = (int) $found[ $candidate ];
					break;
				}
			}
		}
	}

	/**
	 * Strip a `-{w}x{h}` size suffix and `-scaled`.
	 *
	 * @param string $relative Relative path.
	 */
	private static function original_file( string $relative ): string {
		return (string) preg_replace( '/-(\d+x\d+|scaled)(?=\.[a-z0-9]+$)/i', '', $relative );
	}

	/**
	 * The row of an offloaded attachment, or false.
	 *
	 * @param int $id Attachment.
	 * @return AssetRow|false
	 */
	private function row( int $id ) {
		if ( ! array_key_exists( $id, $this->rows ) ) {
			$row               = $this->assets->find( $id );
			$this->rows[ $id ] = null !== $row && 'offloaded' === $row['offload_state'] ? $row : false;
		}

		return $this->rows[ $id ];
	}

	/**
	 * Forget cached rows (after an offload in the same request, tests).
	 */
	public function flush(): void {
		$this->rows    = array();
		$this->by_file = array();
	}

	/**
	 * CDN base URL without the trailing slash.
	 */
	private function cdn_base(): string {
		return rtrim( (string) $this->storage->setting( 'cdn_url' ), '/' );
	}

	/**
	 * The uploads base URL.
	 */
	private static function uploads_base(): string {
		$uploads = wp_upload_dir( null, false );

		return rtrim( (string) $uploads['baseurl'], '/' );
	}
}
