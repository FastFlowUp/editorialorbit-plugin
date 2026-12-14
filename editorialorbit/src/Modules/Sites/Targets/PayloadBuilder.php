<?php
/**
 * The publication payload for one site (connector-protocol.md §6, M2-T38, M2-T57).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Targets;

use EditorialOrbit\Core\Fields\Field;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Core\Media\ShareImage;
use EditorialOrbit\Core\Seo\CanonicalParams;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentSync;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Sites\Mappings\MappingRepository;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SitesSettings;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\ContentHash;
use WP_Post;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Effective values = the task's, with the target's overrides on top (EO-HUB-011):
 *
 * - Content: the saved editor content as core blocks (ContentSync), or the linked post's
 *   content for a detached post (EO-WF-031).
 * - Author: the override, else the author map of the post's author, else the site's default
 *   author; none lets the site use its acts-as user.
 * - Terms: the override, else the term maps of the post's terms and the task's labels, else the
 *   site's default category; tags by name per the site's tag mode (create, existing, none).
 * - Featured image (R66): the override (`featured_media` + `featured_alt`), else the task's,
 *   with its `sha256`, size, alt and caption; part of `content_hash`.
 * - SEO (R37): the task's SEO fields with `seo_overrides` on top; the canonical by the target's
 *   policy, keeping only allowed parameters (EO-WF-029); `og.image` is always JPEG or PNG
 *   (ShareImage).
 * - Status: the site's default status; a future time (the override, the scheduled post's
 *   time, else the task's planned time) schedules it.
 * - Custom fields (R750, "match by key"): each filled custom field of the task goes as
 *   `fields.meta[{field key}]`, stored as post meta under the same key on the site; an image
 *   field sends its file's address. The site's **Send custom fields** setting (`sync_fields`,
 *   on by default) off leaves `fields` out, so the site keeps what it has.
 *
 * Filter `eorb_publish_target_payload` runs before the hash.
 *
 * @phpstan-type Effective array{title: string, slug: string, excerpt: string, author: int|null, categories: list<int>, tags: list<string|int>, featured_media: int|null, featured_alt: string, featured_caption: string, featured_thumb_url: string|null, featured_overridden: bool, scheduled_at: string|null, canonical: string, seo: array<string, mixed>}
 */
class PayloadBuilder {

	/**
	 * Build the builder.
	 *
	 * @param ContentRepository          $contents Editor content.
	 * @param ContentSync                $sync     Doc → blocks.
	 * @param MappingRepository          $mappings Mappings.
	 * @param SiteRepository             $sites    Sites (structure).
	 * @param SitesSettings              $settings Settings.
	 * @param CanonicalParams|null       $canonical Allowed canonical parameters.
	 * @param ObjectTermsRepository|null $labels   Task labels.
	 * @param RunRepository|null         $runs     Runs (approval).
	 * @param ShareImage|null            $share    Share images.
	 * @param FieldValues|null           $fields   Custom field values (R750).
	 */
	public function __construct(
		private ContentRepository $contents,
		private ContentSync $sync,
		private MappingRepository $mappings,
		private SiteRepository $sites,
		private SitesSettings $settings,
		private ?CanonicalParams $canonical = null,
		private ?ObjectTermsRepository $labels = null,
		private ?RunRepository $runs = null,
		private ?ShareImage $share = null,
		private ?FieldValues $fields = null
	) {
	}

