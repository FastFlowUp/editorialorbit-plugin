<?php
/**
 * Creates and updates posts the main site sends (connector-protocol.md §6, EO-HUB-002).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Receive;

use EditorialOrbit\ConnectorCore\Schema\Schemas;
use EditorialOrbit\ConnectorCore\Site\Context;
use EditorialOrbit\ConnectorCore\Site\Log;
use WP_Error;
use WP_Post;
use WP_Term;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `upsert()`: validate against `publication.json` (and that the post type exists here), find the
 * post by `_eorb_hub_remote_id`, do nothing when `content_hash` equals the stored one, otherwise
 * write title, slug, content (kses applies when the acts-as user lacks `unfiltered_html`),
 * excerpt, author (mapped; unknown → the acts-as user and a `mapping_broken` warning),
 * terms (IDs must exist; names are found or created), status and schedule, featured image
 * (MediaSideloader), SEO (FieldMapper, R37) and fields, then `_eorb_hub_origin`,
 * `_eorb_hub_remote_id`, `_eorb_hub_content_hash`, `_eorb_hub_local_hash` (the site's own hash
 * of what it saved, for drift), `_eorb_hub_drift = none` and `_eorb_hub_approval`. Media and SEO
 * problems never fail a publication: they come back as `warnings`.
 * All writes run inside Context::quietly(), so they raise no webhooks.
 */
final class PublicationReceiver {

	public const META_ORIGIN     = '_eorb_hub_origin';
	public const META_REMOTE_ID  = '_eorb_hub_remote_id';
	public const META_HASH       = '_eorb_hub_content_hash';
	public const META_LOCAL_HASH = '_eorb_hub_local_hash';
	public const META_DRIFT      = '_eorb_hub_drift';
	public const META_APPROVAL   = '_eorb_hub_approval';
	public const META_FEATURED   = '_eorb_featured_image';

	private const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * SEO and fields.
	 *
	 * @var FieldMapper
	 */
	private FieldMapper $fields;

	/**
	 * Media.
	 *
	 * @var MediaSideloader
	 */
	private MediaSideloader $media;

	/**
	 * The main site's ID (for `_eorb_hub_origin`).
	 *
	 * @var string
	 */
	private string $master_id;

	/**
	 * Build the receiver.
	 *
	 * @param Log             $log       Log.
	 * @param FieldMapper     $fields    SEO and fields.
	 * @param MediaSideloader $media     Media.
	 * @param string          $master_id The paired main site's ID.
	 */
	public function __construct( Log $log, FieldMapper $fields, MediaSideloader $media, string $master_id ) {
		$this->log       = $log;
		$this->fields    = $fields;
		$this->media     = $media;
		$this->master_id = $master_id;
	}

	/**
	 * Schema errors of a payload, plus "unknown post type".
	 *
	 * @param mixed $payload Decoded body.
	 * @return WP_Error|null
	 */
	public static function invalid( mixed $payload ): ?WP_Error {
		$errors = Schemas::validate( 'publication', $payload );
		if ( array() === $errors && is_array( $payload ) ) {
			$type = get_post_type_object( (string) $payload['post_type'] );
			if ( null === $type || ! $type->show_ui || 'attachment' === $type->name ) {
				$errors[] = array(
					'path'    => '/post_type',
					'message' => 'This post type does not exist on the site.',
				);
			}
		}

		return array() === $errors ? null : new WP_Error(
			'eorb_invalid_payload',
			__( 'The publication is not valid.', 'editorialorbit' ),
			array(
				'status' => 400,
				'errors' => $errors,
			)
		);
	}

