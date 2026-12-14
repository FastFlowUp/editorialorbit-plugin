<?php
/**
 * Finds the attachments a post uses and records them (EO-LIB-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Usage;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Plugin;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Contexts: `featured`, `block` (image, file, video, audio, cover, media-text blocks and editor
 * image nodes), `gallery`, `classic` (`wp-image-{ID}`), `acf` (ACF image, file and gallery
 * fields), plus whatever `eorb_asset_usage_extractors` adds.
 *
 * Saving a post never indexes in the request: it queues `eorb_usage_index_post` (LIB rule 5).
 * `eorb_usage_scan_batch` indexes every existing post, 100 at a time, once (jobs.md).
 */
class UsageIndexer {

	public const JOB_POST   = 'eorb_usage_index_post';
	public const JOB_SCAN   = 'eorb_usage_scan_batch';
	public const MODULE     = 'library';
	public const SCAN_BATCH = 100;

	/**
	 * Option that records the finished scan.
	 */
	public const SCANNED_OPTION = 'eorb_library_usage_scanned';

	/**
	 * Blocks that hold one attachment, and the attribute that names it.
	 */
	private const BLOCK_IDS = array(
		'core/image'      => 'id',
		'core/file'       => 'id',
		'core/video'      => 'id',
		'core/audio'      => 'id',
		'core/cover'      => 'id',
		'core/media-text' => 'mediaId',
	);

	/**
	 * Posts queued in this request.
	 *
	 * @var array<int, true>
	 */
	private array $queued = array();

	/**
	 * Build it.
	 *
	 * @param UsageRepository $usage Usage rows.
	 * @param JobScheduler    $jobs  Jobs.
	 */
	public function __construct( private UsageRepository $usage, private JobScheduler $jobs ) {}

	/**
	 * Hook in.
	 */
	public function boot(): void {
		add_action( 'wp_after_insert_post', array( $this, 'queue_post' ), 20, 2 );
		add_action( 'deleted_post', array( $this, 'post_deleted' ) );
		add_action( self::JOB_POST, array( $this, 'run_post' ) );
		add_action( self::JOB_SCAN, array( $this, 'run_scan' ) );
	}

	/**
	 * Start the one-off scan of existing posts (Library first loads).
	 */
	public function start_scan(): void {
		if ( get_option( self::SCANNED_OPTION ) ) {
			return;
		}
		update_option( self::SCANNED_OPTION, 'running', false );
		$this->jobs->enqueue_async( self::JOB_SCAN, array( 'after_id' => 0 ), self::MODULE );
	}

	/**
	 * `wp_after_insert_post`: queue the post (never index in the request).
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post.
	 */
	public function queue_post( $post_id, $post ): void {
		if ( ! $post instanceof WP_Post || ! self::indexable( $post ) || isset( $this->queued[ $post->ID ] ) ) {
			return;
		}
		$this->queued[ $post->ID ] = true;
		$this->jobs->unschedule_matching( self::JOB_POST, array( 'post_id' => $post->ID ), self::MODULE );
		$this->jobs->schedule_single( time(), self::JOB_POST, array( 'post_id' => $post->ID ), self::MODULE, false );
	}

	/**
	 * `deleted_post`: drop the post's rows.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function post_deleted( $post_id ): void {
		if ( is_numeric( $post_id ) ) {
			$this->usage->delete_for_post( (int) $post_id );
		}
	}

	/**
	 * `eorb_usage_index_post`.
	 *
	 * @param mixed $payload `{post_id}`.
	 */
	public function run_post( $payload ): void {
		$post_id = is_array( $payload ) ? (int) ( $payload['post_id'] ?? 0 ) : 0;
		$this->index( $post_id );
	}

	/**
	 * `eorb_usage_scan_batch`: 100 posts, then chains itself.
	 *
	 * @param mixed $payload `{after_id}`.
	 */
	public function run_scan( $payload ): void {
		$after = is_array( $payload ) ? (int) ( $payload['after_id'] ?? 0 ) : 0;
		$ids   = $this->usage->posts_after( self::post_types(), $after, self::SCAN_BATCH );
		foreach ( $ids as $id ) {
			$this->index( $id );
		}

		if ( count( $ids ) < self::SCAN_BATCH ) {
			update_option( self::SCANNED_OPTION, 'done', false );
			return;
		}

		$this->jobs->enqueue_async( self::JOB_SCAN, array( 'after_id' => (int) end( $ids ) ), self::MODULE );
	}

	/**
	 * Rebuild one post's rows.
	 *
	 * @param int $post_id Post.
	 */
	public function index( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || ! self::indexable( $post ) ) {
			if ( $post_id > 0 ) {
				$this->usage->delete_for_post( $post_id );
			}
			return;
		}

