<?php
/**
 * Create, change, delete and re-key custom feeds (rest-api.md §13a, EO-FEED-005, EO-FEED-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds\CustomFeeds;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Feeds\FeedRepository;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON.

/**
 * Validation: name 1–100, slug `^[a-z0-9-]{1,60}$` and unique (deleted feeds keep theirs), at
 * least one format, item count 1–100. A private feed gets a 32-byte URL-safe token, shown once;
 * only its sha256 and last 4 characters are stored. Feeds have no limit (R47c, R370).
 */
class FeedService {

	/**
	 * Build the service.
	 *
	 * @param CustomFeedRepository $feeds    Feeds.
	 * @param FeedSelector         $selector Selection (items now).
	 * @param FeedCache            $cache    Cache.
	 * @param FeedRepository       $repo     Lookups (tasks).
	 * @param ActivityLogger|null  $activity Activity log.
	 */
	public function __construct(
		private CustomFeedRepository $feeds,
		private FeedSelector $selector,
		private FeedCache $cache,
		private FeedRepository $repo,
		private ?ActivityLogger $activity = null
	) {
	}

	/**
	 * Create a feed.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @param int                  $user  Creator.
	 * @return array{feed: Feed, token: string|null}
	 * @throws RestError `400 rest_invalid_param`, `409 eorb_slug_exists`.
	 */
	public function create( array $input, int $user ): array {
		$clean = $this->clean( $input, null );
		$token = null;
		if ( 'private' === $clean['visibility'] ) {
			$token  = self::new_token();
			$clean += self::token_columns( $token );
		}
		$id   = $this->feeds->insert( $clean + array( 'created_by' => $user ) );
		$feed = $this->feeds->find( $id );
		if ( null === $feed ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}
		$this->log( 'feed.created', $feed, array( 'after' => self::summary( $feed ) ) );

		return array(
			'feed'  => $feed,
			'token' => $token,
		);
	}

	/**
	 * Change a feed. Turning it private makes a token (returned once); public drops it.
	 *
	 * @param Feed                 $feed  Feed.
	 * @param array<string, mixed> $input Fields to change.
	 * @return array{feed: Feed, token: string|null}
	 * @throws RestError `400 rest_invalid_param`, `409 eorb_slug_exists`.
	 */
	public function update( Feed $feed, array $input ): array {
		$clean = $this->clean( $input, $feed );
		$token = null;
		if ( isset( $clean['visibility'] ) && $clean['visibility'] !== $feed->visibility ) {
			if ( 'private' === $clean['visibility'] ) {
				$token  = self::new_token();
				$clean += self::token_columns( $token );
			} else {
				$clean += array(
					'token_hash'  => null,
					'token_last4' => null,
				);
			}
		}
		$this->feeds->update( $feed->id, $clean );
		$this->cache->forget( $feed->id );
		$after = $this->feeds->find( $feed->id ) ?? $feed;
		$this->log(
			'feed.updated',
			$after,
			array(
				'before' => self::summary( $feed ),
				'after'  => self::summary( $after ),
			)
		);

		return array(
			'feed'  => $after,
			'token' => $token,
		);
	}

	/**
	 * Soft-delete a feed; its task cards show Removed.
	 *
	 * @param Feed $feed Feed.
	 * @return array{deleted: true, targets_removed: int}
	 */
	public function delete( Feed $feed ): array {
		$this->feeds->soft_delete( $feed->id );
		$removed = $this->feeds->remove_targets_of_feed( $feed->id );
		$this->cache->forget( $feed->id );
		$this->log( 'feed.deleted', $feed, array( 'meta' => array( 'targets_removed' => $removed ) ) );

		return array(
			'deleted'         => true,
			'targets_removed' => $removed,
		);
	}

	/**
	 * New token for a private feed: the old one stops at once.
	 *
	 * @param Feed $feed    Feed.
	 * @param int  $user_id Who.
	 * @return array{token: string, token_last4: string, urls: array<string, string>}
	 * @throws RestError `409` when the feed is public.
	 */
	public function regenerate_token( Feed $feed, int $user_id ): array {
		if ( ! $feed->is_private() ) {
			throw new RestError( 'eorb_feed_public', __( 'This feed is public, so it has no private link.', 'editorialorbit' ), 409 );
		}
		$token = self::new_token();
		$this->feeds->update( $feed->id, self::token_columns( $token ) + array( 'token_rotated_at' => Dates::now_utc() ) );
		$this->cache->forget( $feed->id );
		$fresh = $this->feeds->find( $feed->id ) ?? $feed;
		$this->log( 'feed.token_regenerated', $fresh, array( 'meta' => array( 'token_last4' => $fresh->token_last4 ) ) );

		/**
		 * Fires after a private feed's token was replaced (EO-FEED-008). The token is not passed.
		 *
		 * @param Feed $feed    Feed.
		 * @param int  $user_id Who regenerated it.
		 */
		do_action( 'eorb_feed_token_regenerated', $fresh, $user_id );

		return array(
			'token'       => $token,
			'token_last4' => (string) $fresh->token_last4,
			'urls'        => $fresh->urls( $token ),
		);
	}

