<?php
/**
 * Preview copies on a connected site (connector-protocol.md §7, R38, EO-HUB-003, EO-HUB-018).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Previews;

use Closure;
use EditorialOrbit\ConnectorCore\ContentHash;
use EditorialOrbit\ConnectorCore\Receive\MediaSideloader;
use EditorialOrbit\ConnectorCore\Receive\PublicationReceiver;
use EditorialOrbit\ConnectorCore\Site\Context;
use EditorialOrbit\ConnectorCore\Site\Log;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * One copy per task per site: a real post with status `eorb-preview`, the payload's post type,
 * author, terms, featured image and fields, found again by `_eorb_preview_task_key`
 * (`{master_id}:{task_id}`) and updated in place. Its slug is `eorb-preview-{hash}` so it never
 * takes the real post's address. `_eorb_preview_of_task` holds `{master_id, task_id,
 * content_hash, last_previewed_at}`. `delete()` removes the copy, its revisions and its
 * preview-only media for good; `sweep()` (daily job `eorb_preview_sweep`) deletes copies not
 * refreshed for 48 hours, in case the main site is gone.
 */
final class PreviewCopies {

	public const STATUS = 'eorb-preview';

	public const META_OF_TASK = '_eorb_preview_of_task';
	public const META_KEY     = '_eorb_preview_task_key';

	public const SWEEP_AGE = 172800;

	/**
	 * Query var that lets our own queries see copies.
	 */
	public const INTERNAL_QUERY = 'eorb_preview_internal';

	/**
	 * Receiver (writes the fields).
	 *
	 * @var PublicationReceiver
	 */
	private PublicationReceiver $receiver;

	/**
	 * Media.
	 *
	 * @var MediaSideloader
	 */
	private MediaSideloader $media;

	/**
	 * Links.
	 *
	 * @var PreviewLink
	 */
	private PreviewLink $links;

	/**
	 * Log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * Current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Build the service.
	 *
	 * @param PublicationReceiver $receiver Receiver.
	 * @param MediaSideloader     $media    Media.
	 * @param PreviewLink         $links    Links.
	 * @param Log                 $log      Log.
	 * @param Closure|null        $clock    Returns Unix time.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( PublicationReceiver $receiver, MediaSideloader $media, PreviewLink $links, Log $log, ?Closure $clock = null ) {
		$this->receiver = $receiver;
		$this->media    = $media;
		$this->links    = $links;
		$this->log      = $log;
		$this->clock    = $clock ?? static fn(): int => time();
	}

	/**
	 * Register the `eorb-preview` status (when the full plugin doesn't already).
	 */
	public static function register_status(): void {
		if ( null !== get_post_status_object( self::STATUS ) ) {
			return;
		}

		register_post_status(
			self::STATUS,
			array(
				'label'                     => _x( 'Preview copy', 'post status', 'editorialorbit' ),
				'public'                    => false,
				'internal'                  => true,
				'protected'                 => true,
				'exclude_from_search'       => true,
				'show_in_admin_all_list'    => false,
				'show_in_admin_status_list' => false,
			)
		);
	}

	/**
	 * Whether a post is a preview copy.
	 *
	 * @param mixed $post Post.
	 */
	public static function is_copy( mixed $post ): bool {
		return $post instanceof WP_Post && self::STATUS === $post->post_status;
	}

