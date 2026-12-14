<?php
/**
 * Duplicate detection by sha256, merging and the upload decision (EO-LIB-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Duplicates;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Library\Usage\UsageRepository;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON.

/**
 * Hashes run in the background (`eorb_asset_hash` after each upload, `eorb_hash_assets_batch`
 * 50 at a time for older media), never in the upload request (LIB rule 5).
 */
class DuplicateService {

	public const JOB_ONE   = 'eorb_asset_hash';
	public const JOB_BATCH = 'eorb_hash_assets_batch';
	public const MODULE    = 'library';
	public const BATCH     = 50;

	/**
	 * Option that records the finished back-fill.
	 */
	public const HASHED_OPTION = 'eorb_library_hash_backfill';

	/**
	 * Build it.
	 *
	 * @param AssetMetaRepository $assets   Asset meta.
	 * @param UsageRepository     $usage    Usage.
	 * @param JobScheduler        $jobs     Jobs.
	 * @param ActivityLogger|null $activity Activity log.
	 */
	public function __construct( private AssetMetaRepository $assets, private UsageRepository $usage, private JobScheduler $jobs, private ?ActivityLogger $activity = null ) {}

	/**
	 * Hook in.
	 */
	public function boot(): void {
		add_action( 'add_attachment', array( $this, 'queue' ), 20 );
		add_action( self::JOB_ONE, array( $this, 'run_one' ) );
		add_action( self::JOB_BATCH, array( $this, 'run_batch' ) );
	}

	/**
	 * Start the back-fill of older media once.
	 */
	public function start_backfill(): void {
		if ( get_option( self::HASHED_OPTION ) ) {
			return;
		}
		update_option( self::HASHED_OPTION, 'running', false );
		$this->jobs->enqueue_async( self::JOB_BATCH, array( 'after_id' => 0 ), self::MODULE );
	}

	/**
	 * `add_attachment`: queue the hash.
	 *
	 * @param mixed $attachment_id Attachment.
	 */
	public function queue( $attachment_id ): void {
		if ( is_numeric( $attachment_id ) ) {
			$this->jobs->schedule_single( time(), self::JOB_ONE, array( 'attachment_id' => (int) $attachment_id ), self::MODULE, false );
		}
	}

	/**
	 * `eorb_asset_hash`.
	 *
	 * @param mixed $payload `{attachment_id}`.
	 */
	public function run_one( $payload ): void {
		$id = is_array( $payload ) ? (int) ( $payload['attachment_id'] ?? 0 ) : 0;
		if ( $id > 0 ) {
			$this->hash( $id, true );
		}
	}

	/**
	 * `eorb_hash_assets_batch`: 50 attachments without a hash, then chain.
	 *
	 * @param mixed $payload `{after_id}`.
	 */
	public function run_batch( $payload ): void {
		$after = is_array( $payload ) ? (int) ( $payload['after_id'] ?? 0 ) : 0;
		$ids   = $this->assets->unhashed_after( $after, self::BATCH );
		foreach ( $ids as $id ) {
			$this->hash( $id, false );
		}

		if ( count( $ids ) < self::BATCH ) {
			update_option( self::HASHED_OPTION, 'done', false );
			return;
		}
		$this->jobs->enqueue_async( self::JOB_BATCH, array( 'after_id' => (int) end( $ids ) ), self::MODULE );
	}