	/**
	 * Create or update the post of a remote ID.
	 *
	 * @param string       $remote_id Publish target's remote ID.
	 * @param array<mixed> $payload   Payload.
	 * @param bool         $force     Write even when the hash is unchanged (resolve).
	 * @return array{status: int, body: array<string, mixed>}|WP_Error
	 */
	public function upsert( string $remote_id, array $payload, bool $force = false ): array|WP_Error {
		$invalid = self::invalid( $payload );
		if ( null !== $invalid ) {
			return $invalid;
		}

		$post_id = $this->find( $remote_id );
		$hash    = (string) $payload['content_hash'];
		// The same hash is a no-op, unless the featured image didn't arrive last time: "Try again"
		// sends the same payload, and the sideload must run again (EO-WF-042, R791).
		$missing = is_array( $payload['featured_image'] ?? null ) && $post_id > 0 && 0 === (int) get_post_thumbnail_id( $post_id );
		if ( $post_id > 0 && ! $force && ! $missing && get_post_meta( $post_id, self::META_HASH, true ) === $hash && 'trash' !== get_post_status( $post_id ) ) {
			return array(
				'status' => 200,
				'body'   => $this->answer( $post_id, true, array() ),
			);
		}

		$created = 0 === $post_id;
		$result  = Context::quietly( fn() => $this->apply( $post_id, $payload, false ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		[ $post_id, $warnings ] = $result;

		$origin = array(
			'master_id' => $this->master_id,
			'remote_id' => $remote_id,
			'target_id' => $payload['target_id'] ?? null,
		);
		update_post_meta( $post_id, self::META_ORIGIN, wp_slash( (string) wp_json_encode( $origin, JSON_UNESCAPED_SLASHES ) ) );
		update_post_meta( $post_id, self::META_REMOTE_ID, $remote_id );
		update_post_meta( $post_id, self::META_HASH, $hash );
		update_post_meta( $post_id, self::META_DRIFT, 'none' );
		if ( is_array( $payload['approval'] ?? null ) ) {
			update_post_meta( $post_id, self::META_APPROVAL, wp_slash( (string) wp_json_encode( $payload['approval'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
		}
		$this->store_local_hash( $post_id );

		/**
		 * Fires after a publication from the main site was written (hooks.md).
		 *
		 * @param int          $post_id Post.
		 * @param array<mixed> $payload Payload.
		 * @param bool         $created Whether the post is new.
		 */
		do_action( 'eorb_hub_publication_received', $post_id, $payload, $created );

		$this->log->record(
			$created ? 'hub.publication_created' : 'hub.publication_updated',
			array(
				'post_id'   => $post_id,
				'remote_id' => $remote_id,
				'status'    => (string) get_post_status( $post_id ),
			)
		);

		return array(
			'status' => $created ? 201 : 200,
			'body'   => $this->answer( $post_id, false, $warnings ),
		);
	}

	/**
	 * Unpublish (to draft) or trash the post of a remote ID.
	 *
	 * @param string $remote_id Remote ID.
	 * @param string $mode      `unpublish` or `trash`.
	 * @return array{post_id: int, status: string}|WP_Error
	 */
	public function remove( string $remote_id, string $mode ): array|WP_Error {
		$post_id = $this->find( $remote_id );
		if ( 0 === $post_id ) {
			return new WP_Error( 'eorb_not_found', __( 'Not found.', 'editorialorbit' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $mode, array( 'unpublish', 'trash' ), true ) ) {
			return new WP_Error( 'eorb_invalid_payload', __( 'The mode must be unpublish or trash.', 'editorialorbit' ), array( 'status' => 400 ) );
		}

		Context::quietly(
			static function () use ( $post_id, $mode ): void {
				if ( 'trash' === $mode ) {
					wp_trash_post( $post_id );
					return;
				}
				wp_update_post(
					array(
						'ID'          => $post_id,
						'post_status' => 'draft',
					)
				);
			}
		);
		$this->store_local_hash( $post_id );

		$status = (string) get_post_status( $post_id );
		$this->log->record(
			'trash' === $mode ? 'hub.publication_trashed' : 'hub.publication_unpublished',
			array(
				'post_id'   => $post_id,
				'remote_id' => $remote_id,
			)
		);

		return array(
			'post_id' => $post_id,
			'status'  => $status,
		);
	}

	/**
	 * Resolve drift: `master` overwrites with the payload, `hub` keeps the site's version.
	 *
	 * @param string       $remote_id Remote ID.
	 * @param array<mixed> $body      `{winner, payload?}`.
	 * @return array{post_id: int, content_hash: string}|WP_Error
	 */
	public function resolve( string $remote_id, array $body ): array|WP_Error {
		$errors = Schemas::validate( 'resolve', $body );
		if ( array() !== $errors ) {
			return new WP_Error(
				'eorb_invalid_payload',
				__( 'The request is not valid.', 'editorialorbit' ),
				array(
					'status' => 400,
					'errors' => $errors,
				)
			);
		}

		$post_id = $this->find( $remote_id );
		if ( 0 === $post_id ) {
			return new WP_Error( 'eorb_not_found', __( 'Not found.', 'editorialorbit' ), array( 'status' => 404 ) );
		}

		if ( 'master' === $body['winner'] ) {
			if ( ! is_array( $body['payload'] ?? null ) ) {
				return new WP_Error( 'eorb_invalid_payload', __( 'The main site version is missing.', 'editorialorbit' ), array( 'status' => 400 ) );
			}
			$result = $this->upsert( $remote_id, $body['payload'], true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		update_post_meta( $post_id, self::META_DRIFT, 'none' );
		$this->store_local_hash( $post_id );
		$this->log->record(
			'hub.drift_resolved',
			array(
				'post_id'   => $post_id,
				'remote_id' => $remote_id,
				'winner'    => $body['winner'],
			)
		);

		return array(
			'post_id'      => $post_id,
			'content_hash' => (string) get_post_meta( $post_id, self::META_HASH, true ),
		);
	}

	/**
	 * Write a payload into a post (new when `$post_id` is 0). Shared with preview copies.
	 *
	 * @param int          $post_id Post, or 0.
	 * @param array<mixed> $payload Valid payload.
	 * @param bool         $preview Writing a preview copy (status forced by the caller, no schedule).
	 * @param array<mixed> $extra   More `wp_insert_post` fields (preview copies set the status).
	 * @return array{0: int, 1: list<array{code: string, field: string}>}|WP_Error Post ID and warnings.
	 */
	public function apply( int $post_id, array $payload, bool $preview, array $extra = array() ): array|WP_Error {
		$warnings = array();
		$type     = (string) $payload['post_type'];

		[ $author, $author_warning ] = $this->author( $payload );
		if ( null !== $author_warning ) {
			$warnings[] = $author_warning;
		}

		// Another site never brings a script in, whoever this request acts as: its text goes through
		// WordPress's list for posts, except text this post holds already.
		$stored  = $post_id > 0 ? get_post( $post_id ) : null;
		$current = null === $stored ? '' : $stored->post_content;
		$content = (string) $payload['content_html'];
		$content = '' !== $content && $content === $current ? $content : wp_kses_post( $content );

		$postarr = array(
			'post_type'    => $type,
			'post_title'   => (string) $payload['title'],
			'post_content' => $content,
			'post_excerpt' => is_string( $payload['excerpt'] ?? null ) ? $payload['excerpt'] : '',
			'post_author'  => $author,
		);
		if ( is_string( $payload['slug'] ?? null ) && '' !== $payload['slug'] ) {
			$postarr['post_name'] = sanitize_title( $payload['slug'] );
		}
		if ( ! $preview ) {
			$postarr = array_merge( $postarr, self::status_and_date( $payload ) );
		}
		if ( $post_id > 0 ) {
			$postarr['ID'] = $post_id;
		}
		$postarr = array_merge( $postarr, $extra );

		$refused = self::refused_by_caps( $type, $post_id, (string) ( $postarr['post_status'] ?? '' ) );
		if ( null !== $refused ) {
			return $refused;
		}

		$saved = wp_insert_post( wp_slash( $postarr ), true, false );
		if ( is_wp_error( $saved ) ) {
			return new WP_Error( 'eorb_publication_failed', $saved->get_error_message(), array( 'status' => 422 ) );
		}
		$post_id = (int) $saved;

		if ( isset( $postarr['post_name'] ) && get_post_field( 'post_name', $post_id ) !== $postarr['post_name'] && 'draft' !== get_post_status( $post_id ) ) {
			$warnings[] = array(
				'code'  => 'slug_conflict',
				'field' => 'slug',
			);
		}

		if ( is_array( $payload['terms'] ?? null ) ) {
			$warnings = array_merge( $warnings, $this->terms( $post_id, $type, $payload['terms'] ) );
		}

		if ( array_key_exists( 'featured_image', $payload ) ) {
			$warnings = array_merge( $warnings, $this->featured( $post_id, $payload, $preview ) );
		}
		// Version URLs of the content's images in `link` mode, for `<picture>` (EO-IMG-007).
		LinkedPicture::store( $post_id, $payload );

		if ( array_key_exists( 'seo', $payload ) ) {
			$seo      = is_array( $payload['seo'] ) ? $payload['seo'] : array();
			$og_image = 0;
			$og       = is_array( $seo['og'] ?? null ) ? $seo['og'] : array();
			if ( 'link' !== ( $payload['media_mode'] ?? 'sideload' ) && is_string( $og['image'] ?? null ) && '' !== $og['image'] ) {
				$loaded = $this->media->sideload(
					array(
						'url'    => $og['image'],
						'sha256' => $og['image_sha256'] ?? null,
						'alt'    => $og['image_alt'] ?? null,
					),
					$post_id,
					$preview
				);
				if ( is_wp_error( $loaded ) ) {
					$warnings[] = array(
						'code'  => 'media_failed',
						'field' => 'seo.og.image',
					);
				} else {
					$og_image = $loaded['attachment_id'];
				}
			}
			$this->fields->write_seo( $post_id, $seo, $og_image );
		}

		if ( is_array( $payload['fields'] ?? null ) ) {
			$warnings = array_merge( $warnings, $this->fields->write_fields( $post_id, $type, $payload['fields'] ) );
		}

		return array( $post_id, $warnings );
	}

	/**
	 * The acts-as user's own capabilities for this post type (R701): `wp_insert_post()` checks
	 * none, so without this a main site could write post types its acts-as user can't (block
	 * patterns, navigation menus, shop products). Creating needs `create_posts`, changing a post
	 * `edit_post`, publishing or scheduling `publish_posts`. Skipped only when no user is set
	 * (signed routes always run as the acts-as user).
	 *
	 * @param string $type    Post type.
	 * @param int    $post_id Existing post, or 0.
	 * @param string $status  Status asked for (empty for a preview copy).
	 */
	private static function refused_by_caps( string $type, int $post_id, string $status ): ?WP_Error {
		$object = get_post_type_object( $type );
		if ( null === $object || 0 === get_current_user_id() ) {
			return null;
		}
		$cap     = $object->cap;
		$allowed = $post_id > 0 ? current_user_can( 'edit_post', $post_id ) : current_user_can( (string) ( $cap->create_posts ?? $cap->edit_posts ) );
		if ( $allowed && in_array( $status, array( 'publish', 'future' ), true ) ) {
			$allowed = current_user_can( (string) $cap->publish_posts );
		}
		if ( $allowed ) {
			return null;
		}

		return new WP_Error(
			'eorb_post_type_not_allowed',
			sprintf(
				/* translators: %s: post type label. */
				__( 'The user the main site acts as can\'t publish %s here.', 'editorialorbit' ),
				(string) $object->labels->name
			),
			array( 'status' => 403 )
		);
	}

	/**
	 * Post ID of a remote ID sent by the paired main site, or 0 (preview copies never count).
	 * Remote IDs are only unique per main site (`pt_{target_id}`), so a post another main site
	 * created is never found: a site paired with a new main site after a revoke can't have
	 * that site's `pt_1` overwrite or trash the old one's `pt_1` (R701).
	 *
	 * @param string $remote_id Remote ID.
	 */
	public function find( string $remote_id ): int {
		$ids = get_posts(
			array(
				'post_type'        => array_values( get_post_types( array( 'show_ui' => true ) ) ),
				'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'fields'           => 'ids',
				'posts_per_page'   => 20,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
				'meta_key'         => self::META_REMOTE_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the lookup key (data-model.md §6).
				'meta_value'       => $remote_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
			)
		);

		foreach ( $ids as $id ) {
			if ( $this->from_this_master( (int) $id ) ) {
				return (int) $id;
			}
		}

		return 0;
	}

	/**
	 * Whether a post was sent by the paired main site (its `_eorb_hub_origin.master_id`).
	 *
	 * @param int $post_id Post.
	 */
	private function from_this_master( int $post_id ): bool {
		if ( '' === $this->master_id ) {
			return true;
		}
		$origin = json_decode( (string) get_post_meta( $post_id, self::META_ORIGIN, true ), true );

		return is_array( $origin ) && ( $origin['master_id'] ?? null ) === $this->master_id;
	}

	/**
	 * The site's own hash of a post's received fields (drift detection, EO-HUB-004).
	 *
	 * @param WP_Post $post Post.
	 */
	public static function local_hash( WP_Post $post ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					'title'     => $post->post_title,
					'content'   => $post->post_content,
					'excerpt'   => $post->post_excerpt,
					'slug'      => $post->post_name,
					'status'    => $post->post_status,
					'thumbnail' => (int) get_post_thumbnail_id( $post ),
				)
			)
		);
	}

	/**
	 * Store the site's own hash after a write by the connector.
	 *
	 * @param int $post_id Post.
	 */
	public function store_local_hash( int $post_id ): void {
		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		if ( $post instanceof WP_Post ) {
			update_post_meta( $post_id, self::META_LOCAL_HASH, self::local_hash( $post ) );
		}
	}

	/**
	 * The answer body.
	 *
	 * @param int                                      $post_id   Post.
	 * @param bool                                     $unchanged Nothing was written.
	 * @param list<array{code: string, field: string}> $warnings  Warnings.
	 * @return array<string, mixed>
	 */
	private function answer( int $post_id, bool $unchanged, array $warnings ): array {
		$thumbnail = (int) get_post_thumbnail_id( $post_id );

		return array(
			'post_id'           => $post_id,
			'url'               => (string) get_permalink( $post_id ),
			'status'            => (string) get_post_status( $post_id ),
			'content_hash'      => (string) get_post_meta( $post_id, self::META_HASH, true ),
			'slug'              => (string) get_post( $post_id )?->post_name,
			'unchanged'         => $unchanged,
			'featured_image_id' => $thumbnail > 0 ? $thumbnail : null,
			'warnings'          => $warnings,
		);
	}

	/**
	 * Status and dates from `status` and `schedule`.
	 *
	 * @param array<mixed> $payload Payload.
	 * @return array<string, mixed>
	 */
	private static function status_and_date( array $payload ): array {
		$status = in_array( $payload['status'], self::STATUSES, true ) ? (string) $payload['status'] : 'draft';
		$out    = array( 'post_status' => $status );

		$schedule = is_string( $payload['schedule'] ?? null ) ? strtotime( $payload['schedule'] ) : false;
		if ( false !== $schedule ) {
			$gmt                  = gmdate( 'Y-m-d H:i:s', $schedule );
			$out['post_date_gmt'] = $gmt;
			$out['post_date']     = get_date_from_gmt( $gmt );
			$out['edit_date']     = true;
			if ( in_array( $status, array( 'publish', 'future' ), true ) ) {
				$out['post_status'] = $schedule > time() ? 'future' : 'publish';
			}
		} elseif ( 'future' === $status ) {
			$out['post_status'] = 'draft';
		}

		return $out;
	}

	/**
	 * Author: the mapped site user, or the acts-as user.
	 *
	 * @param array<mixed> $payload Payload.
	 * @return array{0: int, 1: array{code: string, field: string}|null}
	 */
	private function author( array $payload ): array {
		$fallback = get_current_user_id();
		$author   = is_array( $payload['author'] ?? null ) ? $payload['author'] : array();
		$wanted   = is_int( $author['remote_user_id'] ?? null ) ? $author['remote_user_id'] : 0;
		if ( 0 === $wanted ) {
			return array( $fallback, null );
		}

		$user = get_userdata( $wanted );
		if ( $user instanceof WP_User && user_can( $user, 'edit_posts' ) ) {
			return array( $user->ID, null );
		}

		return array(
			$fallback,
			array(
				'code'  => 'mapping_broken',
				'field' => 'author',
			),
		);
	}

	/**
	 * Set terms.
	 *
	 * @param int          $post_id Post.
	 * @param string       $type    Post type.
	 * @param array<mixed> $terms   Taxonomy => IDs or names.
	 * @return list<array{code: string, field: string}>
	 */
	private function terms( int $post_id, string $type, array $terms ): array {
		$warnings = array();
		foreach ( $terms as $taxonomy => $values ) {
			$taxonomy = (string) $taxonomy;
			if ( ! taxonomy_exists( $taxonomy ) || ! is_object_in_taxonomy( $type, $taxonomy ) || ! is_array( $values ) ) {
				$warnings[] = array(
					'code'  => 'mapping_broken',
					'field' => 'terms.' . $taxonomy,
				);
				continue;
			}

			$ids = array();
			foreach ( $values as $value ) {
				if ( is_int( $value ) ) {
					$term = get_term( $value, $taxonomy );
					if ( $term instanceof WP_Term ) {
						$ids[] = $term->term_id;
					} else {
						$warnings[] = array(
							'code'  => 'mapping_broken',
							'field' => 'terms.' . $taxonomy,
						);
					}
					continue;
				}

				$name = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
				if ( '' === $name ) {
					continue;
				}
				$found = term_exists( $name, $taxonomy );
				if ( is_array( $found ) ) {
					$ids[] = (int) $found['term_id'];
					continue;
				}
				$made = wp_insert_term( $name, $taxonomy );
				if ( is_array( $made ) ) {
					$ids[] = (int) $made['term_id'];
				}
			}

			wp_set_object_terms( $post_id, array_values( array_unique( $ids ) ), $taxonomy );
		}

		return $warnings;
	}

	/**
	 * Featured image: sideload or link, set or remove the thumbnail.
	 *
	 * @param int          $post_id Post.
	 * @param array<mixed> $payload Payload.
	 * @param bool         $preview Preview copy.
	 * @return list<array{code: string, field: string}>
	 */
	private function featured( int $post_id, array $payload, bool $preview ): array {
		$image = $payload['featured_image'];
		if ( ! is_array( $image ) ) {
			delete_post_thumbnail( $post_id );
			delete_post_meta( $post_id, self::META_FEATURED );
			return array();
		}

		$mode = is_string( $image['mode'] ?? null ) ? $image['mode'] : ( is_string( $payload['media_mode'] ?? null ) ? $payload['media_mode'] : 'sideload' );
		if ( 'link' === $mode ) {
			$attachment = $this->media->linked( $image, $preview );
		} else {
			$loaded     = $this->media->sideload( $image, $post_id, $preview );
			$attachment = is_wp_error( $loaded ) ? $loaded : $loaded['attachment_id'];
		}

		if ( is_wp_error( $attachment ) ) {
			delete_post_thumbnail( $post_id );
			delete_post_meta( $post_id, self::META_FEATURED );
			return array(
				array(
					'code'  => 'media_failed',
					'field' => 'featured_image',
				),
			);
		}

		set_post_thumbnail( $post_id, $attachment );
		update_post_meta(
			$post_id,
			self::META_FEATURED,
			wp_slash(
				(string) wp_json_encode(
					array(
						'alt'                  => is_string( $image['alt'] ?? null ) ? $image['alt'] : '',
						'caption'              => is_string( $image['caption'] ?? null ) ? $image['caption'] : '',
						'master_attachment_id' => $image['master_attachment_id'] ?? null,
						'task_id'              => $payload['master_task_id'] ?? null,
					),
					JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
				)
			)
		);

		return array();
	}
}
