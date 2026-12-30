<?php
/**
 * One row of a posts import: what it would do (dry run) and doing it (EO-PLAN-042).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Transfer;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Fields\Field;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\TaskFields;
use EditorialOrbit\Core\Media\RemoteMediaFetcher;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Security\Kses;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Campaigns\TaskCampaigns;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use WP_Error;
use WP_Post;
use WP_Term;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The rules (prd/plan.md EO-PLAN-042, business rules 17–20):
 * - A row is matched to an existing post by ID, slug (within its post type) or external key;
 *   a match is updated (or skipped), anything else is created.
 * - Status: by default new posts are drafts and existing posts keep their status. With "Keep
 *   the file's status", a post type with an approval step only takes a status before In
 *   review on create; any other change on an existing post goes through the workflow, so the
 *   approval check applies and a refusal leaves the post as it was ("Needs approval"). Other
 *   post types need the person's publish right to publish, schedule or make private.
 * - An empty cell leaves the post's value as it is.
 * - Terms are matched by name or slug; missing ones are created only when allowed.
 * - Custom fields go through the fields service; images from links through the link rules
 *   of EO-WF-044.
 *
 * @phpstan-type Issue array{level: string, column: string, message: string}
 * @phpstan-type Plan array{action: string, post_id: int|null, post_type: string, title: string, status: string|null, task_status: string|null, values: array<string, string>, issues: list<Issue>}
 */
final class PostImporter {

	/**
	 * Statuses a spreadsheet may name, by the words people use.
	 *
	 * @var array<string, string>
	 */
	private const STATUS_WORDS = array(
		'publish'   => 'publish',
		'published' => 'publish',
		'live'      => 'publish',
		'future'    => 'future',
		'scheduled' => 'future',
		'draft'     => 'draft',
		'pending'   => 'pending',
		'in review' => 'pending',
		'in-review' => 'pending',
		'private'   => 'private',
	);

	/**
	 * Users looked up by cell, per request.
	 *
	 * @var array<string, int>
	 */
	private array $users = array();

	/**
	 * Build the importer.
	 *
	 * @param PostColumns                       $columns    Columns.
	 * @param TaskRepository                    $tasks      Tasks.
	 * @param StatusRegistry                    $statuses   Statuses.
	 * @param PostLinker                        $linker     Which post types have an approval step.
	 * @param TaskService                       $service    Task rules (status changes).
	 * @param ActivityLogger                    $activity   Activity log.
	 * @param (callable(): ?TaskFields)         $task_fields Custom field writes, when loaded.
	 * @param (callable(): ?TaskCampaigns)      $campaigns  Campaign links, when loaded.
	 * @param (callable(): ?RemoteMediaFetcher) $media      Images from links.
	 */
	public function __construct(
		private PostColumns $columns,
		private TaskRepository $tasks,
		private StatusRegistry $statuses,
		private PostLinker $linker,
		private TaskService $service,
		private ActivityLogger $activity,
		private $task_fields,
		private $campaigns,
		private $media
	) {}

	/**
	 * Which targets a column can be mapped to (the catalogue without read-only columns).
	 *
	 * @return list<string>
	 */
	public function targets(): array {
		return array_values( array_diff( $this->columns->keys(), PostColumns::READ_ONLY ) );
	}

	/**
	 * Guess a target for each header: by key, label or a common name.
	 *
	 * @param string[] $headers Header row.
	 * @return list<string> Target per column ('' = skip).
	 */
	public function suggest( array $headers ): array {
		$aliases = array(
			'id'                 => array( 'id', 'postid', 'wpid' ),
			'title'              => array( 'title', 'posttitle', 'headline', 'name' ),
			'content'            => array( 'content', 'postcontent', 'body', 'text' ),
			'excerpt'            => array( 'excerpt', 'postexcerpt', 'summary' ),
			'slug'               => array( 'slug', 'postname', 'urlslug' ),
			'post_type'          => array( 'posttype', 'type' ),
			'status'             => array( 'status', 'poststatus' ),
			'published_at'       => array( 'published', 'publishedat', 'date', 'postdate', 'publishdate' ),
			'author'             => array( 'author', 'postauthor', 'byline', 'writer' ),
			'categories'         => array( 'categories', 'category' ),
			'tags'               => array( 'tags', 'tag', 'posttag', 'keywords' ),
			'featured_image_url' => array( 'featuredimageurl', 'featuredimage', 'image', 'imageurl', 'thumbnail' ),
			'featured_image_alt' => array( 'featuredimagealttext', 'featuredimagealt', 'alttext', 'imagealt' ),
			'campaign'           => array( 'campaign' ),
			'external_key'       => array( 'externalkey', 'externalid', 'sourceid', 'key' ),
		);
		$labels  = array();
		foreach ( $this->columns->catalogue() as $column ) {
			$labels[ self::squash( $column['label'] ) ] = $column['key'];
			$labels[ self::squash( $column['key'] ) ]   = $column['key'];
		}
		foreach ( $aliases as $key => $names ) {
			foreach ( $names as $name ) {
				$labels[ $name ] ??= $key;
			}
		}

		$targets = $this->targets();
		$used    = array();
		$out     = array();
		foreach ( $headers as $header ) {
			$key = $labels[ self::squash( $header ) ] ?? '';
			if ( '' !== $key && in_array( $key, $targets, true ) && ! in_array( $key, $used, true ) ) {
				$used[] = $key;
				$out[]  = $key;
			} else {
				$out[] = '';
			}
		}

		return $out;
	}