	/**
	 * Hash one attachment's original file; skip when the hash is current.
	 *
	 * @param int  $attachment_id Attachment.
	 * @param bool $detect        Whether to announce duplicates (new uploads).
	 * @return string|null The hash.
	 */
	public function hash( int $attachment_id, bool $detect ): ?string {
		$path = self::original_path( $attachment_id );
		if ( null === $path ) {
			return null;
		}

		$row = $this->assets->find( $attachment_id );
		if ( null !== $row && null !== $row['sha256'] && null !== $row['hashed_at'] && (int) filemtime( $path ) <= (int) strtotime( (string) $row['hashed_at'] . ' UTC' ) ) {
			return (string) $row['sha256'];
		}

		$sha256 = hash_file( 'sha256', $path );
		if ( false === $sha256 ) {
			return null;
		}
		$this->assets->upsert(
			$attachment_id,
			array(
				'sha256'    => $sha256,
				'hashed_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		/**
		 * Fires after an attachment's sha256 is stored (EO-LIB-006).
		 *
		 * @param int    $attachment_id Attachment.
		 * @param string $sha256        Hash.
		 */
		do_action( 'eorb_asset_hashed', $attachment_id, $sha256 );

		if ( $detect ) {
			$existing = $this->assets->with_hash( $sha256, $attachment_id );
			if ( array() !== $existing ) {
				/**
				 * Fires when a new upload matches existing files (EO-LIB-006).
				 *
				 * @param int   $new_id       New attachment.
				 * @param int[] $existing_ids Matching attachments.
				 */
				do_action( 'eorb_duplicate_detected', $attachment_id, $existing );
			}
		}

		return $sha256;
	}

	/**
	 * Groups for the Duplicates tab.
	 *
	 * @param int $page     Page.
	 * @param int $per_page Groups per page.
	 * @return array{groups: list<array{sha256: string, attachments: list<array<string, mixed>>}>, total: int}
	 */
	public function groups( int $page, int $per_page ): array {
		$found  = $this->assets->duplicate_groups( $page, $per_page );
		$meta   = $this->assets->find_many( array_merge( ...array_values( array() === $found['groups'] ? array( array() ) : $found['groups'] ) ) );
		$groups = array();
		foreach ( $found['groups'] as $sha256 => $ids ) {
			$groups[] = array(
				'sha256'      => $sha256,
				'attachments' => array_map(
					static function ( int $id ) use ( $meta ): array {
						$thumb = wp_attachment_is_image( $id ) ? wp_get_attachment_image_url( $id, 'thumbnail' ) : wp_mime_type_icon( $id );
						return array(
							'id'          => $id,
							'title'       => (string) get_the_title( $id ),
							'file'        => wp_basename( (string) get_attached_file( $id, true ) ),
							'thumb'       => is_string( $thumb ) ? $thumb : '',
							'uploaded_at' => (string) get_post_time( 'c', true, $id ),
							'usage_count' => (int) ( $meta[ $id ]['usage_count'] ?? 0 ),
							'can_delete'  => current_user_can( 'delete_post', $id ),
						);
					},
					$ids
				),
			);
		}

		return array(
			'groups' => $groups,
			'total'  => $found['total'],
		);
	}

	/**
	 * Merge a group into one file: repoint posts, trash the others. All or nothing.
	 *
	 * @param string $sha256  Group hash.
	 * @param int    $keep_id Attachment to keep.
	 * @return array{kept: int, trashed: list<int>, repointed_posts: int}
	 * @throws RestError `400` for a bad group or keep ID; `403` when a file can't be deleted.
	 */
	public function merge( string $sha256, int $keep_id ): array {
		$ids = $this->assets->with_hash( $sha256 );
		if ( count( $ids ) < 2 || ! in_array( $keep_id, $ids, true ) ) {
			throw new RestError( 'rest_invalid_param', __( 'Choose a file from this group to keep.', 'editorialorbit' ), 400, array( 'params' => array( 'keep_id' => __( 'Choose a file from this group to keep.', 'editorialorbit' ) ) ) );
		}

		$others = array_values( array_diff( $ids, array( $keep_id ) ) );
		foreach ( $others as $id ) {
			if ( ! current_user_can( 'delete_post', $id ) ) {
				throw new RestError( 'rest_forbidden', __( 'You can\'t delete every file in this group, so nothing was merged.', 'editorialorbit' ), 403 );
			}
		}

		$posts = array();
		foreach ( $others as $id ) {
			foreach ( $this->usage->posts_using( $id ) as $use ) {
				$posts[ $use['post_id'] ] = true;
			}
			foreach ( self::posts_with_thumbnail( $id ) as $post_id ) {
				$posts[ $post_id ] = true;
			}
		}

		$repointed = 0;
		foreach ( array_keys( $posts ) as $post_id ) {
			if ( $this->repoint_post( (int) $post_id, $others, $keep_id ) ) {
				++$repointed;
			}
		}
		$this->usage->repoint( $others, $keep_id );

		foreach ( $others as $id ) {
			wp_trash_post( $id );
		}

		$this->activity?->log(
			'asset.merged',
			'attachment',
			$keep_id,
			array(
				'meta' => array(
					'trashed'         => $others,
					'repointed_posts' => $repointed,
				),
			)
		);

		return array(
			'kept'            => $keep_id,
			'trashed'         => $others,
			'repointed_posts' => $repointed,
		);
	}

	/**
	 * The upload decision: "Use existing" deletes the new upload, "Keep both" keeps it.
	 *
	 * @param int    $new_id      New attachment.
	 * @param int    $existing_id Existing attachment.
	 * @param string $action      `use_existing` or `keep_both`.
	 * @return array{use_id: int}
	 * @throws RestError `400` / `403`.
	 */
	public function resolve_upload( int $new_id, int $existing_id, string $action ): array {
		if ( 'attachment' !== get_post_type( $new_id ) || 'attachment' !== get_post_type( $existing_id ) || $new_id === $existing_id ) {
			throw new RestError( 'rest_invalid_param', __( 'These files can\'t be compared.', 'editorialorbit' ), 400, array( 'params' => array( 'new_id' => __( 'These files can\'t be compared.', 'editorialorbit' ) ) ) );
		}

		if ( 'keep_both' === $action ) {
			return array( 'use_id' => $new_id );
		}

		if ( ! current_user_can( 'delete_post', $new_id ) ) {
			throw new RestError( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), 403 );
		}
		wp_delete_attachment( $new_id, true );

		return array( 'use_id' => $existing_id );
	}

	/**
	 * Repoint one post from some attachments to the kept one.
	 *
	 * @param int             $post_id Post.
	 * @param array<int, int> $from    Attachments merged away.
	 * @param int             $to      Kept attachment.
	 */
	private function repoint_post( int $post_id, array $from, int $to ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		$changed = false;
		if ( in_array( (int) get_post_thumbnail_id( $post ), $from, true ) ) {
			set_post_thumbnail( $post, $to );
			$changed = true;
		}

		$content = self::repoint_content( $post->post_content, $from, $to );
		if ( $content !== $post->post_content ) {
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => wp_slash( $content ),
				)
			);
			$changed = true;
		}

