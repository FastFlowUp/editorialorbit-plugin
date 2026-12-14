<?php
/**
 * Automatic redirects when a published address changes, and "Target not found" flags
 * (EO-CORE-022, hooks.md §2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

use Throwable;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * `post_updated` sees every save that goes through `wp_update_post()`: the block editor, Quick
 * Edit, REST, WP-CLI, and EditorialOrbit's own publishing and content sync. When a post that
 * was published and is still published has a new address (slug, parent, date in a date-based
 * structure), its old address redirects to it with a 301. Published pages below it (children
 * of a hierarchical type) moved too, so each gets its own redirect, at most 200.
 *
 * When a post stops being published (draft, private, trash, deleted), every redirect to it is
 * flagged "Target not found"; publishing it again clears the flag.
 */
final class SlugWatcher {

	/**
	 * Children followed per change.
	 */
	public const MAX_CHILDREN = 200;

	/**
	 * Build it.
	 *
	 * @param RedirectService $service Redirects.
	 */
	public function __construct( private RedirectService $service ) {
	}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_action( 'post_updated', array( $this, 'post_updated' ), 10, 3 );
		add_action( 'transition_post_status', array( $this, 'status_changed' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'deleted' ), 10, 1 );
	}

	/**
	 * `post_updated`.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $after   The post now.
	 * @param mixed $before  The post before.
	 */
	public function post_updated( $post_id, $after, $before ): void {
		if ( ! $after instanceof WP_Post || ! $before instanceof WP_Post ) {
			return;
		}
		if ( 'publish' !== $before->post_status || 'publish' !== $after->post_status || ! RedirectService::is_live( $after ) || wp_is_post_revision( $after ) ) {
			return;
		}
		if ( ! $this->service->settings()->auto_redirects() ) {
			return;
		}

		try {
			$old = (string) get_permalink( $before );
			$new = (string) get_permalink( $after );
			if ( '' === $old || '' === $new || $old === $new ) {
				return;
			}

			$this->service->auto_redirect( (int) $post_id, $old, $new );

			if ( is_post_type_hierarchical( $after->post_type ) ) {
				$this->move_children( $after, $old, $new );
			}
		} catch ( Throwable $error ) {
			// A redirect is never worth failing a save over.
			unset( $error );
		}
	}

	/**
	 * Redirect each published descendant's old address.
	 *
	 * @param WP_Post $moved   The moved post.
	 * @param string  $old_url Its old address.
	 * @param string  $new_url Its new address.
	 */
	private function move_children( WP_Post $moved, string $old_url, string $new_url ): void {
		$old_base = $this->service->internal_path( $old_url );
		$new_base = $this->service->internal_path( $new_url );
		if ( null === $old_base || null === $new_base ) {
			return;
		}
		list( $old_path ) = SourcePath::split( $old_base );
		list( $new_path ) = SourcePath::split( $new_base );

		$queue = array( $moved->ID );
		$done  = 0;
		while ( array() !== $queue && $done < self::MAX_CHILDREN ) {
			$children = get_posts(
				array(
					'post_type'       => $moved->post_type,
					'post_status'     => 'publish',
					'post_parent__in' => $queue,
					'fields'          => 'ids',
					'posts_per_page'  => self::MAX_CHILDREN - $done,
					'orderby'         => 'ID',
					'order'           => 'ASC',
				)
			);
			$queue    = array();
			foreach ( $children as $child_id ) {
				$child_id = (int) $child_id;
				$link     = get_permalink( $child_id );
				$path     = is_string( $link ) ? $this->service->internal_path( $link ) : null;
				if ( null === $path || ! str_starts_with( $path, $new_path ) ) {
					continue;
				}
				$this->service->auto_redirect( $child_id, $old_path . substr( $path, strlen( $new_path ) ), $path );
				$queue[] = $child_id;
				++$done;
			}
		}
	}

	/**
	 * `transition_post_status`: flag or clear redirects to a post that stops or starts being
	 * published.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public function status_changed( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || $new_status === $old_status || ! RedirectsSchema::is_current() ) {
			return;
		}
		if ( 'publish' === $old_status ) {
			$this->service->repository()->flag_post_target( $post->ID, true );
		} elseif ( 'publish' === $new_status ) {
			$this->service->repository()->flag_post_target( $post->ID, false );
		}
	}

	/**
	 * `deleted_post`.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function deleted( $post_id ): void {
		if ( RedirectsSchema::is_current() ) {
			$this->service->repository()->flag_post_target( (int) $post_id, true );
		}
	}
}