	/**
	 * The values a target will send (also the card's and the Options drawer's `effective`).
	 *
	 * @param PublishTarget $target Target.
	 * @param Site          $site   Site.
	 * @param Task          $task   Task.
	 * @return Effective
	 */
	public function effective( PublishTarget $target, Site $site, Task $task ): array {
		$content   = $this->contents->find_by_task( $task->id );
		$post      = $this->linked_post( $task );
		$over      = $target->overrides;
		$settings  = $site->effective_settings( $this->settings->defaults() );
		$seo       = null === $content ? array() : $content->seo;
		$title     = self::str( $over['title'] ?? null ) ?? $task->title;
		$slug      = self::str( $over['slug'] ?? null ) ?? self::str( $seo['slug'] ?? null ) ?? ( null !== $post && '' !== $post->post_name && ! str_starts_with( $post->post_name, '__trashed' ) ? $post->post_name : sanitize_title( $title ) );
		$excerpt   = self::str( $over['excerpt'] ?? null ) ?? ( null !== $content ? $content->excerpt() : ( null !== $post ? $post->post_excerpt : '' ) );
		$author    = isset( $over['author'] ) && (int) $over['author'] > 0 ? (int) $over['author'] : $this->mapped_author( $site, $post, $task, $settings['default_author'] );
		$terms     = $this->terms( $site, $post, $task, $settings );
		$featured  = $this->featured_source( $target, $content, $post );
		$scheduled = $this->schedule( $target, $post, $task );

		$categories = isset( $over['categories'] ) && is_array( $over['categories'] ) ? array_values( array_map( 'intval', $over['categories'] ) ) : $terms['categories'];
		$tags       = isset( $over['tags'] ) && is_array( $over['tags'] ) ? array_values( array_filter( $over['tags'], static fn( $t ): bool => is_int( $t ) || ( is_string( $t ) && '' !== trim( $t ) ) ) ) : $terms['tags'];

		$seo_out   = array_filter(
			array(
				'title'         => self::str( $target->seo_overrides['title'] ?? null ) ?? self::str( $seo['title'] ?? null ),
				'description'   => self::str( $target->seo_overrides['description'] ?? null ) ?? self::str( $seo['description'] ?? null ),
				'focus_keyword' => self::str( $target->seo_overrides['focus_keyword'] ?? null ) ?? self::str( $seo['focus_keyword'] ?? null ),
			),
			static fn( $v ): bool => null !== $v
		);
		$canonical = $this->canonical( $target, $site, $post, $seo );
		if ( '' !== $canonical ) {
			$seo_out['canonical'] = $canonical;
		}
		$og = $this->og( $target, $seo, $featured, $title );
		if ( array() !== $og ) {
			$seo_out['og'] = $og;
		}

		return array(
			'title'               => $title,
			'slug'                => sanitize_title( $slug ),
			'excerpt'             => $excerpt,
			'author'              => $author,
			'categories'          => $categories,
			'tags'                => $tags,
			'featured_media'      => $featured['id'],
			'featured_alt'        => $featured['alt'],
			'featured_caption'    => $featured['caption'],
			'featured_thumb_url'  => null === $featured['id'] ? null : self::thumb( $featured['id'] ),
			'featured_overridden' => $featured['overridden'],
			'scheduled_at'        => $scheduled,
			'canonical'           => $canonical,
			'seo'                 => $seo_out,
		);
	}

	/**
	 * The publication payload for a push (or a preview, with `$preview`).
	 *
	 * @param PublishTarget $target  Target.
	 * @param Site          $site    Site.
	 * @param Task          $task    Task.
	 * @param bool          $preview For a preview copy: no schedule.
	 * @return array<string, mixed>
	 */
	public function build( PublishTarget $target, Site $site, Task $task, bool $preview = false ): array {
		$effective = $this->effective( $target, $site, $task );
		$content   = $this->contents->find_by_task( $task->id );
		$post      = $this->linked_post( $task );
		$settings  = $site->effective_settings( $this->settings->defaults() );

		$terms = array();
		if ( array() !== $effective['categories'] ) {
			$terms['category'] = $effective['categories'];
		}
		if ( array() !== $effective['tags'] ) {
			$terms['post_tag'] = $effective['tags'];
		}

		$payload = array(
			'remote_id'      => $target->remote_key(),
			'target_id'      => $target->id,
			'master_task_id' => 'task_' . $task->id,
			'post_type'      => $this->post_type( $post, $task ),
			'title'          => $effective['title'],
			'slug'           => $effective['slug'],
			'content_html'   => $this->content_html( $content, $post ),
			'excerpt'        => $effective['excerpt'],
			'terms'          => (object) $terms,
			'featured_image' => $this->featured_payload( $effective, $settings['media_mode'] ),
			'media_mode'     => $settings['media_mode'],
			'seo'            => (object) $effective['seo'],
			'fields'         => (object) $this->fields_payload( $post, $task ),
			'status'         => $settings['default_status'],
		);
		if ( ! $settings['sync_fields'] ) {
			unset( $payload['fields'] );
		}
		if ( null !== $effective['author'] ) {
			$payload['author'] = array( 'remote_user_id' => $effective['author'] );
		}
		if ( ! $preview && null !== $effective['scheduled_at'] && strtotime( $effective['scheduled_at'] ) > time() && 'publish' === $settings['default_status'] ) {
			$payload['schedule'] = $effective['scheduled_at'];
		}
		$approval = $this->approval( $task );
		if ( null !== $approval ) {
			$payload['approval'] = $approval;
		}

		/**
		 * Filters a publication payload before it is hashed and signed.
		 *
		 * @param array         $payload Payload (connector-protocol.md §6).
		 * @param PublishTarget $target  Target.
		 * @param Task          $task    Task.
		 */
		$filtered = apply_filters( 'eorb_publish_target_payload', $payload, $target, $task );
		if ( is_array( $filtered ) ) {
			$payload = $filtered;
		}

		$payload = self::plain( $payload );
		unset( $payload['content_hash'] );
		$payload['content_hash'] = ContentHash::of( $payload );

		return $payload;
	}