	/**
	 * What one row would do, without changing anything.
	 *
	 * @param string[]             $cells   Row.
	 * @param string[]             $mapping Target per column.
	 * @param array<string, mixed> $options Import options.
	 * @return Plan
	 */
	public function plan( array $cells, array $mapping, array $options ): array {
		$values = array();
		foreach ( $mapping as $index => $target ) {
			if ( '' !== $target ) {
				$values[ $target ] = trim( (string) ( $cells[ $index ] ?? '' ) );
			}
		}
		if ( isset( $values['content'] ) ) {
			$values['content'] = (string) ( $cells[ (int) array_search( 'content', $mapping, true ) ] ?? '' );
		}

		$plan = array(
			'action'      => 'create',
			'post_id'     => null,
			'post_type'   => '',
			'title'       => $values['title'] ?? '',
			'status'      => null,
			'task_status' => null,
			'values'      => $values,
			'issues'      => array(),
		);

		$post_type = '' !== ( $values['post_type'] ?? '' ) ? sanitize_key( $values['post_type'] ) : (string) ( $options['post_type'] ?? 'post' );
		$type      = get_post_type_object( $post_type );
		if ( null === $type || ! $type->show_ui || 'attachment' === $post_type ) {
			/* translators: %s: post type name from the file. */
			return self::error( $plan, 'post_type', sprintf( __( '"%s" isn\'t a post type on this site.', 'editorialorbit' ), $post_type ) );
		}
		$plan['post_type'] = $post_type;

		$existing = $this->match( $values, $post_type, (string) ( $options['match_by'] ?? 'none' ), $plan );
		if ( 'error' === $plan['action'] ) {
			return $plan;
		}

		if ( null !== $existing ) {
			$plan['post_id'] = $existing->ID;
			if ( '' === $plan['title'] ) {
				$plan['title'] = $existing->post_title;
			}
			if ( 'skip' === ( $options['existing'] ?? 'update' ) ) {
				$plan['action'] = 'skip';
				return self::issue( $plan, 'info', '', __( 'A post already exists; it was left as it is.', 'editorialorbit' ) );
			}
			if ( ! current_user_can( 'edit_post', $existing->ID ) ) {
				return self::error( $plan, '', __( 'You can\'t edit this post.', 'editorialorbit' ) );
			}
			$plan['action'] = 'update';
		} else {
			if ( empty( $options['create'] ) && array_key_exists( 'create', $options ) ) {
				$plan['action'] = 'skip';
				return self::issue( $plan, 'info', '', __( 'No matching post, and creating posts is off.', 'editorialorbit' ) );
			}
			if ( '' === $plan['title'] ) {
				return self::error( $plan, 'title', __( 'Add a title to create a post.', 'editorialorbit' ) );
			}
			if ( ! current_user_can( (string) $type->cap->create_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's capability.
				return self::error( $plan, 'post_type', __( 'You can\'t create posts of this type.', 'editorialorbit' ) );
			}
		}

		$this->plan_status( $plan, $existing, $options );
		$this->check_values( $plan, $options );

		return $plan;
	}

	/**
	 * Create or update the post of a planned row.
	 *
	 * @param array                $plan      From plan().
	 * @param array<string, mixed> $options   Import options.
	 * @param string               $import_id The import.
	 * @param int                  $line      Line in the file.
	 * @phpstan-param Plan $plan
	 * @return Plan The plan with what happened added to its issues.
	 */
	public function run( array $plan, array $options, string $import_id, int $line ): array {
		if ( ! in_array( $plan['action'], array( 'create', 'update' ), true ) ) {
			return $plan;
		}

		$values  = $plan['values'];
		$postarr = array( 'post_type' => $plan['post_type'] );
		$text    = array(
			'title'   => 'post_title',
			'content' => 'post_content',
			'excerpt' => 'post_excerpt',
			'slug'    => 'post_name',
		);
		foreach ( $text as $key => $field ) {
			if ( isset( $values[ $key ] ) && '' !== $values[ $key ] ) {
				$postarr[ $field ] = match ( $key ) {
					'slug'  => sanitize_title( $values[ $key ] ),
					// A title is one line: a line break typed in a spreadsheet cell becomes a space.
					'title' => trim( (string) preg_replace( '/\s+/u', ' ', $values[ $key ] ) ),
					default => $values[ $key ],
				};
			}
		}

		// Imported text is filtered like submitted text, whoever imports it (R998). Text that is
		// the post's own already stays as it is, so an exported file can be imported back.
		$stored = 'update' === $plan['action'] ? get_post( (int) $plan['post_id'] ) : null;
		foreach ( array( 'post_content', 'post_excerpt' ) as $field ) {
			if ( isset( $postarr[ $field ] ) ) {
				$sent              = $postarr[ $field ];
				$postarr[ $field ] = Kses::clean_post( $sent, $stored instanceof WP_Post ? (string) $stored->{$field} : '' );
				if ( Kses::removed_code( $sent, $postarr[ $field ] ) ) {
					$plan = self::issue( $plan, 'warning', 'post_content' === $field ? 'content' : 'excerpt', __( 'Scripts and other code that WordPress doesn\'t allow in posts were left out.', 'editorialorbit' ) );
				}
			}
		}

		$author = $this->author( $values['author'] ?? '', $plan['post_type'] );
		if ( null !== $author ) {
			$postarr['post_author'] = $author;
		} elseif ( 'create' === $plan['action'] ) {
			$postarr['post_author'] = get_current_user_id();
		}

		$date = self::date( $values['published_at'] ?? '' );
		if ( null !== $date ) {
			$postarr['post_date']     = $date['local'];
			$postarr['post_date_gmt'] = $date['gmt'];
			$postarr['edit_date']     = true;
		}

		if ( null !== $plan['status'] ) {
			$postarr['post_status'] = $plan['status'];
		}

		if ( 'update' === $plan['action'] ) {
			$postarr['ID'] = (int) $plan['post_id'];
			if ( $this->is_managed( (int) $plan['post_id'] ) ) {
				// Kept as they are; said only when the file asked for something else (an exported
				// file imported back is quiet).
				$current = get_post( (int) $plan['post_id'] );
				$differs = false;
				foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
					if ( isset( $postarr[ $field ] ) ) {
						$differs = $differs || ! $current instanceof WP_Post || (string) $current->{$field} !== (string) $postarr[ $field ];
						unset( $postarr[ $field ] );
					}
				}
				if ( $differs ) {
					$plan = self::issue( $plan, 'warning', 'content', __( 'This post is written in EditorialOrbit, so its title, content and excerpt were kept. Change them on the task\'s Write tab.', 'editorialorbit' ) );
				}
			}
			$result = wp_update_post( wp_slash( $postarr ), true );
		} else {
			$result = wp_insert_post( wp_slash( $postarr ), true );
		}

		if ( $result instanceof WP_Error ) {
			$plan['action'] = 'error';
			return self::issue( $plan, 'error', '', $result->get_error_message() );
		}

		$post_id         = (int) $result;
		$plan['post_id'] = $post_id;

		$plan = $this->write_terms( $plan, $post_id, $options );
		$plan = $this->write_image( $plan, $post_id );

		if ( isset( $values['external_key'] ) && '' !== $values['external_key'] ) {
			update_post_meta( $post_id, PostColumns::EXTERNAL_KEY_META, sanitize_text_field( $values['external_key'] ) );
		}

		$this->tasks->forget();
		$plan = $this->write_task_status( $plan, $post_id );
		$plan = $this->write_fields( $plan, $post_id );
		$plan = $this->write_campaign( $plan, $post_id );

		$this->activity->log(
			'post.imported',
			'post',
			$post_id,
			array(
				'meta' => array(
					'import_id' => $import_id,
					'line'      => $line,
					'action'    => 'create' === $plan['action'] ? 'created' : 'updated',
				),
			)
		);

		return $plan;
	}