	/**
	 * The REST shape of a feed.
	 *
	 * @param Feed        $feed    Feed.
	 * @param bool        $full    Include the settings (single feed).
	 * @param string|null $token   Token to show once.
	 * @param int|null    $targets Live or scheduled task destinations.
	 * @return array<string, mixed>
	 */
	public function shape( Feed $feed, bool $full = true, ?string $token = null, ?int $targets = null ): array {
		$out = array(
			'id'          => $feed->id,
			'name'        => $feed->name,
			'slug'        => $feed->slug,
			'formats'     => $feed->formats,
			'visibility'  => $feed->visibility,
			'token_last4' => $feed->is_private() ? $feed->token_last4 : null,
			'item_count'  => $feed->item_count,
			'items_now'   => count( $this->selector->select( $feed ) ),
			'urls'        => (object) $feed->urls(),
			'source'      => array(
				'targeted' => $feed->selection['targeted'],
				'rule'     => null !== $feed->selection['rule'],
			),
			'updated_at'  => Dates::to_iso( $feed->updated_at ),
		);
		if ( null !== $targets ) {
			$out['targets'] = $targets;
		}
		if ( $full ) {
			$out += array(
				'selection'        => $feed->selection,
				'content_mode'     => $feed->content_mode,
				'include_image'    => $feed->include_image,
				'extensions'       => $feed->extensions,
				'settings_version' => $feed->settings_version,
				'created_at'       => Dates::to_iso( $feed->created_at ),
			);
		}
		if ( null !== $token ) {
			$out['token']        = $token;
			$out['private_urls'] = (object) $feed->urls( $token );
		}

		return $out;
	}

	/**
	 * What the feed contains now (`GET /feeds/{id}/items`).
	 *
	 * @param Feed $feed Feed.
	 * @return list<array<string, mixed>>
	 */
	public function items( Feed $feed ): array {
		$selected = $this->selector->select( $feed );
		$tasks    = $this->repo->tasks_for_posts( array_keys( $selected ) );
		$out      = array();
		foreach ( $selected as $post_id => $by ) {
			$post = get_post( $post_id );
			if ( null === $post ) {
				continue;
			}
			$task_id = $tasks[ $post_id ] ?? null;
			$image   = (int) get_post_thumbnail_id( $post_id );
			$out[]   = array(
				'task_id'       => $task_id,
				'ref'           => null === $task_id ? null : \EditorialOrbit\Core\Refs::task( $task_id ),
				'post_id'       => $post_id,
				'title'         => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
				'url'           => (string) get_permalink( $post ),
				'included_by'   => $by,
				'published_at'  => Dates::to_iso( (string) $post->post_date_gmt ),
				'thumbnail_url' => $feed->include_image && $image > 0 ? (string) wp_get_attachment_image_url( $image, 'thumbnail' ) : null,
			);
		}

		return $out;
	}

	/**
	 * Check and normalise input. With an existing feed, only the given fields are returned.
	 *
	 * @param array<string, mixed> $input Input.
	 * @param Feed|null            $feed  Feed being changed.
	 * @return array<string, mixed>
	 * @throws RestError `400 rest_invalid_param`, `409 eorb_slug_exists`.
	 */
	private function clean( array $input, ?Feed $feed ): array {
		$errors = array();
		$out    = array();
		$create = null === $feed;
		$has    = static fn( string $key ): bool => array_key_exists( $key, $input );

		if ( $create || $has( 'name' ) ) {
			$name = is_string( $input['name'] ?? null ) ? trim( sanitize_text_field( $input['name'] ) ) : '';
			$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name );
			if ( '' === $name || $len > 100 ) {
				$errors['name'] = __( 'Enter a name of 1 to 100 characters.', 'editorialorbit' );
			}
			$out['name'] = $name;
		}

		$slug_taken = false;
		if ( $create || $has( 'slug' ) ) {
			$slug = is_string( $input['slug'] ?? null ) ? $input['slug'] : '';
			if ( 1 !== preg_match( '/^[a-z0-9-]{1,60}$/', $slug ) ) {
				$errors['slug'] = __( 'Use 1 to 60 lower-case letters, numbers and hyphens.', 'editorialorbit' );
			} elseif ( $this->feeds->slug_taken( $slug, $create ? 0 : $feed->id ) ) {
				$slug_taken = true;
			}
			$out['slug'] = $slug;
		}

