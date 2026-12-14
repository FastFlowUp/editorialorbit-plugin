<?php
/**
 * The columns of a posts export and import (EO-PLAN-042, SCR-SET-20).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Transfer;

use EditorialOrbit\Core\Fields\Field;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * One list of column keys for both ways, so an export opens straight back into an import:
 * post columns (`id`, `title`, …), `categories` and `tags`, `label:<type>` for every other
 * label type, `field:<key>` for every active custom field, `campaign` and `external_key`.
 * Lists (terms, multi-select values) are joined with " | "; dates are ISO 8601 with the site's
 * offset; the author is their user name.
 */
final class PostColumns {

	/**
	 * Between the items of a list cell.
	 */
	public const LIST_SEPARATOR = ' | ';

	/**
	 * Post meta holding the external key an import matched on.
	 */
	public const EXTERNAL_KEY_META = '_eorb_external_key';

	/**
	 * Columns ticked when the picker opens.
	 *
	 * @var list<string>
	 */
	public const DEFAULTS = array( 'id', 'title', 'slug', 'post_type', 'status', 'published_at', 'modified_at', 'author', 'categories', 'tags', 'featured_image_url', 'excerpt', 'content' );

	/**
	 * Columns an import can't write (WordPress sets them).
	 *
	 * @var list<string>
	 */
	public const READ_ONLY = array( 'modified_at', 'task_ref' );

	/**
	 * Build the catalogue.
	 *
	 * @param (callable(): ?FieldValues)             $fields    Custom fields service, when loaded.
	 * @param (callable(): array<string, LabelType>) $labels    Label types by slug.
	 * @param (callable(): ?CampaignRepository)      $campaigns Campaigns, when loaded.
	 * @param TaskRepository                         $tasks     Tasks.
	 */
	public function __construct( private $fields, private $labels, private $campaigns, private TaskRepository $tasks ) {}

	/**
	 * Every column, in picker order: `{key, label, group}`.
	 *
	 * @return list<array{key: string, label: string, group: string}>
	 */
	public function catalogue(): array {
		$post = array(
			'id'                 => __( 'ID', 'editorialorbit' ),
			'title'              => __( 'Title', 'editorialorbit' ),
			'content'            => __( 'Content', 'editorialorbit' ),
			'excerpt'            => __( 'Excerpt', 'editorialorbit' ),
			'slug'               => __( 'Slug', 'editorialorbit' ),
			'post_type'          => __( 'Post type', 'editorialorbit' ),
			'status'             => __( 'Status', 'editorialorbit' ),
			'published_at'       => __( 'Published', 'editorialorbit' ),
			'modified_at'        => __( 'Last modified', 'editorialorbit' ),
			'author'             => __( 'Author', 'editorialorbit' ),
			'categories'         => __( 'Categories', 'editorialorbit' ),
			'tags'               => __( 'Tags', 'editorialorbit' ),
			'featured_image_url' => __( 'Featured image URL', 'editorialorbit' ),
			'featured_image_alt' => __( 'Featured image alt text', 'editorialorbit' ),
		);
		$out  = array();
		foreach ( $post as $key => $label ) {
			$out[] = array(
				'key'   => $key,
				'label' => $label,
				'group' => 'post',
			);
		}

		$out[] = array(
			'key'   => 'task_ref',
			'label' => __( 'Task', 'editorialorbit' ),
			'group' => 'plan',
		);
		if ( null !== ( $this->campaigns )() ) {
			$out[] = array(
				'key'   => 'campaign',
				'label' => __( 'Campaign', 'editorialorbit' ),
				'group' => 'plan',
			);
		}
		foreach ( $this->label_types() as $slug => $type ) {
			$out[] = array(
				'key'   => 'label:' . $slug,
				'label' => $type->name,
				'group' => 'labels',
			);
		}
		foreach ( $this->fields() as $field ) {
			$out[] = array(
				'key'   => 'field:' . $field->key,
				'label' => $field->label,
				'group' => 'fields',
			);
		}
		$out[] = array(
			'key'   => 'external_key',
			'label' => __( 'External key', 'editorialorbit' ),
			'group' => 'plan',
		);

		return $out;
	}

