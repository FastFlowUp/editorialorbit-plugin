<?php
/**
 * The "Updated" date readers see (EO-CORE-024).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Articles;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Post meta `_eorb_updated_at` (UTC, `Y-m-d H:i:s`) is stamped only when someone marks an
 * update as meaningful (the Meaningful update switch on the task's Publish tab, in the block
 * editor or in the classic editor's Publish box); ordinary saves and typo fixes never touch
 * it, and WordPress's own `post_modified` is left as it is. Readers see "Updated {date}" only
 * when the stamp is later than the publish date by at least the threshold (CORE rule 13).
 */
class UpdatedDate {

	/**
	 * Post meta: when the last meaningful update was made (UTC).
	 */
	public const META = '_eorb_updated_at';

	/**
	 * Build the service.
	 *
	 * @param ArticlesSettings $settings Settings.
	 */
	public function __construct( private ArticlesSettings $settings ) {}

	/**
	 * Stamp now as the post's last meaningful update. Only published posts.
	 *
	 * @param int $post_id Post.
	 * @param int $user_id Who marked it (0 = unknown).
	 * @return string|null The stamp (UTC `Y-m-d H:i:s`), or null when the post isn't published.
	 */
	public function stamp( int $post_id, int $user_id = 0 ): ?string {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return null;
		}

		$at = gmdate( 'Y-m-d H:i:s' );
		update_post_meta( $post_id, self::META, $at );

		/**
		 * Fires after a post was marked as meaningfully updated (EO-CORE-024).
		 *
		 * @param int    $post_id Post.
		 * @param string $at      UTC `Y-m-d H:i:s`.
		 * @param int    $user_id Who marked it (0 = unknown).
		 */
		do_action( 'eorb_post_meaningful_update', $post_id, $at, $user_id );

		return $at;
	}

	/**
	 * Remove the stamp: readers see the publish date only.
	 *
	 * @param int $post_id Post.
	 */
	public function clear( int $post_id ): void {
		delete_post_meta( $post_id, self::META );
	}

	/**
	 * The stamp as stored, or null.
	 *
	 * @param int $post_id Post.
	 * @return string|null UTC `Y-m-d H:i:s`.
	 */
	public function stamped( int $post_id ): ?string {
		$value = get_post_meta( $post_id, self::META, true );

		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ? $value : null;
	}

	/**
	 * The date readers see: the stamp when the post is public and the stamp is later than the
	 * publish date by at least the threshold; otherwise null.
	 *
	 * @param WP_Post $post Post.
	 * @return string|null UTC `Y-m-d H:i:s`.
	 */
	public function shown( WP_Post $post ): ?string {
		$stamp = $this->stamped( $post->ID );
		if ( null === $stamp || ! RelatedPosts::is_public( $post ) ) {
			return null;
		}

		$published = RelatedPosts::published_at( $post );
		$updated   = (int) strtotime( $stamp . ' UTC' );
		$threshold = $this->settings->all()['updated_threshold_hours'] * HOUR_IN_SECONDS;

		/**
		 * Filters how much later than the publish date the update must be to show (seconds).
		 *
		 * @param int     $threshold From Settings › General › Updated date.
		 * @param WP_Post $post      Post.
		 */
		$threshold = (int) apply_filters( 'eorb_updated_date_threshold', $threshold, $post );

		return $updated > $published && $updated - $published >= max( 0, $threshold ) ? $stamp : null;
	}

	/**
	 * `Updated {date}` markup, or '' when nothing is shown.
	 *
	 * @param WP_Post $post   Post.
	 * @param string  $format PHP date format ('' = the site's date format).
	 * @param string  $attrs  Wrapper attributes, already escaped (blocks), or ''.
	 */
	public function html( WP_Post $post, string $format = '', string $attrs = '' ): string {
		$shown = $this->shown( $post );
		if ( null === $shown ) {
			return '';
		}

		$time = (int) strtotime( $shown . ' UTC' );
		$text = (string) wp_date( '' !== $format ? $format : (string) get_option( 'date_format' ), $time );

		$html = sprintf(
			'<p %1$s><time datetime="%2$s">%3$s</time></p>',
			'' !== $attrs ? $attrs : 'class="eorb-updated-date"',
			esc_attr( gmdate( 'c', $time ) ),
			esc_html(
				sprintf(
					/* translators: %s: the date of the last meaningful update. */
					__( 'Updated %s', 'editorialorbit' ),
					$text
				)
			)
		);

		/**
		 * Filters the "Updated {date}" markup (EO-CORE-024).
		 *
		 * @param string  $html  Markup.
		 * @param WP_Post $post  Post.
		 * @param string  $shown UTC `Y-m-d H:i:s`.
		 */
		return (string) apply_filters( 'eorb_updated_date_html', $html, $post, $shown );
	}

	/**
	 * ISO 8601 of a UTC `Y-m-d H:i:s`, or null.
	 *
	 * @param string|null $utc Stored value.
	 */
	public static function iso( ?string $utc ): ?string {
		return null === $utc ? null : gmdate( 'c', (int) strtotime( $utc . ' UTC' ) );
	}
}