		if ( $create || $has( 'formats' ) ) {
			$formats = is_array( $input['formats'] ?? null ) ? array_values( array_unique( array_filter( $input['formats'], 'is_string' ) ) ) : array();
			if ( array() === $formats || array() !== array_diff( $formats, Feed::FORMATS ) ) {
				$errors['formats'] = __( 'Choose at least one format.', 'editorialorbit' );
			}
			$out['formats'] = array_values( array_intersect( Feed::FORMATS, $formats ) );
		}

		if ( $create || $has( 'selection' ) ) {
			$raw = $input['selection'] ?? array( 'targeted' => true );
			if ( ! is_array( $raw ) ) {
				$errors['selection'] = __( 'Choose what goes in the feed.', 'editorialorbit' );
				$raw                 = array();
			}
			$out['selection'] = Feed::selection( $raw );
			if ( ! $out['selection']['targeted'] && null === $out['selection']['rule'] ) {
				$errors['selection'] = __( 'Choose tasks that add this feed, a rule, or both.', 'editorialorbit' );
			}
		}

		if ( $create || $has( 'item_count' ) ) {
			$count = $input['item_count'] ?? 20;
			if ( ! is_int( $count ) && ! ( is_string( $count ) && ctype_digit( $count ) ) ) {
				$count = -1;
			}
			$count = (int) $count;
			if ( $count < 1 || $count > 100 ) {
				$errors['item_count'] = __( 'Enter a number from 1 to 100.', 'editorialorbit' );
			}
			$out['item_count'] = $count;
		}

		if ( $create || $has( 'content_mode' ) ) {
			$mode = $input['content_mode'] ?? 'excerpt';
			if ( ! in_array( $mode, array( 'full', 'excerpt' ), true ) ) {
				$errors['content_mode'] = __( 'Choose full content or excerpt.', 'editorialorbit' );
			}
			$out['content_mode'] = 'full' === $mode ? 'full' : 'excerpt';
		}

		if ( $create || $has( 'include_image' ) ) {
			$out['include_image'] = array_key_exists( 'include_image', $input ) ? (bool) $input['include_image'] : true;
		}

		if ( $create || $has( 'extensions' ) ) {
			$out['extensions'] = Feed::extensions( $input['extensions'] ?? array() );
		}

		if ( $create || $has( 'visibility' ) ) {
			$visibility = $input['visibility'] ?? 'public';
			if ( ! in_array( $visibility, array( 'public', 'private' ), true ) ) {
				$errors['visibility'] = __( 'Choose public or private.', 'editorialorbit' );
			}
			$out['visibility'] = 'private' === $visibility ? 'private' : 'public';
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
		if ( $slug_taken ) {
			throw new RestError( 'eorb_slug_exists', __( 'Another feed already uses that slug.', 'editorialorbit' ), 409, array( 'params' => array( 'slug' => __( 'Another feed already uses that slug.', 'editorialorbit' ) ) ) );
		}

		return $out;
	}

	/**
	 * A new 32-byte URL-safe token.
	 */
	public static function new_token(): string {
		return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe token encoding.
	}

	/**
	 * The stored columns of a token.
	 *
	 * @param string $token Token.
	 * @return array{token_hash: string, token_last4: string}
	 */
	private static function token_columns( string $token ): array {
		return array(
			'token_hash'  => hash( 'sha256', $token ),
			'token_last4' => substr( $token, -4 ),
		);
	}

	/**
	 * What the activity log keeps of a feed (never the token).
	 *
	 * @param Feed $feed Feed.
	 * @return array<string, mixed>
	 */
	private static function summary( Feed $feed ): array {
		return array(
			'name'         => $feed->name,
			'slug'         => $feed->slug,
			'formats'      => $feed->formats,
			'item_count'   => $feed->item_count,
			'content_mode' => $feed->content_mode,
			'visibility'   => $feed->visibility,
		);
	}

	/**
	 * Write an activity entry on the feed.
	 *
	 * @param string               $action Action.
	 * @param Feed                 $feed   Feed.
	 * @param array<string, mixed> $args   before/after/meta.
	 */
	private function log( string $action, Feed $feed, array $args = array() ): void {
		$args['meta'] = ( $args['meta'] ?? array() ) + array( 'feed_name' => $feed->name );
		$this->activity?->log( $action, 'feed', $feed->id, $args );
	}
}
