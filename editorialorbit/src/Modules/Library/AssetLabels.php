<?php
/**
 * Labels on assets (EO-LIB-003): label types whose `object_types` include `attachment`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use WP_Term;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON.

/**
 * Label types enabled for attachments in Settings › Fields & labels register their taxonomy on
 * `attachment` already (LabelTypeRegistry). This class reads and sets them, keeps the
 * `missing_labels` flag for types "required at upload" and adds the list-view badge.
 */
class AssetLabels {

	/**
	 * Build it.
	 *
	 * @param LabelTypeRegistry   $types  Label types.
	 * @param AssetMetaRepository $assets Asset meta.
	 */
	public function __construct( private LabelTypeRegistry $types, private AssetMetaRepository $assets ) {}

	/**
	 * Hook in.
	 */
	public function boot(): void {
		add_action( 'add_attachment', array( $this, 'flag_upload' ), 20 );
		add_action( 'set_object_terms', array( $this, 'terms_changed' ), 10, 4 );
		add_filter( 'manage_media_columns', array( $this, 'columns' ) );
		add_action( 'manage_media_custom_column', array( $this, 'column' ), 10, 2 );
	}

	/**
	 * Label types that apply to attachments.
	 *
	 * @return list<LabelType>
	 */
	public function types(): array {
		return array_values( array_filter( $this->types->all( 'attachment' ), static fn( LabelType $type ): bool => taxonomy_exists( $type->taxonomy ) ) );
	}

	/**
	 * Labels on an asset: `[{type, taxonomy, name, terms:[{id, name}]}]`.
	 *
	 * @param int $attachment_id Attachment.
	 * @return list<array{type: string, taxonomy: string, name: string, terms: list<array{id: int, name: string}>}>
	 */
	public function labels_of( int $attachment_id ): array {
		$out = array();
		foreach ( $this->types() as $type ) {
			$terms = wp_get_object_terms( $attachment_id, $type->taxonomy );
			$out[] = array(
				'type'     => $type->slug,
				'taxonomy' => $type->taxonomy,
				'name'     => $type->name,
				'terms'    => array_values(
					array_map(
						static fn( WP_Term $term ): array => array(
							'id'   => (int) $term->term_id,
							'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
						),
						array_filter( is_array( $terms ) ? $terms : array(), static fn( $term ): bool => $term instanceof WP_Term )
					)
				),
			);
		}

		return $out;
	}

	/**
	 * Set labels: taxonomy => term IDs. A taxonomy not enabled for attachments is refused (TC-LIB-003d).
	 *
	 * @param int                 $attachment_id Attachment.
	 * @param array<mixed, mixed> $labels        Taxonomy => term IDs.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	public function set( int $attachment_id, array $labels ): void {
		$allowed = array();
		foreach ( $this->types() as $type ) {
			$allowed[ $type->taxonomy ] = $type;
		}

		foreach ( $labels as $taxonomy => $ids ) {
			$taxonomy = (string) $taxonomy;
			if ( ! isset( $allowed[ $taxonomy ] ) || ! is_array( $ids ) ) {
				/* translators: %s: label type taxonomy. */
				$message = sprintf( __( 'Labels of type %s can\'t be used on files.', 'editorialorbit' ), $taxonomy );
				throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( 'labels' => $message ) ) );
			}
			$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
			foreach ( $ids as $id ) {
				$term = get_term( $id, $taxonomy );
				if ( ! $term instanceof WP_Term ) {
					$message = __( 'One of these labels doesn\'t exist.', 'editorialorbit' );
					throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( 'labels' => $message ) ) );
				}
			}
			if ( $allowed[ $taxonomy ]->single_value && count( $ids ) > 1 ) {
				$message = __( 'Choose one label of this type.', 'editorialorbit' );
				throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( 'labels' => $message ) ) );
			}
		}

		foreach ( $labels as $taxonomy => $ids ) {
			wp_set_object_terms( $attachment_id, array_map( 'intval', (array) $ids ), (string) $taxonomy, false );
		}
		$this->refresh( $attachment_id );
	}

	/**
	 * Whether a required-at-upload label is missing.
	 *
	 * @param int $attachment_id Attachment.
	 */
	public function is_missing( int $attachment_id ): bool {
		foreach ( $this->types() as $type ) {
			if ( ! $type->required_at_upload ) {
				continue;
			}
			$terms = wp_get_object_terms( $attachment_id, $type->taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_array( $terms ) || array() === $terms ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Recompute and store the flag.
	 *
	 * @param int $attachment_id Attachment.
	 */
	public function refresh( int $attachment_id ): void {
		$missing = $this->is_missing( $attachment_id ) ? 1 : 0;
		$row     = $this->assets->find( $attachment_id );
		if ( null === $row && 0 === $missing ) {
			return;
		}
		if ( null === $row || (int) $row['missing_labels'] !== $missing ) {
			$this->assets->upsert( $attachment_id, array( 'missing_labels' => $missing ) );
		}
	}

	/**
	 * `add_attachment`: the upload succeeds; a missing required label only flags it.
	 *
	 * @param mixed $attachment_id Attachment.
	 */
	public function flag_upload( $attachment_id ): void {
		if ( is_numeric( $attachment_id ) ) {
			$this->refresh( (int) $attachment_id );
		}
	}

	/**
	 * `set_object_terms`: setting a label clears the flag.
	 *
	 * @param mixed $object_id Object.
	 * @param mixed $terms     Terms.
	 * @param mixed $tt_ids    Term taxonomy IDs.
	 * @param mixed $taxonomy  Taxonomy.
	 */
	public function terms_changed( $object_id, $terms, $tt_ids, $taxonomy ): void {
		unset( $terms, $tt_ids );
		if ( ! is_numeric( $object_id ) || ! is_string( $taxonomy ) || 'attachment' !== get_post_type( (int) $object_id ) ) {
			return;
		}
		foreach ( $this->types() as $type ) {
			if ( $type->taxonomy === $taxonomy && $type->required_at_upload ) {
				$this->refresh( (int) $object_id );
				return;
			}
		}
	}

	/**
	 * `manage_media_columns`: a Labels column in the list view.
	 *
	 * @param mixed $columns Columns.
	 * @return mixed
	 */
	public function columns( $columns ) {
		if ( ! is_array( $columns ) || array() === $this->types() ) {
			return $columns;
		}
		$columns['eorb_labels'] = __( 'Labels', 'editorialorbit' );

		return $columns;
	}

	/**
	 * `manage_media_custom_column`: labels plus the "Missing labels" badge (text, not only colour).
	 *
	 * @param mixed $column        Column.
	 * @param mixed $attachment_id Attachment.
	 */
	public function column( $column, $attachment_id ): void {
		if ( 'eorb_labels' !== $column || ! is_numeric( $attachment_id ) ) {
			return;
		}
		$names = array();
		foreach ( $this->labels_of( (int) $attachment_id ) as $type ) {
			foreach ( $type['terms'] as $term ) {
				$names[] = $term['name'];
			}
		}
		echo esc_html( implode( ', ', $names ) );

		$row = $this->assets->find( (int) $attachment_id );
		if ( null !== $row && 1 === (int) $row['missing_labels'] ) {
			echo ' <span class="eo-media-badge eo-media-badge--warning">' . esc_html__( 'Missing labels', 'editorialorbit' ) . '</span>';
		}
	}
}
// phpcs:enable