		return $changed;
	}

	/**
	 * Repoint block attributes, `wp-image-{ID}` classes and file URLs in HTML.
	 *
	 * @param string          $content Post content.
	 * @param array<int, int> $from    Old attachments.
	 * @param int             $to      Kept attachment.
	 */
	public static function repoint_content( string $content, array $from, int $to ): string {
		$content = (string) preg_replace_callback(
			'/<!-- wp:([a-z0-9\/-]+) (\{.*?\}) (\/)?-->/s',
			static function ( array $m ) use ( $from, $to ): string {
				$attrs = json_decode( $m[2], true );
				if ( ! is_array( $attrs ) ) {
					return $m[0];
				}
				foreach ( array( 'id', 'mediaId' ) as $key ) {
					if ( isset( $attrs[ $key ] ) && in_array( (int) $attrs[ $key ], $from, true ) ) {
						$attrs[ $key ] = $to;
					}
				}
				if ( isset( $attrs['ids'] ) && is_array( $attrs['ids'] ) ) {
					$attrs['ids'] = array_values( array_unique( array_map( static fn( $id ): int => in_array( (int) $id, $from, true ) ? $to : (int) $id, $attrs['ids'] ) ) );
				}
				return '<!-- wp:' . $m[1] . ' ' . serialize_block_attributes( $attrs ) . ' ' . ( $m[3] ?? '' ) . '-->';
			},
			$content
		);

		foreach ( $from as $id ) {
			$content = (string) preg_replace( '/\bwp-image-' . $id . '\b/', 'wp-image-' . $to, $content );
			foreach ( self::size_urls( $id ) as $size => $url ) {
				$target  = self::size_urls( $to )[ $size ] ?? (string) wp_get_attachment_url( $to );
				$content = str_replace( $url, $target, $content );
			}
		}

		return $content;
	}

	/**
	 * Size name => URL for an attachment (`full` included), longest URL first.
	 *
	 * @param int $id Attachment.
	 * @return array<string, string>
	 */
	private static function size_urls( int $id ): array {
		$urls = array( 'full' => (string) wp_get_attachment_url( $id ) );
		$meta = wp_get_attachment_metadata( $id );
		if ( is_array( $meta ) && is_array( $meta['sizes'] ?? null ) ) { // @phpstan-ignore nullCoalesce.offset
			$base = trailingslashit( dirname( $urls['full'] ) );
			foreach ( $meta['sizes'] as $size => $data ) {
				if ( is_array( $data ) && isset( $data['file'] ) ) {
					$urls[ (string) $size ] = $base . $data['file'];
				}
			}
		}
		uasort( $urls, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		return array_filter( $urls, static fn( string $url ): bool => '' !== $url );
	}

	/**
	 * Posts whose featured image is an attachment.
	 *
	 * @param int $id Attachment.
	 * @return list<int>
	 */
	private static function posts_with_thumbnail( int $id ): array {
		$posts = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded scan batch.
				'meta_key'       => '_thumbnail_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- merge only.
				'meta_value'     => (string) $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- merge only.
			)
		);

		return array_map( 'intval', $posts );
	}

	/**
	 * The original file path of an attachment, when it exists locally.
	 *
	 * @param int $attachment_id Attachment.
	 */
	public static function original_path( int $attachment_id ): ?string {
		$path = function_exists( 'wp_get_original_image_path' ) ? wp_get_original_image_path( $attachment_id ) : false;
		if ( ! is_string( $path ) || ! is_file( $path ) ) {
			$path = get_attached_file( $attachment_id, true );
		}

		return is_string( $path ) && is_file( $path ) ? $path : null;
	}
}
// phpcs:enable