	/**
	 * The known keys.
	 *
	 * @return list<string>
	 */
	public function keys(): array {
		return array_map( static fn( array $column ): string => $column['key'], $this->catalogue() );
	}

	/**
	 * Of some keys, the known ones in the order given; the defaults when none is known.
	 *
	 * @param mixed $wanted Keys.
	 * @return list<string>
	 */
	public function clean( $wanted ): array {
		$known = $this->keys();
		$out   = array();
		foreach ( is_array( $wanted ) ? $wanted : array() as $key ) {
			if ( is_string( $key ) && in_array( $key, $known, true ) && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}

		return array() === $out ? array_values( array_intersect( self::DEFAULTS, $known ) ) : $out;
	}

	/**
	 * The header labels of some keys.
	 *
	 * @param string[] $keys Column keys.
	 * @return list<string>
	 */
	public function headers( array $keys ): array {
		$labels = array();
		foreach ( $this->catalogue() as $column ) {
			$labels[ $column['key'] ] = $column['label'];
		}

		return array_map( static fn( string $key ): string => $labels[ $key ] ?? $key, $keys );
	}

	/**
	 * The label types written as `label:<slug>` columns: all but those mapped to categories
	 * and tags, which have their own columns.
	 *
	 * @return array<string, LabelType>
	 */
	public function label_types(): array {
		return array_filter(
			( $this->labels )(),
			static fn( LabelType $type ): bool => ! in_array( $type->taxonomy, array( 'category', 'post_tag' ), true )
		);
	}

	/**
	 * Active custom fields used on tasks of any post type, by key (no image fields: an image
	 * travels as its URL only as the featured image).
	 *
	 * @return array<string, Field>
	 */
	public function fields(): array {
		$values = ( $this->fields )();
		if ( null === $values ) {
			return array();
		}

		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true ) ) as $post_type ) {
			foreach ( $values->fields_for( 'task', (string) $post_type ) as $field ) {
				if ( Field::IMAGE !== $field->type ) {
					$out[ $field->key ] = $field;
				}
			}
		}

		return $out;
	}

	/**
	 * The custom fields service, or null.
	 */
	public function field_values(): ?FieldValues {
		return ( $this->fields )();
	}

	/**
	 * The campaigns, or null.
	 */
	public function campaigns(): ?CampaignRepository {
		return ( $this->campaigns )();
	}

	/**
	 * One post's cells, by key.
	 *
	 * @param WP_Post  $post Post.
	 * @param string[] $keys Column keys.
	 * @return array<string, string>
	 */
	public function values( WP_Post $post, array $keys ): array {
		$task   = $this->tasks->find_by_post( $post->ID );
		$values = null;
		$out    = array();

		foreach ( $keys as $key ) {
			if ( str_starts_with( $key, 'label:' ) ) {
				$type        = $this->label_types()[ substr( $key, 6 ) ] ?? null;
				$out[ $key ] = null === $type ? '' : self::terms( $post->ID, $type->taxonomy );
				continue;
			}
			if ( str_starts_with( $key, 'field:' ) ) {
				$field = $this->fields()[ substr( $key, 6 ) ] ?? null;
				if ( null === $field ) {
					$out[ $key ] = '';
					continue;
				}
				$values    ??= $this->field_values_of( $post, $task );
				$out[ $key ] = self::field_cell( $values[ $field->key ] ?? null );
				continue;
			}
			$out[ $key ] = $this->post_cell( $post, $key, $task );
		}

		return $out;
	}

	/**
	 * A post column's cell.
	 *
	 * @param WP_Post   $post Post.
	 * @param string    $key  Column key.
	 * @param Task|null $task The post's task.
	 */
	private function post_cell( WP_Post $post, string $key, ?Task $task ): string {
		switch ( $key ) {
			case 'id':
				return (string) $post->ID;
			case 'title':
				return $post->post_title;
			case 'content':
				return $post->post_content;
			case 'excerpt':
				return $post->post_excerpt;
			case 'slug':
				return $post->post_name;
			case 'post_type':
				return $post->post_type;
			case 'status':
				return $post->post_status;
			case 'published_at':
				return self::date( $post, 'date' );
			case 'modified_at':
				return self::date( $post, 'modified' );
			case 'author':
				$user = get_userdata( (int) $post->post_author );
				return false === $user ? '' : (string) $user->user_login;
			case 'categories':
				return self::terms( $post->ID, 'category' );
			case 'tags':
				return self::terms( $post->ID, 'post_tag' );
			case 'featured_image_url':
				$image = (int) get_post_thumbnail_id( $post );
				return $image > 0 ? (string) wp_get_attachment_url( $image ) : '';
			case 'featured_image_alt':
				$image = (int) get_post_thumbnail_id( $post );
				return $image > 0 ? (string) get_post_meta( $image, '_wp_attachment_image_alt', true ) : '';
			case 'task_ref':
				return null === $task ? '' : $task->ref();
			case 'campaign':
				return $this->campaign_cell( $task );
			case 'external_key':
				return (string) get_post_meta( $post->ID, self::EXTERNAL_KEY_META, true );
		}

		return '';
	}

	/**
	 * The task's primary campaign title.
	 *
	 * @param Task|null $task Task.
	 */
	private function campaign_cell( ?Task $task ): string {
		$campaigns = ( $this->campaigns )();
		if ( null === $task || null === $task->campaign_id || null === $campaigns ) {
			return '';
		}
		$campaign = $campaigns->get( $task->campaign_id );

		return null === $campaign ? '' : $campaign->title;
	}

	/**
	 * A post's custom field values, through the fields service.
	 *
	 * @param WP_Post   $post Post.
	 * @param Task|null $task Its task.
	 * @return array<string, mixed>
	 */
	public function field_values_of( WP_Post $post, ?Task $task ): array {
		$values = ( $this->fields )();
		if ( null === $values ) {
			return array();
		}
		if ( null !== $task ) {
			$out = $values->values_for( 'task', $task->id, $task->post_type, $task->post_id );
			if ( null !== $task->post_id && method_exists( $values, 'meta_key' ) ) {
				// A number written as "12.50" on the post leaves as "12.50", not 12.5 (QA round, R926).
				foreach ( $values->fields_for( 'task', $post->post_type ) as $field ) {
					$raw = get_post_meta( $post->ID, (string) $values->meta_key( $field ), true );
					if ( Field::NUMBER === $field->type && is_string( $raw ) && is_numeric( $raw ) && is_numeric( $out[ $field->key ] ?? null ) && (float) $raw === (float) $out[ $field->key ] ) {
						$out[ $field->key ] = $raw;
					}
				}
			}

			return $out;
		}

		// A post without a task (published before EditorialOrbit, or not gated): the fields
		// service reads native post meta (M9-T01) when it offers that.
		$out = array();
		if ( method_exists( $values, 'meta_key' ) ) {
			foreach ( $values->fields_for( 'task', $post->post_type ) as $field ) {
				$raw                = get_post_meta( $post->ID, (string) $values->meta_key( $field ), true );
				$out[ $field->key ] = '' === $raw ? null : $raw;
			}
		}

		return $out;
	}

	/**
	 * A field value as one cell.
	 *
	 * @param mixed $value Value.
	 */
	public static function field_cell( $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( is_array( $value ) ) {
			return implode( self::LIST_SEPARATOR, array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
		}

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A post's term names in one taxonomy.
	 *
	 * @param int    $post_id  Post.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function terms( int $post_id, string $taxonomy ): string {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return '';
		}
		$terms = get_the_terms( $post_id, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return '';
		}

		return implode( self::LIST_SEPARATOR, array_map( static fn( WP_Term $term ): string => $term->name, $terms ) );
	}

	/**
	 * Split a list cell.
	 *
	 * @param string $cell Cell.
	 * @return list<string>
	 */
	public static function split( string $cell ): array {
		$parts = preg_split( '/\s*\|\s*/', trim( $cell ) );

		return array_values( array_filter( array_map( 'trim', false === $parts ? array() : $parts ), static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * A post date as ISO 8601 with the site's offset, or ''.
	 *
	 * @param WP_Post $post  Post.
	 * @param string  $field `date` or `modified`.
	 * @phpstan-param 'date'|'modified' $field
	 */
	private static function date( WP_Post $post, string $field ): string {
		$date = get_post_datetime( $post, $field );

		return false === $date ? '' : $date->format( 'c' );
	}
}