	/**
	 * Find the post a row updates.
	 *
	 * @param array<string, string> $values    Row values.
	 * @param string                $post_type Post type.
	 * @param string                $match_by  `id`, `slug`, `external_key` or `none`.
	 * @param array                 $plan      Plan (an error is set on it).
	 * @phpstan-param Plan $plan
	 */
	private function match( array $values, string $post_type, string $match_by, array &$plan ): ?WP_Post {
		$cell = $values[ $match_by ] ?? '';
		if ( 'none' === $match_by || '' === $cell ) {
			return null;
		}

		if ( 'id' === $match_by ) {
			$post = ctype_digit( $cell ) ? get_post( (int) $cell ) : null;
			if ( ! $post instanceof WP_Post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
				/* translators: %s: post ID from the file. */
				$plan = self::issue( $plan, 'info', 'id', sprintf( __( 'No post with ID %s here, so a new post is created.', 'editorialorbit' ), $cell ) );
				return null;
			}
			if ( $post->post_type !== $post_type ) {
				$plan = self::error( $plan, 'id', __( 'This ID belongs to another kind of content.', 'editorialorbit' ) );
				return null;
			}

			return $post;
		}

		$args = array(
			'post_type'        => $post_type,
			'post_status'      => array_values( array_diff( array_keys( get_post_stati() ), array( 'trash', 'auto-draft', 'inherit' ) ) ),
			'posts_per_page'   => 1,
			'no_found_rows'    => true,
			'suppress_filters' => false,
		);
		if ( 'slug' === $match_by ) {
			$args['name'] = sanitize_title( $cell );
		} else {
			$args['meta_key']   = PostColumns::EXTERNAL_KEY_META; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- matching on the external key the import stores.
			$args['meta_value'] = sanitize_text_field( $cell ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
		}
		$posts = get_posts( $args );

		return isset( $posts[0] ) && $posts[0] instanceof WP_Post ? $posts[0] : null;
	}

	/**
	 * Decide the status (rules in the class comment).
	 *
	 * @param array                $plan     Plan.
	 * @param WP_Post|null         $existing The post being updated.
	 * @param array<string, mixed> $options  Import options.
	 * @phpstan-param Plan $plan
	 */
	private function plan_status( array &$plan, ?WP_Post $existing, array $options ): void {
		$keep  = 'keep' === ( $options['status_mode'] ?? 'draft' );
		$cell  = strtolower( trim( $plan['values']['status'] ?? '' ) );
		$gated = $this->linker->is_gated( $plan['post_type'] );

		if ( ! $keep || '' === $cell ) {
			$plan['status'] = null === $existing ? 'draft' : null;
			return;
		}

		$wanted = self::STATUS_WORDS[ $cell ] ?? null;
		if ( null === $wanted && str_starts_with( $cell, StatusRegistry::PREFIX ) ) {
			$wanted = $cell;
		}
		if ( null === $wanted ) {
			$task_status = $this->statuses->exists( $cell ) ? $cell : null;
			$wanted      = null === $task_status ? null : StatusRegistry::post_status_of( $task_status );
		}
		if ( null === $wanted ) {
			/* translators: %s: status from the file. */
			$plan           = self::issue( $plan, 'warning', 'status', sprintf( __( '"%s" isn\'t a status we know, so the status was left as it is.', 'editorialorbit' ), $cell ) );
			$plan['status'] = null === $existing ? 'draft' : null;
			return;
		}

		if ( $gated ) {
			$task_status = 'pending' === $wanted ? StatusRegistry::IN_REVIEW : $this->statuses->task_status_of( $wanted );
			if ( null === $existing ) {
				if ( null !== $task_status && ( $this->statuses->is_before_review( $task_status ) || StatusRegistry::IN_REVIEW === $task_status ) ) {
					$plan['status'] = 'pending' === $wanted ? 'pending' : $wanted;
					return;
				}
				$plan['status'] = 'draft';
				$plan           = self::issue( $plan, 'warning', 'status', __( 'Needs approval: new posts of this type are imported as drafts until they are approved.', 'editorialorbit' ) );
				return;
			}
			if ( null === $task_status || ( $existing->post_status === $wanted ) ) {
				return;
			}
			if ( StatusRegistry::APPROVED === $task_status ) {
				$plan = self::issue( $plan, 'warning', 'status', __( 'Approve tasks one at a time. The status was left as it is.', 'editorialorbit' ) );
				return;
			}
			$plan['task_status'] = $task_status;
			return;
		}

		if ( str_starts_with( $wanted, StatusRegistry::PREFIX ) ) {
			$plan['status'] = null === $existing ? 'draft' : null;
			$plan           = self::issue( $plan, 'warning', 'status', __( 'Editorial statuses are only for post types with an approval step, so the status was left as it is.', 'editorialorbit' ) );
			return;
		}

		if ( in_array( $wanted, array( 'publish', 'future', 'private' ), true ) ) {
			$type = get_post_type_object( $plan['post_type'] );
			if ( null === $type || ! current_user_can( (string) $type->cap->publish_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's capability.
				$plan['status'] = null === $existing ? 'draft' : null;
				$plan           = self::issue( $plan, 'warning', 'status', __( 'You can\'t publish posts of this type, so the status was left as a draft.', 'editorialorbit' ) );
				return;
			}
		}

		$plan['status'] = $wanted;
	}

	/**
	 * Check the other cells; a bad cell is a warning and is left out.
	 *
	 * @param array                $plan    Plan.
	 * @param array<string, mixed> $options Import options.
	 * @phpstan-param Plan $plan
	 */
	private function check_values( array &$plan, array $options ): void {
		$values = $plan['values'];

		if ( '' !== ( $values['published_at'] ?? '' ) && null === self::date( $values['published_at'] ) ) {
			$plan = self::issue( $plan, 'warning', 'published_at', __( 'We couldn\'t read this date, so the date was left as it is. Use a date like 2026-12-08 09:30.', 'editorialorbit' ) );
		}

		if ( '' !== ( $values['author'] ?? '' ) && null === $this->author( $values['author'], $plan['post_type'] ) ) {
			$plan = self::issue( $plan, 'warning', 'author', __( 'No one here with this user name, email or name can write posts of this type, so the author was left as it is (you, for a new post).', 'editorialorbit' ) );
		}

		foreach ( $this->taxonomies( $plan['post_type'] ) as $key => $taxonomy ) {
			if ( '' === ( $values[ $key ] ?? '' ) ) {
				continue;
			}
			if ( '' === $taxonomy ) {
				$plan = self::issue( $plan, 'warning', $key, __( 'This post type doesn\'t use these terms, so they were left out.', 'editorialorbit' ) );
				continue;
			}
			foreach ( self::term_names( $values[ $key ], $taxonomy ) as $name ) {
				if ( null === self::find_term( $name, $taxonomy ) && ! $this->may_create_term( $taxonomy, $options ) ) {
					/* translators: %s: term name. */
					$plan = self::issue( $plan, 'warning', $key, sprintf( __( '"%s" doesn\'t exist yet, and creating terms is off, so it was left out.', 'editorialorbit' ), $name ) );
				}
			}
		}

		$url = $values['featured_image_url'] ?? '';
		if ( '' !== $url && ! in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ) {
			$plan = self::issue( $plan, 'warning', 'featured_image_url', __( 'Use a web address that starts with https:// or http://. The image was left out.', 'editorialorbit' ) );
		}

		$fields = $this->columns->fields();
		foreach ( $values as $key => $cell ) {
			if ( ! str_starts_with( $key, 'field:' ) || '' === $cell ) {
				continue;
			}
			$field = $fields[ substr( $key, 6 ) ] ?? null;
			if ( null === $field || ! $field->on_post_type( $plan['post_type'] ) ) {
				$plan = self::issue( $plan, 'warning', $key, __( 'This field isn\'t used on this kind of post, so it was left out.', 'editorialorbit' ) );
				continue;
			}
			$result = FieldValues::normalise( $field, self::field_input( $field, $cell ) );
			if ( null !== $result['error'] ) {
				$plan = self::issue( $plan, 'warning', $key, $result['error'] );
			}
		}

		if ( '' !== ( $values['campaign'] ?? '' ) && null === $this->campaign_id( $values['campaign'] ) ) {
			$plan = self::issue( $plan, 'warning', 'campaign', __( 'No campaign with this name or reference, so the campaign was left out.', 'editorialorbit' ) );
		}
	}

	/**
	 * Column key → taxonomy for this post type ('' when the type doesn't use it).
	 *
	 * @param string $post_type Post type.
	 * @return array<string, string>
	 */
	private function taxonomies( string $post_type ): array {
		$used = get_object_taxonomies( $post_type );
		$out  = array(
			'categories' => in_array( 'category', $used, true ) ? 'category' : '',
			'tags'       => in_array( 'post_tag', $used, true ) ? 'post_tag' : '',
		);
		foreach ( $this->columns->label_types() as $slug => $type ) {
			$out[ 'label:' . $slug ] = in_array( $type->taxonomy, $used, true ) ? $type->taxonomy : '';
		}

		return $out;
	}

	/**
	 * Whether a missing term may be created.
	 *
	 * @param string               $taxonomy Taxonomy.
	 * @param array<string, mixed> $options  Import options.
	 */
	private function may_create_term( string $taxonomy, array $options ): bool {
		$object = get_taxonomy( $taxonomy );

		return ! empty( $options['create_terms'] ) && false !== $object && current_user_can( (string) $object->cap->edit_terms ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the taxonomy's capability.
	}

	/**
	 * A term by name or slug.
	 *
	 * @param string $name     Name or slug.
	 * @param string $taxonomy Taxonomy.
	 */
	private static function find_term( string $name, string $taxonomy ): ?WP_Term {
		foreach ( array( 'name', 'slug' ) as $by ) {
			$term = get_term_by( $by, 'slug' === $by ? sanitize_title( $name ) : $name, $taxonomy );
			if ( $term instanceof WP_Term ) {
				return $term;
			}
		}

		return null;
	}

	/**
	 * Set the terms of every term column that has a value.
	 *
	 * @param array                $plan    Plan.
	 * @param int                  $post_id Post.
	 * @param array<string, mixed> $options Import options.
	 * @phpstan-param Plan $plan
	 * @return Plan
	 */
	private function write_terms( array $plan, int $post_id, array $options ): array {
		foreach ( $this->taxonomies( $plan['post_type'] ) as $key => $taxonomy ) {
			$cell = $plan['values'][ $key ] ?? '';
			if ( '' === $cell || '' === $taxonomy ) {
				continue;
			}
			$ids = array();
			foreach ( self::term_names( $cell, $taxonomy ) as $name ) {
				$term = self::find_term( $name, $taxonomy );
				if ( null === $term && $this->may_create_term( $taxonomy, $options ) ) {
					$made = wp_insert_term( $name, $taxonomy );
					$term = is_array( $made ) ? get_term( (int) $made['term_id'], $taxonomy ) : null;
				}
				if ( $term instanceof WP_Term ) {
					$ids[] = (int) $term->term_id;
				}
			}
			if ( array() !== $ids ) {
				wp_set_object_terms( $post_id, $ids, $taxonomy, false );
			}
		}

		return $plan;
	}

	/**
	 * Set the featured image from its URL: an image of this site's Library is used as it is,
	 * one fetched before from the same address is reused, anything else is fetched under the
	 * link rules (EO-WF-044).
	 *
	 * @param array $plan    Plan.
	 * @param int   $post_id Post.
	 * @phpstan-param Plan $plan
	 * @return Plan
	 */
	private function write_image( array $plan, int $post_id ): array {
		$url = esc_url_raw( $plan['values']['featured_image_url'] ?? '' );
		if ( '' === $url || ! in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ) {
			return $plan;
		}

		$id = RemoteMediaFetcher::library_image( $url );

		if ( $id <= 0 ) {
			$media = ( $this->media )();
			if ( null === $media ) {
				return self::issue( $plan, 'warning', 'featured_image_url', __( 'Images from links aren\'t available here, so the image was left out.', 'editorialorbit' ) );
			}
			$alt = trim( (string) ( $plan['values']['featured_image_alt'] ?? '' ) );
			try {
				$added = $media->sideload( $url, get_current_user_id(), '' === $alt ? mb_substr( $plan['title'], 0, 250 ) : mb_substr( $alt, 0, 250 ) );
				$id    = $added['attachment_id'];
			} catch ( RestError $error ) {
				return self::issue( $plan, 'warning', 'featured_image_url', $error->getMessage() );
			}
		}

		set_post_thumbnail( $post_id, $id );

		return $plan;
	}

	/**
	 * A status change on an existing post with an approval step, through the workflow.
	 *
	 * @param array $plan    Plan.
	 * @param int   $post_id Post.
	 * @phpstan-param Plan $plan
	 * @return Plan
	 */
	private function write_task_status( array $plan, int $post_id ): array {
		if ( null === $plan['task_status'] ) {
			return $plan;
		}
		$task = $this->tasks->find_by_post( $post_id );
		if ( null === $task ) {
			return self::issue( $plan, 'warning', 'status', __( 'This post has no task, so its status was left as it is.', 'editorialorbit' ) );
		}
		try {
			$this->service->update( $task, array( 'status' => $plan['task_status'] ) );
		} catch ( RestError $error ) {
			$message = 'eorb_publish_gate' === $error->error_code() ? __( 'Needs approval before publishing. The status was left as it is.', 'editorialorbit' ) : $error->getMessage();
			return self::issue( $plan, 'warning', 'status', $message );
		}

		return $plan;
	}

	/**
	 * Custom field values, through the fields service: on the post's task, or (M9-T01) as
	 * the post's own custom fields when it has no task.
	 *
	 * @param array $plan    Plan.
	 * @param int   $post_id Post.
	 * @phpstan-param Plan $plan
	 * @return Plan
	 */
	private function write_fields( array $plan, int $post_id ): array {
		$fields = $this->columns->fields();
		$wanted = array();
		foreach ( $plan['values'] as $key => $cell ) {
			if ( ! str_starts_with( $key, 'field:' ) || '' === $cell ) {
				continue;
			}
			$field = $fields[ substr( $key, 6 ) ] ?? null;
			if ( null === $field || ! $field->on_post_type( $plan['post_type'] ) ) {
				continue;
			}
			$result = FieldValues::normalise( $field, self::field_input( $field, $cell ) );
			if ( null === $result['error'] ) {
				$wanted[ $field->key ] = $result['value'];
			}
		}
		if ( array() === $wanted ) {
			return $plan;
		}

		$values = $this->columns->field_values();
		$writer = ( $this->task_fields )();
		$task   = $this->tasks->find_by_post( $post_id );
		if ( null !== $task && null !== $values && null !== $writer ) {
			$checked = $values->check( $wanted, 'task', $task->post_type );
			$writer->save_task( $task, $checked['values'] );
			return $plan;
		}
		if ( null !== $values && method_exists( $values, 'write_meta' ) ) {
			foreach ( $wanted as $key => $value ) {
				$values->write_meta( $fields[ $key ], $post_id, $value );
			}
			return $plan;
		}

		return self::issue( $plan, 'warning', 'fields', __( 'This post has no task, so its custom fields were left out.', 'editorialorbit' ) );
	}

	/**
	 * The campaign, on the post's task.
	 *
	 * @param array $plan    Plan.
	 * @param int   $post_id Post.
	 * @phpstan-param Plan $plan
	 * @return Plan
	 */
	private function write_campaign( array $plan, int $post_id ): array {
		$cell = $plan['values']['campaign'] ?? '';
		$id   = '' === $cell ? null : $this->campaign_id( $cell );
		if ( null === $id ) {
			return $plan;
		}
		$links = ( $this->campaigns )();
		$task  = $this->tasks->find_by_post( $post_id );
		if ( null === $links || null === $task ) {
			return self::issue( $plan, 'warning', 'campaign', __( 'This post has no task, so the campaign was left out.', 'editorialorbit' ) );
		}
		$links->save( $task, array( 'campaign_id' => $id ) );

		return $plan;
	}

	/**
	 * A campaign by reference (`CPN-12`) or title.
	 *
	 * @param string $cell Cell.
	 */
	private function campaign_id( string $cell ): ?int {
		$campaigns = $this->columns->campaigns();
		if ( null === $campaigns ) {
			return null;
		}
		if ( 1 === preg_match( '/^CPN-(\d+)$/i', trim( $cell ), $match ) ) {
			$campaign = $campaigns->get( (int) $match[1] );
			return null === $campaign ? null : $campaign->id;
		}
		foreach ( $campaigns->all_live() as $campaign ) {
			if ( 0 === strcasecmp( $campaign->title, trim( $cell ) ) ) {
				return $campaign->id;
			}
		}

		return null;
	}

	/**
	 * A user by ID, user name or email who can write posts of the type, or null.
	 *
	 * @param string $cell      Cell.
	 * @param string $post_type Post type.
	 */
	private function author( string $cell, string $post_type ): ?int {
		$cell = trim( $cell );
		if ( '' === $cell ) {
			return null;
		}
		$key = $post_type . ':' . $cell;
		if ( ! isset( $this->users[ $key ] ) ) {
			$user = ctype_digit( $cell ) ? get_userdata( (int) $cell ) : get_user_by( 'login', $cell );
			if ( ! $user instanceof WP_User ) {
				$user = get_user_by( 'email', $cell );
			}
			if ( ! $user instanceof WP_User ) {
				$user = self::user_named( $cell );
			}
			$type = get_post_type_object( $post_type );
			$ok   = $user instanceof WP_User && null !== $type && user_can( $user, (string) $type->cap->edit_posts ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the post type's capability.
			if ( $ok && get_current_user_id() !== $user->ID && null !== $type && ! current_user_can( (string) $type->cap->edit_others_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- as above.
				$ok = false;
			}
			$this->users[ $key ] = $ok && $user instanceof WP_User ? (int) $user->ID : 0;
		}

		return $this->users[ $key ] > 0 ? $this->users[ $key ] : null;
	}

	/**
	 * The one person whose display name is exactly this (a CMS export names authors, "Maya
	 * Chen"), or null when no one or several people have it (R926).
	 *
	 * @param string $name Display name.
	 */
	private static function user_named( string $name ): ?WP_User {
		$users = get_users(
			array(
				'search'         => $name,
				'search_columns' => array( 'display_name' ),
				'number'         => 3,
				'fields'         => 'all',
			)
		);
		$users = array_values( array_filter( $users, static fn( $user ): bool => $user instanceof WP_User && 0 === strcasecmp( $user->display_name, $name ) ) );

		return 1 === count( $users ) ? $users[0] : null;
	}

	/**
	 * The term names in a cell: split on "|"; a tag-like taxonomy (not hierarchical) whose cell has
	 * no "|" is split on commas as WordPress's own tag box does, so "guides, spring" is two tags
	 * (R926).
	 *
	 * @param string $cell     Cell.
	 * @param string $taxonomy Taxonomy.
	 * @return list<string>
	 */
	private static function term_names( string $cell, string $taxonomy ): array {
		if ( str_contains( $cell, '|' ) || is_taxonomy_hierarchical( $taxonomy ) ) {
			return PostColumns::split( $cell );
		}

		return array_values( array_filter( array_map( 'trim', explode( ',', $cell ) ), static fn( string $name ): bool => '' !== $name ) );
	}

	/**
	 * Whether only EditorialOrbit writes this post (its title, content and excerpt are kept).
	 *
	 * @param int $post_id Post.
	 */
	private function is_managed( int $post_id ): bool {
		return $this->linker->is_gated( (string) get_post_type( $post_id ) ) && '1' === (string) get_post_meta( $post_id, '_eorb_managed', true ) && '' === (string) get_post_meta( $post_id, '_eorb_detached', true );
	}

	/**
	 * A date cell as local and GMT `Y-m-d H:i:s`, or null.
	 *
	 * @param string $cell Cell (ISO 8601 with or without offset, or `Y-m-d H:i`, in site time).
	 * @return array{local: string, gmt: string}|null
	 */
	public static function date( string $cell ): ?array {
		$cell = trim( $cell );
		if ( '' === $cell ) {
			return null;
		}
		try {
			$date = new \DateTimeImmutable( $cell, wp_timezone() );
		} catch ( \Exception $error ) {
			return null;
		}
		$local = $date->setTimezone( wp_timezone() );

		return array(
			'local' => $local->format( 'Y-m-d H:i:s' ),
			'gmt'   => $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * A cell as the input a field type expects (lists are split on "|").
	 *
	 * @param Field  $field Field.
	 * @param string $cell  Cell.
	 * @return mixed
	 */
	private static function field_input( Field $field, string $cell ) {
		if ( Field::MULTI_SELECT === $field->type ) {
			return PostColumns::split( $cell );
		}
		if ( Field::CHECKBOX === $field->type ) {
			return in_array( strtolower( $cell ), array( '1', 'yes', 'true', 'y' ), true ) ? true : ( in_array( strtolower( $cell ), array( '0', 'no', 'false', 'n' ), true ) ? false : $cell );
		}

		return $cell;
	}

	/**
	 * Lower-case letters and digits only, for matching headers.
	 *
	 * @param string $text Text.
	 */
	private static function squash( string $text ): string {
		return (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $text ) );
	}

	/**
	 * Add an issue.
	 *
	 * @param array  $plan    Plan.
	 * @param string $level   `error`, `warning` or `info`.
	 * @param string $column  Column key.
	 * @param string $message Plain words.
	 * @phpstan-param Plan $plan
	 * @return Plan
	 */
	private static function issue( array $plan, string $level, string $column, string $message ): array {
		$plan['issues'][] = array(
			'level'   => $level,
			'column'  => $column,
			'message' => $message,
		);

		return $plan;
	}

	/**
	 * Mark the row as failing.
	 *
	 * @param array  $plan    Plan.
	 * @param string $column  Column key.
	 * @param string $message Plain words.
	 * @phpstan-param Plan $plan
	 * @return Plan
	 */
	private static function error( array $plan, string $column, string $message ): array {
		$plan['action'] = 'error';

		return self::issue( $plan, 'error', $column, $message );
	}
}