	/**
	 * The labels of the task's custom fields by key, so a site's `field_ignored` warning can
	 * name the field the way people know it (R780).
	 *
	 * @param Task $task Task.
	 * @return array<string, string> Field key => label.
	 */
	public function field_labels( Task $task ): array {
		if ( null === $this->fields ) {
			return array();
		}
		$labels = array();
		foreach ( $this->fields->fields_for( 'task', $this->post_type( $this->linked_post( $task ), $task ) ) as $field ) {
			$labels[ $field->key ] = $field->label;
		}

		return $labels;
	}

	/**
	 * The task's custom fields as `{meta: {key: value}}` (R750, "match by key"): every active
	 * field for the task's post type with a value, under its own key. Empty values are left
	 * out; a checkbox goes as `"1"` or `"0"`, an image as its file's address. No fields, or no
	 * values: an empty object (as before R750, so existing targets keep their hash).
	 *
	 * @param WP_Post|null $post Linked post.
	 * @param Task         $task Task.
	 * @return array<string, array<string, mixed>>
	 */
	private function fields_payload( ?WP_Post $post, Task $task ): array {
		if ( null === $this->fields ) {
			return array();
		}
		$meta = array();
		foreach ( $this->fields->fields_for( 'task', $this->post_type( $post, $task ) ) as $field ) {
			$value = self::field_value( $field, $this->fields->value_of( $field, 'task', $task->id, $post?->ID ) );
			if ( null !== $value ) {
				$meta[ $field->key ] = $value;
			}
		}
		if ( array() === $meta ) {
			return array();
		}
		ksort( $meta );

		return array( 'meta' => $meta );
	}

	/**
	 * One field's value as sent, or null to leave it out.
	 *
	 * @param Field $field Field.
	 * @param mixed $value Normalised value (FieldValues).
	 * @return string|int|float|list<string>|null
	 */
	private static function field_value( Field $field, $value ) {
		if ( null === $value || '' === $value || array() === $value ) {
			return null;
		}
		switch ( $field->type ) {
			case Field::CHECKBOX:
				return $value ? '1' : '0';
			case Field::IMAGE:
				$url = is_int( $value ) ? wp_get_attachment_url( $value ) : false;
				return is_string( $url ) && '' !== $url ? $url : null;
			case Field::MULTI_SELECT:
				return array_values( array_map( 'strval', (array) $value ) );
			case Field::NUMBER:
				return is_int( $value ) || is_float( $value ) ? $value : null;
			default:
				return is_scalar( $value ) ? (string) $value : null;
		}
	}

	/**
	 * The post on this site linked to the task.
	 *
	 * @param Task $task Task.
	 */
	public function linked_post( Task $task ): ?WP_Post {
		if ( null === $task->post_id ) {
			return null;
		}
		$post = get_post( $task->post_id );

		return $post instanceof WP_Post && 'eorb-preview' !== $post->post_status ? $post : null;
	}

	/**
	 * Core block markup of the saved content, or the post's content when detached.
	 *
	 * @param Content|null $content Content.
	 * @param WP_Post|null $post    Linked post.
	 */
	private function content_html( ?Content $content, ?WP_Post $post ): string {
		if ( null !== $content && ! $content->is_detached() ) {
			$markup = trim( $this->sync->to_blocks( $content->doc, $content )['markup'] );
			if ( '' !== $markup ) {
				return $markup;
			}
		}

		return null === $post ? '' : (string) $post->post_content;
	}