	/**
	 * Create or refresh the copy of a task, and sign a link to it.
	 *
	 * @param string       $task_key `{master_id}:{task_id}`.
	 * @param array<mixed> $payload  Publication payload (its `schedule` and `status` are ignored).
	 * @return array{status: int, body: array<string, mixed>}|WP_Error
	 */
	public function upsert( string $task_key, array $payload ): array|WP_Error {
		$payload['status'] = 'draft';
		unset( $payload['schedule'] );
		if ( ! is_string( $payload['content_hash'] ?? null ) ) {
			$payload['content_hash'] = ContentHash::of( $payload );
		}

		$invalid = PublicationReceiver::invalid( $payload );
		if ( null !== $invalid ) {
			return $invalid;
		}

		$post_id = $this->find( $task_key );
		$created = 0 === $post_id;
		$result  = Context::quietly(
			fn() => $this->receiver->apply(
				$post_id,
				$payload,
				true,
				array(
					'post_status' => self::STATUS,
					'post_name'   => 'eorb-preview-' . substr( sha1( $task_key ), 0, 12 ),
				)
			)
		);
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'eorb_preview_failed', $result->get_error_message(), array( 'status' => 422 ) );
		}

		[ $post_id, $warnings ] = $result;

		[ $master_id, $task_id ] = array_pad( explode( ':', $task_key, 2 ), 2, '' );
		update_post_meta( $post_id, self::META_KEY, $task_key );
		update_post_meta(
			$post_id,
			self::META_OF_TASK,
			wp_slash(
				(string) wp_json_encode(
					array(
						'master_id'         => $master_id,
						'task_id'           => $task_id,
						'content_hash'      => $payload['content_hash'],
						'last_previewed_at' => gmdate( 'Y-m-d\TH:i:s\Z', ( $this->clock )() ),
					)
				)
			)
		);

		$link = $this->links->create( $post_id );
		if ( null === $link ) {
			return new WP_Error( 'eorb_connector_unpaired', __( 'This site is not paired.', 'editorialorbit' ), array( 'status' => 401 ) );
		}

		return array(
			'status' => $created ? 201 : 200,
			'body'   => array(
				'post_id'     => $post_id,
				'preview_url' => $link['url'],
				'expires_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $link['expires'] ),
				'created'     => $created,
				'warnings'    => $warnings,
			),
		);
	}

	/**
	 * Delete a task's copy for good.
	 *
	 * @param string $task_key Task key.
	 * @return array{deleted: bool}
	 */
	public function delete( string $task_key ): array {
		$post_id = $this->find( $task_key );
		if ( 0 === $post_id ) {
			return array( 'deleted' => false );
		}

		$this->delete_copy( $post_id, 'main_site' );

		return array( 'deleted' => true );
	}

	/**
	 * Delete copies not refreshed for 48 hours.
	 *
	 * @return int How many.
	 */
	public function sweep(): int {
		$cutoff = gmdate( 'Y-m-d H:i:s', ( $this->clock )() - self::SWEEP_AGE );
		$ids    = get_posts(
			array(
				'post_type'           => array_values( get_post_types( array( 'show_ui' => true ) ) ),
				'post_status'         => self::STATUS,
				'fields'              => 'ids',
				'posts_per_page'      => 100,
				'ignore_sticky_posts' => true,
				self::INTERNAL_QUERY  => true,
				'date_query'          => array(
					array(
						'column' => 'post_modified_gmt',
						'before' => $cutoff,
					),
				),
			)
		);

		foreach ( $ids as $id ) {
			$this->delete_copy( (int) $id, 'sweep' );
		}

		return count( $ids );
	}

	/**
	 * The copy of a task, or 0.
	 *
	 * @param string $task_key Task key.
	 */
	public function find( string $task_key ): int {
		$ids = get_posts(
			array(
				'post_type'           => array_values( get_post_types( array( 'show_ui' => true ) ) ),
				'post_status'         => self::STATUS,
				'fields'              => 'ids',
				'posts_per_page'      => 1,
				'ignore_sticky_posts' => true,
				self::INTERNAL_QUERY  => true,
				'meta_key'            => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the lookup key (data-model.md §6).
				'meta_value'          => $task_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
			)
		);

		return isset( $ids[0] ) ? (int) $ids[0] : 0;
	}

	/**
	 * IDs of every copy (sitemap exclusions).
	 *
	 * @param int $limit Most IDs.
	 * @return list<int>
	 */
	public function ids( int $limit = 1000 ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'           => array_values( get_post_types( array( 'show_ui' => true ) ) ),
					'post_status'         => self::STATUS,
					'fields'              => 'ids',
					'posts_per_page'      => $limit,
					'ignore_sticky_posts' => true,
					self::INTERNAL_QUERY  => true,
				)
			)
		);
	}

	/**
	 * Delete one copy with its revisions and preview-only media.
	 *
	 * @param int    $post_id Copy.
	 * @param string $by      `main_site` or `sweep`.
	 */
	private function delete_copy( int $post_id, string $by ): void {
		Context::quietly(
			function () use ( $post_id ): void {
				$this->media->delete_preview_only( $post_id );
				wp_delete_post( $post_id, true );
			}
		);
		$this->log->record(
			'hub.preview_deleted',
			array(
				'post_id' => $post_id,
				'by'      => $by,
			)
		);
	}
}
