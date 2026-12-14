<?php
/**
 * Label types and their terms (importer-bundle.md §4.6, M2-T11).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Modules\Import\IdMap;
use EditorialOrbit\Modules\Import\ImportContext;
use WP_Term;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Each bundle label type becomes an `eorb_label_types` row with its taxonomy (or maps onto
 * `map_to_taxonomy`); a type whose slug the site already has is matched instead of created.
 * Terms are created in the type's taxonomy (parents first) and mapped as entity `label_terms`.
 */
final class LabelsImporter extends AbstractImporter {

	/**
	 * Build it.
	 *
	 * @param LabelTypeRepository $types    Label type rows.
	 * @param LabelTypeRegistry   $registry Label type rules and taxonomies.
	 */
	public function __construct( private LabelTypeRepository $types, private LabelTypeRegistry $registry ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'labels';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function exists( int $local_id ): bool {
		return null !== $this->types->find( $local_id );
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function fingerprint( int $local_id ): ?array {
		$type = $this->types->find( $local_id );

		return null === $type ? null : array(
			'name'         => $type->name,
			'helper_text'  => $type->helper_text,
			'single_value' => $type->single_value,
		);
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file.
	 * @param ImportContext        $context Run.
	 */
	public function import( array $record, string $file, ImportContext $context ): void {
		$this->guard(
			$context,
			$record,
			$file,
			function () use ( $record, $file, $context ): void {
				$decision = $this->decide( $record, $context );
				$action   = $decision['action'];
				$type     = null === $decision['local_id'] ? null : $this->types->find( $decision['local_id'] );

				if ( self::CREATE === $action ) {
					$type = $this->adopt_or_create( $record, $context );
				} elseif ( self::UPDATE === $action && null !== $type ) {
					$type = $this->registry->update( $type->id, $this->input( $record, false ) );
				} elseif ( self::CONFLICT === $action && null !== $type ) {
					$this->conflicted( $context, $record, $type->id );
				}

				if ( null === $type ) {
					throw new ImportFailure( 'eorb_import_failed', __( 'The label type could not be saved.', 'editorialorbit' ) );
				}

				$this->counted( $context, $action );
				if ( self::CREATE === $action || self::UPDATE === $action ) {
					$this->remember( $context, $record, 'label_type', $type->id, $decision['source_hash'] );
				}

				$this->terms( $record, $file, $type, $context );
			}
		);
	}

	/**
	 * Match a type with the same slug, else create one.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	private function adopt_or_create( array $record, ImportContext $context ): LabelType {
		$slug = self::slug( (string) ( $record['slug'] ?? '' ) );
		$this->types->flush(); // Another process may have changed the types since this request read them.
		foreach ( $this->types->all() as $existing ) {
			if ( $existing->slug === $slug ) {
				return $existing;
			}
		}

		$input         = $this->input( $record, true );
		$input['slug'] = $slug;
		$map           = self::str( $record['map_to_taxonomy'] ?? null );
		if ( null !== $map && taxonomy_exists( $map ) && null === $this->registry->mapping_problem( $map ) ) {
			$input['map_taxonomy'] = $map;
		} elseif ( null !== $map ) {
			/* translators: 1: label type name, 2: taxonomy name. */
			$context->report->notice( sprintf( __( 'Label type "%1$s" couldn\'t use the taxonomy "%2$s", so it has its own.', 'editorialorbit' ), (string) $record['name'], $map ) );
		}

		$type = $this->registry->create( $input );
		if ( ! empty( $record['is_protected'] ) ) {
			$this->types->update( $type->id, array( 'is_protected' => true ) );
			$type = $this->types->find( $type->id ) ?? $type;
		}

		return $type;
	}

	/**
	 * Request fields for the registry.
	 *
	 * @param array<string, mixed> $record   Record.
	 * @param bool                 $creating Creating (object types and flags too).
	 * @return array<string, mixed>
	 */
	private function input( array $record, bool $creating ): array {
		$input = array(
			'name'         => mb_substr( sanitize_text_field( (string) $record['name'] ), 0, LabelTypeRegistry::NAME_MAX ),
			'helper_text'  => mb_substr( sanitize_text_field( (string) ( $record['helper_text'] ?? '' ) ), 0, LabelTypeRegistry::HELPER_MAX ),
			'single_value' => ! empty( $record['single_value'] ),
		);
		if ( $creating ) {
			$input['required_at_upload'] = ! empty( $record['required_at_upload'] );
			$input['object_types']       = self::object_types( (array) ( $record['object_types'] ?? array() ) );
		}

		return $input;
	}

	/**
	 * Object types that exist here (post types, `task`, `campaign`).
	 *
	 * @param array<int, mixed> $types From the bundle.
	 * @return list<string>
	 */
	private static function object_types( array $types ): array {
		$out = array();
		foreach ( $types as $type ) {
			$type = is_string( $type ) ? $type : '';
			if ( in_array( $type, LabelType::OWN_OBJECT_TYPES, true ) || ( '' !== $type && post_type_exists( $type ) ) ) {
				$out[] = $type;
			}
		}

		return array() === $out ? array( 'post', 'task' ) : array_values( array_unique( $out ) );
	}

	/**
	 * A slug the site accepts (1–23 lower-case letters, numbers or underscores).
	 *
	 * @param string $slug From the bundle.
	 */
	public static function slug( string $slug ): string {
		$slug = (string) preg_replace( '/[^a-z0-9_]+/', '_', strtolower( $slug ) );
		$slug = substr( trim( $slug, '_' ), 0, 23 );

		return '' === $slug ? 'imported' : $slug;
	}

	/**
	 * Import the type's terms, parents first.
	 *
	 * @param array<string, mixed> $record  Label type record.
	 * @param string               $file    Bundle file.
	 * @param LabelType            $type    Local type.
	 * @param ImportContext        $context Run.
	 */
	private function terms( array $record, string $file, LabelType $type, ImportContext $context ): void {
		if ( ! taxonomy_exists( $type->taxonomy ) ) {
			$this->registry->register_taxonomy( $type );
		}

		$terms = array_values( array_filter( (array) ( $record['terms'] ?? array() ), 'is_array' ) );
		$order = self::parents_first( $terms );

		foreach ( $order as $term ) {
			$source_id = (string) ( $term['source_id'] ?? '' );
			$hash      = IdMap::hash( $term );
			$row       = $context->map->find( $context->platform(), 'label_terms', $source_id );
			$existing  = null === $row ? null : get_term( $row['local_id'], $type->taxonomy );

			try {
				if ( null !== $row && $existing instanceof WP_Term ) {
					if ( hash_equals( $row['source_hash'], $hash ) ) {
						$context->report->count( 'label_terms', 'skipped' );
						continue;
					}
					$edited = null !== $row['local_hash'] && IdMap::hash( array( 'name' => $existing->name ) ) !== $row['local_hash'];
					if ( $edited && ! $context->overwrite() ) {
						$context->report->conflict( 'label_terms', $source_id, (int) $existing->term_id );
						continue;
					}
					wp_update_term( (int) $existing->term_id, $type->taxonomy, array( 'name' => (string) $term['name'] ) );
					$term_id = (int) $existing->term_id;
					$context->report->count( 'label_terms', 'updated' );
				} else {
					$term_id = $this->create_term( $term, $type, $context );
					$context->report->count( 'label_terms', 'created' );
				}
				$name = get_term( $term_id, $type->taxonomy );
				$context->map->put( $context->platform(), 'label_terms', $source_id, 'term', $term_id, $hash, IdMap::hash( array( 'name' => $name instanceof WP_Term ? $name->name : (string) $term['name'] ) ), $context->run->id );
			} catch ( ImportFailure $failure ) {
				$context->report->fail( 'label_terms', $source_id, $failure->failure_code, $failure->getMessage(), $file );
			}
		}
	}

	/**
	 * Create a term (or match one with the same slug).
	 *
	 * @param array<string, mixed> $term    Bundle term.
	 * @param LabelType            $type    Type.
	 * @param ImportContext        $context Run.
	 * @throws ImportFailure When WordPress refuses it.
	 */
	private function create_term( array $term, LabelType $type, ImportContext $context ): int {
		$slug     = sanitize_title( (string) ( $term['slug'] ?? $term['name'] ) );
		$existing = get_term_by( 'slug', $slug, $type->taxonomy );
		if ( $existing instanceof WP_Term ) {
			return (int) $existing->term_id;
		}

		$parent = $context->local( 'label_terms', $term['parent_source_id'] ?? null ) ?? 0;
		$result = wp_insert_term(
			(string) $term['name'],
			$type->taxonomy,
			array(
				'slug'   => $slug,
				'parent' => is_taxonomy_hierarchical( $type->taxonomy ) ? $parent : 0,
			)
		);
		if ( is_wp_error( $result ) ) {
			$existing_id = $result->get_error_data( 'term_exists' );
			if ( is_numeric( $existing_id ) ) {
				return (int) $existing_id;
			}
			throw new ImportFailure( 'eorb_term_failed', $result->get_error_message() );
		}

		return (int) $result['term_id'];
	}

	/**
	 * Terms ordered so parents come before children.
	 *
	 * @param list<array<string, mixed>> $terms Terms.
	 * @return list<array<string, mixed>>
	 */
	private static function parents_first( array $terms ): array {
		$by_id = array();
		foreach ( $terms as $term ) {
			$by_id[ (string) ( $term['source_id'] ?? '' ) ] = $term;
		}
		$depth = static function ( array $term ) use ( $by_id ): int {
			$depth  = 0;
			$parent = $term['parent_source_id'] ?? null;
			while ( is_string( $parent ) && isset( $by_id[ $parent ] ) && $depth < 50 ) {
				++$depth;
				$parent = $by_id[ $parent ]['parent_source_id'] ?? null;
			}
			return $depth;
		};
		$keyed = array();
		foreach ( $terms as $index => $term ) {
			$keyed[] = array( $depth( $term ), $index, $term );
		}
		usort( $keyed, static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );

		return array_map( static fn( array $row ): array => $row[2], $keyed );
	}
}