	/**
	 * The post type to create on the site: always the linked post's (or the task's). A type the
	 * site lacks is never swapped for another one; the push stops first ({@see missing_post_type()})
	 * and the site refuses it too (connector-protocol.md §6, R580).
	 *
	 * @param WP_Post|null $post Linked post.
	 * @param Task         $task Task.
	 */
	private function post_type( ?WP_Post $post, Task $task ): string {
		return null !== $post ? $post->post_type : $task->post_type;
	}

	/**
	 * The post type the task needs when the site's last structure sync doesn't list it, else
	 * null (also null while the site's post types are unknown).
	 *
	 * @param Site $site Site.
	 * @param Task $task Task.
	 */
	public function missing_post_type( Site $site, Task $task ): ?string {
		$type  = $this->post_type( $this->linked_post( $task ), $task );
		$known = $this->sites->structure( $site->id )['post_types'] ?? array();
		if ( ! is_array( $known ) || array() === $known ) {
			return null;
		}
		$names = array_map( static fn( $t ): string => is_array( $t ) ? (string) ( $t['name'] ?? '' ) : '', $known );

		return in_array( $type, $names, true ) ? null : $type;
	}

	/**
	 * The site user for the post's author (author map), else the site's default author.
	 *
	 * @param Site         $site     Site.
	 * @param WP_Post|null $post     Linked post.
	 * @param Task         $task     Task.
	 * @param int          $fallback Default author on the site (0 = none).
	 */
	private function mapped_author( Site $site, ?WP_Post $post, Task $task, int $fallback ): ?int {
		$user_id = null !== $post ? (int) $post->post_author : (int) ( $task->assignee_id ?? $task->created_by );
		foreach ( $this->mappings->author_maps( $site->id ) as $map ) {
			if ( $map['user_id'] === $user_id && $this->remote_author_exists( $site, $map['remote_user_id'] ) ) {
				return $map['remote_user_id'];
			}
		}

		return $fallback > 0 ? $fallback : null;
	}

