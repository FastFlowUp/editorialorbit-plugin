<?php
/**
 * The `_editorialorbit` JSON Feed extension (feeds.md §5, EO-FEED-003).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds;

use EditorialOrbit\Core\Fields\Field;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Labels (term slugs by label type) and custom field values (custom fields on the post, EO-SET-019) that
 * are marked "Include in feeds", or chosen by a custom feed. Never briefs, comments, workflow
 * state, assignees or analytics.
 */
class Extension {

	public const ABOUT = 'https://editorialorbit.com/docs/json-feed-extension/v1';

	/**
	 * Build the extension builder.
	 *
	 * @param FeedRepository           $repo   Lookups.
	 * @param LabelTypeRepository|null $labels Label types.
	 * @param FieldRepository|null     $fields Custom fields.
	 * @param FieldValues|null         $values Field values.
	 */
	public function __construct(
		private FeedRepository $repo,
		private ?LabelTypeRepository $labels = null,
		private ?FieldRepository $fields = null,
		private ?FieldValues $values = null
	) {
	}

	/**
	 * Label type slugs marked "Include in feeds".
	 *
	 * @return list<string>
	 */
	public function marked_labels(): array {
		if ( null === $this->labels ) {
			return array();
		}

		return array_values( array_map( static fn( LabelType $type ): string => $type->slug, array_filter( $this->labels->all(), static fn( LabelType $type ): bool => $type->include_in_feeds ) ) );
	}

	/**
	 * Custom field keys marked "Include in feeds".
	 *
	 * @return list<string>
	 */
	public function marked_fields(): array {
		if ( null === $this->fields ) {
			return array();
		}

		return array_values( array_map( static fn( Field $field ): string => $field->key, array_filter( $this->fields->all(), static fn( Field $field ): bool => $field->include_in_feeds && $field->is_active ) ) );
	}

	/**
	 * The labels and fields of a post.
	 *
	 * @param WP_Post $post         Post.
	 * @param array   $label_types Label type slugs to output.
	 * @phpstan-param list<string> $label_types
	 * @param array   $field_keys  Field keys to output.
	 * @phpstan-param list<string> $field_keys
	 * @return array{labels: array<string, list<string>>, fields: array<string, mixed>}
	 */
	public function values( WP_Post $post, array $label_types, array $field_keys ): array {
		$labels = array();
		if ( array() !== $label_types && null !== $this->labels ) {
			foreach ( $this->labels->all() as $type ) {
				if ( ! in_array( $type->slug, $label_types, true ) || '' === $type->taxonomy || ! taxonomy_exists( $type->taxonomy ) ) {
					continue;
				}
				$terms                 = get_the_terms( $post, $type->taxonomy );
				$labels[ $type->slug ] = is_array( $terms ) ? array_values( array_map( static fn( $term ): string => (string) $term->slug, $terms ) ) : array();
			}
		}

		$fields = array();
		if ( array() !== $field_keys && null !== $this->fields && null !== $this->values ) {
			$task = $this->repo->task_for_post( $post->ID );
			foreach ( $this->fields->all() as $field ) {
				if ( ! $field->is_active || ! in_array( $field->key, $field_keys, true ) ) {
					continue;
				}
				// Values are custom fields on the post (EO-SET-019), so a post without a task
				// still has them.
				$value = $this->values->value_of( $field, 'task', null === $task ? 0 : $task['id'], $post->ID );
				$value = self::scalar( $field, $value );
				if ( null !== $value ) {
					$fields[ $field->key ] = $value;
				}
			}
		}

		return array(
			'labels' => $labels,
			'fields' => $fields,
		);
	}

	/**
	 * The `_editorialorbit` object for the site feed, or null when nothing is marked.
	 *
	 * @param WP_Post $post             Post.
	 * @param bool    $expose_campaigns Whether `campaign` is added.
	 * @param string  $image_alt        Alt text of the item's image ('' when there is no image).
	 * @param bool    $has_image        Whether the item has an image.
	 * @return array<string, mixed>|null
	 */
	public function for_site_feed( WP_Post $post, bool $expose_campaigns, string $image_alt, bool $has_image ): ?array {
		$label_types = $this->marked_labels();
		$field_keys  = $this->marked_fields();
		$values      = $this->values( $post, $label_types, $field_keys );

		$ext = array( 'about' => self::ABOUT );
		if ( array() !== $label_types ) {
			$ext['labels'] = (object) $values['labels'];
		}
		if ( array() !== $field_keys ) {
			$ext['fields'] = (object) $values['fields'];
		}
		if ( $expose_campaigns ) {
			$task     = $this->repo->task_for_post( $post->ID );
			$campaign = null === $task || null === $task['campaign_id'] ? null : $this->repo->campaign( $task['campaign_id'] );
			if ( null !== $campaign ) {
				$ext['campaign'] = $campaign;
			}
		}
		if ( $has_image ) {
			$ext['image_alt'] = $image_alt;
		}

		/**
		 * Filters the `_editorialorbit` extension of one item (EO-FEED-003). Keys stay under it.
		 *
		 * @param array   $ext  Extension object.
		 * @param WP_Post $post Post.
		 */
		$filtered = apply_filters( 'eorb_feed_extension', $ext, $post );
		/**
		 * A callback may return anything.
		 *
		 * @var mixed $filtered
		 */
		$ext = is_array( $filtered ) ? $filtered : $ext;

		// Only `about` (and nothing marked): omit entirely.
		return count( $ext ) <= 1 ? null : $ext;
	}

	/**
	 * A field value as output: scalars, lists of strings, image fields as the attachment URL.
	 *
	 * @param Field $field Field.
	 * @param mixed $value Stored value.
	 * @return string|int|float|bool|list<string>|null
	 */
	private static function scalar( Field $field, $value ) {
		if ( null === $value || '' === $value || array() === $value ) {
			return null;
		}
		if ( Field::IMAGE === $field->type ) {
			$id  = is_array( $value ) ? (int) ( $value['id'] ?? 0 ) : (int) $value;
			$url = $id > 0 ? wp_get_attachment_url( $id ) : false;

			return is_string( $url ) && '' !== $url ? $url : null;
		}
		if ( is_array( $value ) ) {
			return array_values( array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
		}

		return is_scalar( $value ) ? $value : null;
	}
}
