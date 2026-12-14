<?php
/**
 * Put imported labels on tasks, campaigns and files.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Modules\Import\ImportContext;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * A record's `labels` (type slug → term source IDs) become terms: on the linked post or the
 * attachment through WordPress, on a campaign or a task without a post through
 * `eorb_object_terms` (as TaskLabels and CampaignLabels write them).
 */
final class LabelWriter {

	/**
	 * Write labels.
	 *
	 * @param array<string, mixed> $labels      Type slug → term source IDs.
	 * @param string               $object_type `task`, `campaign` or `attachment`.
	 * @param int                  $object_id   Task, campaign or attachment ID.
	 * @param int|null             $post_id     Linked post of a task.
	 * @param ImportContext        $context     Run.
	 */
	public static function write( array $labels, string $object_type, int $object_id, ?int $post_id, ImportContext $context ): void {
		if ( array() === $labels || ! $context->has( LabelTypeRepository::class ) ) {
			return;
		}

		$types = array();
		foreach ( $context->get( LabelTypeRepository::class )->all() as $type ) {
			$types[ $type->slug ] = $type;
		}

		foreach ( $labels as $slug => $term_ids ) {
			$type = $types[ LabelsImporter::slug( (string) $slug ) ] ?? null;
			if ( ! $type instanceof LabelType || ! taxonomy_exists( $type->taxonomy ) ) {
				continue;
			}

			$terms = array();
			foreach ( (array) $term_ids as $source_id ) {
				$term_id = $context->local( 'label_terms', is_scalar( $source_id ) ? (string) $source_id : null );
				$term    = null === $term_id ? null : get_term( $term_id, $type->taxonomy );
				if ( $term instanceof WP_Term ) {
					$terms[] = $term;
				}
			}
			if ( array() === $terms ) {
				continue;
			}
			if ( $type->single_value && count( $terms ) > 1 ) {
				$terms = array_slice( $terms, 0, 1 );
			}

			if ( 'attachment' === $object_type ) {
				wp_set_object_terms( $object_id, array_map( static fn( WP_Term $term ): int => (int) $term->term_id, $terms ), $type->taxonomy, false );
			} elseif ( 'task' === $object_type && null !== $post_id ) {
				wp_set_object_terms( $post_id, array_map( static fn( WP_Term $term ): int => (int) $term->term_id, $terms ), $type->taxonomy, false );
			} elseif ( $context->has( ObjectTermsRepository::class ) ) {
				$context->get( ObjectTermsRepository::class )->set( $object_type, $object_id, $type->taxonomy, array_map( static fn( WP_Term $term ): int => (int) $term->term_taxonomy_id, $terms ) );
			}
		}
	}
}