	/**
	 * Whether the site still has an author (from the last structure sync; unknown counts as yes).
	 *
	 * @param Site $site    Site.
	 * @param int  $user_id Remote user.
	 */
	private function remote_author_exists( Site $site, int $user_id ): bool {
		$authors = $this->sites->structure( $site->id )['authors'] ?? null;
		if ( ! is_array( $authors ) || array() === $authors ) {
			return true;
		}
		foreach ( $authors as $author ) {
			if ( is_array( $author ) && (int) ( $author['id'] ?? 0 ) === $user_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Categories (site term IDs) and tags (names or IDs) from the maps and the site's defaults.
	 *
	 * @param Site                                       $site     Site.
	 * @param WP_Post|null                               $post     Linked post.
	 * @param Task                                       $task     Task.
	 * @param array{tags: string, default_category: int} $settings Site settings.
	 * @return array{categories: list<int>, tags: list<string|int>}
	 */
	private function terms( Site $site, ?WP_Post $post, Task $task, array $settings ): array {
		$tt_ids = array();
		$tags   = array();
		if ( null !== $post ) {
			foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
				$terms = wp_get_object_terms( $post->ID, $taxonomy );
				if ( ! is_array( $terms ) ) {
					continue;
				}
				foreach ( $terms as $term ) {
					$tt_ids[] = (int) $term->term_taxonomy_id;
					if ( 'post_tag' === $taxonomy ) {
						$tags[ (int) $term->term_taxonomy_id ] = $term->name;
					}
				}
			}
		}
		if ( null !== $this->labels ) {
			$tt_ids = array_merge( $tt_ids, $this->labels->term_taxonomy_ids( 'task', $task->id ) );
		}

		$structure  = $this->sites->structure( $site->id );
		$known      = array(
			'category' => self::ids( $structure['categories'] ?? null ),
			'post_tag' => self::ids( $structure['tags'] ?? null ),
		);
		$categories = array();
		$mapped     = array();
		foreach ( $this->mappings->term_maps( $site->id ) as $map ) {
			if ( ! in_array( $map['term_taxonomy_id'], $tt_ids, true ) ) {
				continue;
			}
			// A mapping whose term the site deleted falls back to the defaults (EO-HUB-009).
			if ( array() !== $known[ $map['remote_taxonomy'] ] && ! in_array( $map['remote_term_id'], $known[ $map['remote_taxonomy'] ], true ) ) {
				continue;
			}
			if ( 'category' === $map['remote_taxonomy'] ) {
				$categories[] = $map['remote_term_id'];
			} else {
				$mapped[]                               = $map['remote_term_id'];
				$tags[ (int) $map['term_taxonomy_id'] ] = null;
			}
		}
		if ( array() === $categories && $settings['default_category'] > 0 ) {
			$categories[] = $settings['default_category'];
		}

		$out_tags = array();
		if ( 'none' !== $settings['tags'] ) {
			$out_tags = $mapped;
			$names    = array_values( array_filter( $tags, 'is_string' ) );
			if ( 'existing' === $settings['tags'] ) {
				$by_name = array();
				foreach ( is_array( $structure['tags'] ?? null ) ? $structure['tags'] : array() as $remote ) {
					if ( is_array( $remote ) ) {
						$by_name[ strtolower( (string) ( $remote['name'] ?? '' ) ) ] = (int) ( $remote['id'] ?? 0 );
					}
				}
				foreach ( $names as $name ) {
					if ( isset( $by_name[ strtolower( $name ) ] ) && $by_name[ strtolower( $name ) ] > 0 ) {
						$out_tags[] = $by_name[ strtolower( $name ) ];
					}
				}
			} else {
				$out_tags = array_merge( $out_tags, $names );
			}
		}

		return array(
			'categories' => array_values( array_unique( $categories ) ),
			'tags'       => array_values( array_unique( $out_tags, SORT_REGULAR ) ),
		);
	}

	/**
	 * Which image is the featured image for this site.
	 *
	 * @param PublishTarget $target  Target.
	 * @param Content|null  $content Content.
	 * @param WP_Post|null  $post    Linked post.
	 * @return array{id: int|null, alt: string, caption: string, overridden: bool}
	 */
	private function featured_source( PublishTarget $target, ?Content $content, ?WP_Post $post ): array {
		$over = $target->overrides;
		if ( isset( $over['featured_media'] ) && (int) $over['featured_media'] > 0 && wp_attachment_is_image( (int) $over['featured_media'] ) ) {
			return array(
				'id'         => (int) $over['featured_media'],
				'alt'        => (string) ( $over['featured_alt'] ?? '' ),
				'caption'    => (string) ( $over['featured_caption'] ?? '' ),
				'overridden' => true,
			);
		}
		if ( null !== $content && null !== $content->featured_image_id && $content->featured_image_id > 0 ) {
			return array(
				'id'         => $content->featured_image_id,
				'alt'        => $content->featured_image_alt,
				'caption'    => (string) $content->featured_image_caption,
				'overridden' => false,
			);
		}
		$thumbnail = null === $post ? 0 : (int) get_post_thumbnail_id( $post );

		return array(
			'id'         => $thumbnail > 0 ? $thumbnail : null,
			'alt'        => $thumbnail > 0 ? (string) get_post_meta( $thumbnail, '_wp_attachment_image_alt', true ) : '',
			'caption'    => $thumbnail > 0 ? (string) wp_get_attachment_caption( $thumbnail ) : '',
			'overridden' => false,
		);
	}

	/**
	 * The `featured_image` block (null removes it on the site).
	 *
	 * @param array  $effective  Effective values.
	 * @param string $media_mode `sideload` or `link`.
	 * @phpstan-param Effective $effective
	 * @return array<string, mixed>|null
	 */
	private function featured_payload( array $effective, string $media_mode ): ?array {
		$id = $effective['featured_media'];
		if ( null === $id ) {
			return null;
		}
		$full = wp_get_attachment_image_src( $id, 'full' );
		if ( ! is_array( $full ) ) {
			return null;
		}
		$large = wp_get_attachment_image_src( $id, 'large' );
		// The hash is of the file the URL serves: the site checks the download against it (R582).
		$sent = is_array( $large ) && $large[0] !== $full[0] ? 'large' : 'full';

		return array(
			'mode'                 => $media_mode,
			'master_attachment_id' => $id,
			'url'                  => (string) ( is_array( $large ) ? $large[0] : $full[0] ),
			'sha256'               => self::sha256( $id, $sent ),
			'mime'                 => (string) get_post_mime_type( $id ),
			'width'                => (int) ( is_array( $large ) ? $large[1] : $full[1] ),
			'height'               => (int) ( is_array( $large ) ? $large[2] : $full[2] ),
			'alt'                  => $effective['featured_alt'],
			'caption'              => $effective['featured_caption'],
			'overridden'           => $effective['featured_overridden'],
		);
	}

	/**
	 * Open Graph for this site: the overrides, else the task's, with a JPEG or PNG image.
	 *
	 * @param PublishTarget                    $target   Target.
	 * @param array<string, mixed>             $seo      Task SEO fields.
	 * @param array{id: int|null, alt: string} $featured Featured image.
	 * @param string                           $title    Title.
	 * @return array<string, mixed>
	 */
	private function og( PublishTarget $target, array $seo, array $featured, string $title ): array {
		$task_og = is_array( $seo['og'] ?? null ) ? $seo['og'] : array();
		$over_og = is_array( $target->seo_overrides['og'] ?? null ) ? $target->seo_overrides['og'] : array();
		$og      = array_filter(
			array(
				'title'       => self::str( $over_og['title'] ?? null ) ?? self::str( $task_og['title'] ?? null ),
				'description' => self::str( $over_og['description'] ?? null ) ?? self::str( $task_og['description'] ?? null ),
			),
			static fn( $v ): bool => null !== $v
		);

		$image_id = (int) ( $over_og['image_id'] ?? $task_og['image_id'] ?? 0 );
		if ( $image_id <= 0 && null !== $featured['id'] ) {
			$image_id = $featured['id'];
		}
		if ( $image_id > 0 && null !== $this->share ) {
			$share = $this->share->for_attachment( $image_id );
			if ( null !== $share ) {
				$og['image']        = $share['url'];
				$og['image_width']  = $share['width'];
				$og['image_height'] = $share['height'];
				$og['image_alt']    = '' !== $featured['alt'] ? $featured['alt'] : $title;
				// The site sideloads the share file too: its hash lets it reuse the copy it has
				// instead of adding the file again on every update (connector-protocol.md §6).
				if ( '' !== $share['path'] && is_readable( $share['path'] ) ) {
					$og['image_sha256'] = (string) hash_file( 'sha256', $share['path'] );
				}
			}
		}

		return $og;
	}

	/**
	 * The canonical by policy: `self` none (the site's own address), `master` the main
	 * site's post, `custom` the override; parameters that aren't allowed are dropped.
	 *
	 * @param PublishTarget        $target Target.
	 * @param Site                 $site   Site.
	 * @param WP_Post|null         $post   Linked post.
	 * @param array<string, mixed> $seo    Task SEO fields.
	 */
	private function canonical( PublishTarget $target, Site $site, ?WP_Post $post, array $seo ): string {
		$override = self::str( $target->seo_overrides['canonical'] ?? null ) ?? self::str( $target->overrides['canonical'] ?? null );
		$policy   = $target->canonical;
		if ( null !== $override ) {
			$url = $override;
		} elseif ( 'self' !== $policy && null !== $post && 'publish' === $post->post_status ) {
			$url = (string) get_permalink( $post );
		} elseif ( 'self' !== $policy ) {
			$url = (string) ( self::str( $seo['canonical'] ?? null ) ?? '' );
		} else {
			return '';
		}
		unset( $site );
		$url = esc_url_raw( $url );

		return null === $this->canonical || '' === $url ? $url : $this->canonical->clean( $url )['url'];
	}

	/**
	 * When the copy should go live: the override, the scheduled post's time, else the task's
	 * planned time (UTC, ISO 8601), or null.
	 *
	 * @param PublishTarget $target Target.
	 * @param WP_Post|null  $post   Linked post.
	 * @param Task          $task   Task.
	 */
	private function schedule( PublishTarget $target, ?WP_Post $post, Task $task ): ?string {
		$override = self::str( $target->overrides['scheduled_at'] ?? null );
		if ( null !== $override && false !== strtotime( $override ) ) {
			return gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $override ) );
		}
		if ( null !== $post && 'future' === $post->post_status && '0000-00-00 00:00:00' !== $post->post_date_gmt ) {
			return gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $post->post_date_gmt . ' UTC' ) );
		}
		if ( null !== $post && 'publish' === $post->post_status ) {
			return null;
		}
		if ( null !== $task->planned_at && '' !== $task->planned_at ) {
			return gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $task->planned_at . ' UTC' ) );
		}

		return null;
	}

	/**
	 * The approval the site may count (EO-HUB-002).
	 *
	 * @param Task $task Task.
	 * @return array{approved_by: string, approved_at: string}|null
	 */
	private function approval( Task $task ): ?array {
		$run = null === $this->runs ? null : $this->runs->open_for_task( $task->id );
		if ( null === $run || null === $run->approved_at ) {
			return null;
		}
		$by   = null === $run->override_by ? 0 : $run->override_by;
		$user = $by > 0 ? get_userdata( $by ) : false;
		$site = wp_parse_url( home_url(), PHP_URL_HOST );

		return array(
			'approved_by' => ( false === $user ? __( 'An approver', 'editorialorbit' ) : $user->display_name ) . ' (' . ( is_string( $site ) ? $site : 'main site' ) . ')',
			'approved_at' => (string) Dates::to_iso( $run->approved_at ),
		);
	}

	/**
	 * SHA-256 of an attachment's file (or of one of its sizes), kept in its meta until the file
	 * changes.
	 *
	 * @param int    $attachment_id Attachment.
	 * @param string $size          `full`, or the image size whose file is sent.
	 */
	public static function sha256( int $attachment_id, string $size = 'full' ): string {
		$file = get_attached_file( $attachment_id );
		$key  = '_eorb_sha256';
		if ( 'full' !== $size && is_string( $file ) ) {
			$sized = image_get_intermediate_size( $attachment_id, $size );
			if ( is_array( $sized ) && '' !== $sized['path'] ) {
				$file = path_join( (string) wp_get_upload_dir()['basedir'], $sized['path'] );
				$key  = '_eorb_sha256_' . sanitize_key( $size );
			}
		}
		if ( ! is_string( $file ) || ! is_readable( $file ) ) {
			return hash( 'sha256', (string) wp_get_attachment_url( $attachment_id ) );
		}
		$stamp  = (string) filemtime( $file ) . ':' . (string) filesize( $file );
		$cached = get_post_meta( $attachment_id, $key, true );
		if ( is_array( $cached ) && ( $cached['stamp'] ?? '' ) === $stamp && is_string( $cached['sha256'] ?? null ) ) {
			return $cached['sha256'];
		}
		$sha = (string) hash_file( 'sha256', $file );
		update_post_meta(
			$attachment_id,
			$key,
			array(
				'stamp'  => $stamp,
				'sha256' => $sha,
			)
		);

		return $sha;
	}

	/**
	 * A small preview of an image for the card (64 × 40, SCR-WF-10).
	 *
	 * @param int $attachment_id Attachment.
	 */
	private static function thumb( int $attachment_id ): ?string {
		$src = wp_get_attachment_image_src( $attachment_id, 'thumbnail' );

		return is_array( $src ) ? (string) $src[0] : null;
	}

	/**
	 * IDs in a structure list.
	 *
	 * @param mixed $items List.
	 * @return list<int>
	 */
	private static function ids( $items ): array {
		if ( ! is_array( $items ) ) {
			return array();
		}

		return array_values( array_map( static fn( $item ): int => is_array( $item ) ? (int) ( $item['id'] ?? 0 ) : 0, $items ) );
	}

	/**
	 * A non-empty string, or null.
	 *
	 * @param mixed $value Value.
	 */
	private static function str( $value ): ?string {
		return is_string( $value ) && '' !== trim( $value ) ? $value : null;
	}

	/**
	 * Objects to arrays, so the hash sees plain JSON values (empty maps stay `{}` on the wire
	 * and hash as `[]`, connector-protocol.md §6).
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return array<string, mixed>
	 */
	private static function plain( array $payload ): array {
		$json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$back = is_string( $json ) ? json_decode( $json, true ) : null;

		return is_array( $back ) ? $back : $payload;
	}
}