		$this->usage->replace_for_post( $post->ID, $this->extract( $post ) );
	}

	/**
	 * Attachment ID => context for a post.
	 *
	 * @param WP_Post $post Post.
	 * @return array<int, string>
	 */
	public function extract( WP_Post $post ): array {
		$uses = array();
		$add  = static function ( int $id, string $context ) use ( &$uses ): void {
			if ( $id > 0 && ! isset( $uses[ $id ] ) ) {
				$uses[ $id ] = $context;
			}
		};

		$featured = (int) get_post_thumbnail_id( $post );
		$add( $featured, 'featured' );

		$this->walk_blocks( parse_blocks( $post->post_content ), $add );

		if ( preg_match_all( '/\bwp-image-(\d+)\b/', $post->post_content, $m ) ) {
			foreach ( $m[1] as $id ) {
				$add( (int) $id, 'classic' );
			}
		}

		foreach ( $this->editor_image_ids( $post->ID ) as $id ) {
			$add( $id, 'block' );
		}

		foreach ( self::acf_ids( $post->ID ) as $id ) {
			$add( $id, 'acf' );
		}

		/**
		 * Extra usage extractors: each callable gets the post and returns attachment ID => context.
		 *
		 * @param array<int, callable> $extractors Extractors.
		 */
		$extractors = apply_filters( 'eorb_asset_usage_extractors', array() );
		foreach ( is_array( $extractors ) ? $extractors : array() as $extractor ) { // @phpstan-ignore ternary.elseUnreachable
			if ( ! is_callable( $extractor ) ) {
				continue;
			}
			$found = $extractor( $post );
			foreach ( is_array( $found ) ? $found : array() as $id => $context ) {
				$add( (int) $id, is_string( $context ) && '' !== $context ? $context : 'block' );
			}
		}

		// Only real attachments.
		return array_filter( $uses, static fn( string $context, int $id ): bool => 'attachment' === get_post_type( $id ), ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * Post types whose posts are indexed: public types except attachments.
	 *
	 * @return list<string>
	 */
	public static function post_types(): array {
		$types = get_post_types( array( 'public' => true ), 'names' );

		return array_values( array_diff( array_map( 'strval', $types ), array( 'attachment' ) ) );
	}

	/**
	 * Whether a post is indexed.
	 *
	 * @param WP_Post $post Post.
	 */
	private static function indexable( WP_Post $post ): bool {
		return in_array( $post->post_type, self::post_types(), true ) && ! in_array( $post->post_status, array( 'auto-draft', 'inherit' ), true ) && ! wp_is_post_revision( $post );
	}

	/**
	 * Walk blocks and their inner blocks.
	 *
	 * @param array<mixed> $blocks Parsed blocks.
	 * @param callable     $add    `fn( int $id, string $context )`.
	 */
	private function walk_blocks( array $blocks, callable $add ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name  = (string) ( $block['blockName'] ?? '' );
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

			if ( 'core/gallery' === $name ) {
				foreach ( is_array( $attrs['ids'] ?? null ) ? $attrs['ids'] : array() as $id ) {
					$add( (int) $id, 'gallery' );
				}
				foreach ( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() as $inner ) {
					if ( is_array( $inner ) && isset( $inner['attrs']['id'] ) ) {
						$add( (int) $inner['attrs']['id'], 'gallery' );
					}
				}
			} elseif ( isset( self::BLOCK_IDS[ $name ] ) && isset( $attrs[ self::BLOCK_IDS[ $name ] ] ) ) {
				$add( (int) $attrs[ self::BLOCK_IDS[ $name ] ], 'block' );
			}

			if ( is_array( $block['innerBlocks'] ?? null ) ) {
				$this->walk_blocks( $block['innerBlocks'], $add );
			}
		}
	}

	/**
	 * Image node IDs in the EditorialOrbit editor's doc for a managed post (`eorb_contents`).
	 *
	 * @param int $post_id Post.
	 * @return list<int>
	 */
	private function editor_image_ids( int $post_id ): array {
		$container = Plugin::instance()->container();
		$tasks     = 'EditorialOrbit\\Modules\\Plan\\Tasks\\TaskRepository';
		$contents  = 'EditorialOrbit\\Modules\\Workflows\\Editor\\ContentRepository';
		$schema    = 'EditorialOrbit\\Modules\\Workflows\\Editor\\DocSchema';
		if ( ! $container->has( $tasks ) || ! $container->has( $contents ) || ! class_exists( $schema ) ) {
			return array();
		}

		$task = $container->get( $tasks )->find_by_post( $post_id );
		if ( null === $task ) {
			return array();
		}
		$content = $container->get( $contents )->find_by_task( (int) $task->id );
		if ( null === $content ) {
			return array();
		}

		$ids = array();
		$schema::walk(
			$content->doc,
			static function ( array $node ) use ( &$ids ): void {
				if ( 'image' === ( $node['type'] ?? '' ) && isset( $node['attrs']['id'] ) && is_numeric( $node['attrs']['id'] ) ) {
					$ids[] = (int) $node['attrs']['id'];
				}
			}
		);

		return $ids;
	}

	/**
	 * ACF image, file and gallery field values.
	 *
	 * @param int $post_id Post.
	 * @return list<int>
	 */
	private static function acf_ids( int $post_id ): array {
		if ( ! function_exists( 'get_field_objects' ) ) {
			return array();
		}

		$ids    = array();
		$fields = get_field_objects( $post_id, false );
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			if ( ! is_array( $field ) || ! in_array( $field['type'] ?? '', array( 'image', 'file', 'gallery' ), true ) ) {
				continue;
			}
			foreach ( (array) ( $field['value'] ?? array() ) as $value ) {
				if ( is_numeric( $value ) ) {
					$ids[] = (int) $value;
				} elseif ( is_array( $value ) && isset( $value['ID'] ) ) {
					$ids[] = (int) $value['ID'];
				}
			}
		}

		return $ids;
	}
}
