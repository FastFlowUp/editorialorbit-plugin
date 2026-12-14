<?php
/**
 * Folder rules: names unique per level, up to 5 levels, deleting moves files up (EO-LIB-001, EO-LIB-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Folders;

use EditorialOrbit\Core\Rest\RestError;
use WP_Term;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON.

/**
 * Folders are terms of `eorb_folder`; an attachment is in at most one (LIB rule 2). Files are
 * never moved or renamed on disk (LIB rule 1).
 *
 * @phpstan-type Folder array{id: int, name: string, parent: int, count: int, count_with_children: int}
 */
class FolderService {

	public const MAX_DEPTH = 5;
	public const MAX_MOVE  = 500;
	public const MAX_NAME  = 100;

	/**
	 * Every folder as a flat list, parents before children, with counts.
	 *
	 * @return list<Folder>
	 */
	public function tree(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => FolderTaxonomy::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}

		$by_parent = array();
		$direct    = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof WP_Term ) {
				$by_parent[ $term->parent ][] = $term;
				$direct[ $term->term_id ]     = (int) $term->count;
			}
		}

		$total = function ( int $id ) use ( &$total, $by_parent, $direct ): int {
			$sum = $direct[ $id ] ?? 0;
			foreach ( $by_parent[ $id ] ?? array() as $child ) {
				$sum += $total( $child->term_id );
			}
			return $sum;
		};

		$out  = array();
		$walk = function ( int $parent ) use ( &$walk, &$out, $by_parent, $total ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- descriptive parameter name.
			foreach ( $by_parent[ $parent ] ?? array() as $term ) {
				$out[] = $this->shape( $term, $total( $term->term_id ) );
				$walk( $term->term_id );
			}
		};
		$walk( 0 );

		return $out;
	}

	/**
	 * One folder, or null.
	 *
	 * @param int $id Term ID.
	 */
	public function find( int $id ): ?WP_Term {
		$term = $id > 0 ? get_term( $id, FolderTaxonomy::TAXONOMY ) : null;

		return $term instanceof WP_Term ? $term : null;
	}

	/**
	 * Create a folder.
	 *
	 * @param string $name   Name.
	 * @param int    $parent Parent folder, 0 for the top level.
	 * @return Folder
	 * @throws RestError `400 eorb_folder_exists`, `400 eorb_folder_depth`, `400 rest_invalid_param`.
	 */
	public function create( string $name, int $parent = 0 ): array { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- descriptive parameter name.
		$name = $this->clean_name( $name );
		if ( $parent > 0 && null === $this->find( $parent ) ) {
			throw new RestError( 'rest_invalid_param', __( 'That parent folder doesn\'t exist.', 'editorialorbit' ), 400, array( 'params' => array( 'parent' => __( 'That parent folder doesn\'t exist.', 'editorialorbit' ) ) ) );
		}
		if ( $parent > 0 && $this->depth( $parent ) >= self::MAX_DEPTH ) {
			throw $this->too_deep();
		}
		$this->assert_unique( $name, $parent, 0 );

		$result = wp_insert_term( $name, FolderTaxonomy::TAXONOMY, array( 'parent' => $parent ) );
		if ( is_wp_error( $result ) ) {
			throw new RestError( 'eorb_folder_exists', $result->get_error_message(), 400 );
		}

		return $this->shape_id( (int) $result['term_id'] );
	}

	/**
	 * Rename or move a folder.
	 *
	 * @param int         $id     Folder.
	 * @param string|null $name   New name.
	 * @param int|null    $parent New parent.
	 * @return Folder
	 * @throws RestError As create(), plus `404`.
	 */
	public function update( int $id, ?string $name, ?int $parent ): array { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- descriptive parameter name.
		$term = $this->find( $id );
		if ( null === $term ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that folder.', 'editorialorbit' ), 404 );
		}

		$name   = null === $name ? $term->name : $this->clean_name( $name );
		$parent = null === $parent ? (int) $term->parent : $parent;

		if ( $parent > 0 ) {
			if ( null === $this->find( $parent ) || $parent === $id || in_array( $parent, $this->descendants( $id ), true ) ) {
				throw new RestError( 'rest_invalid_param', __( 'A folder can\'t go inside itself.', 'editorialorbit' ), 400, array( 'params' => array( 'parent' => __( 'A folder can\'t go inside itself.', 'editorialorbit' ) ) ) );
			}
			if ( $this->depth( $parent ) + $this->height( $id ) > self::MAX_DEPTH ) {
				throw $this->too_deep();
			}
		}
		$this->assert_unique( $name, $parent, $id );

		$result = wp_update_term(
			$id,
			FolderTaxonomy::TAXONOMY,
			array(
				'name'   => $name,
				'parent' => $parent,
			)
		);
		if ( is_wp_error( $result ) ) {
			throw new RestError( 'eorb_folder_exists', $result->get_error_message(), 400 );
		}

		return $this->shape_id( $id );
	}

	/**
	 * Delete a folder: its files move to the parent (or Unfiled), its subfolders move up.
	 *
	 * @param int $id Folder.
	 * @return array{deleted: bool, moved: int}
	 * @throws RestError `404`.
	 */
	public function delete( int $id ): array {
		$term = $this->find( $id );
		if ( null === $term ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that folder.', 'editorialorbit' ), 404 );
		}

		$ids   = $this->attachments_in( $id );
		$moved = $this->assign( $ids, (int) $term->parent );
		wp_delete_term( $id, FolderTaxonomy::TAXONOMY );

		return array(
			'deleted' => true,
			'moved'   => $moved,
		);
	}

	/**
	 * Move attachments into a folder (0 = Unfiled).
	 *
	 * @param array<int, int> $ids       Attachments.
	 * @param int             $folder_id Folder.
	 * @return array{moved: int, counts: array<int, int>}
	 * @throws RestError `400` for too many IDs or an unknown folder.
	 */
	public function move( array $ids, int $folder_id ): array {
		if ( count( $ids ) > self::MAX_MOVE ) {
			/* translators: %d: most files. */
			throw new RestError( 'rest_invalid_param', sprintf( __( 'Move up to %d files at a time.', 'editorialorbit' ), self::MAX_MOVE ), 400, array( 'params' => array( 'ids' => sprintf( __( 'Move up to %d files at a time.', 'editorialorbit' ), self::MAX_MOVE ) ) ) ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- same string as above.
		}
		if ( $folder_id > 0 && null === $this->find( $folder_id ) ) {
			throw new RestError( 'rest_invalid_param', __( 'That folder doesn\'t exist.', 'editorialorbit' ), 400, array( 'params' => array( 'folder_id' => __( 'That folder doesn\'t exist.', 'editorialorbit' ) ) ) );
		}

		$valid = array_values(
			array_filter(
				array_unique( array_map( 'intval', $ids ) ),
				static fn( int $id ): bool => 'attachment' === get_post_type( $id )
			)
		);

		$moved  = $this->assign( $valid, $folder_id );
		$counts = array();
		foreach ( $this->tree() as $folder ) {
			$counts[ $folder['id'] ] = $folder['count'];
		}

		return array(
			'moved'  => $moved,
			'counts' => $counts,
		);
	}

	/**
	 * The folder of an attachment, or 0.
	 *
	 * @param int $attachment_id Attachment.
	 */
	public function folder_of( int $attachment_id ): int {
		$terms = wp_get_object_terms( $attachment_id, FolderTaxonomy::TAXONOMY, array( 'fields' => 'ids' ) );

		return is_array( $terms ) && array() !== $terms ? (int) $terms[0] : 0;
	}

	/**
	 * A folder and every folder under it.
	 *
	 * @param int $id Folder.
	 * @return list<int>
	 */
	public function with_descendants( int $id ): array {
		return array_merge( array( $id ), $this->descendants( $id ) );
	}

	/**
	 * Level of a folder: 1 at the top.
	 *
	 * @param int $id Folder.
	 */
	public function depth( int $id ): int {
		return count( get_ancestors( $id, FolderTaxonomy::TAXONOMY, 'taxonomy' ) ) + 1;
	}

	/**
	 * Path for people, e.g. "Campaigns › Q4 Launch".
	 *
	 * @param int $id Folder.
	 */
	public function path( int $id ): string {
		$names = array();
		foreach ( array_reverse( get_ancestors( $id, FolderTaxonomy::TAXONOMY, 'taxonomy' ) ) as $ancestor ) {
			$term = $this->find( (int) $ancestor );
			if ( null !== $term ) {
				$names[] = $term->name;
			}
		}
		$term = $this->find( $id );
		if ( null !== $term ) {
			$names[] = $term->name;
		}

		return implode( ' › ', $names );
	}

	/**
	 * Set the folder of attachments.
	 *
	 * @param array<int, int> $ids       Attachments.
	 * @param int             $folder_id Folder, 0 = none.
	 */
	private function assign( array $ids, int $folder_id ): int {
		$moved = 0;
		foreach ( $ids as $id ) {
			$result = wp_set_object_terms( $id, $folder_id > 0 ? array( $folder_id ) : array(), FolderTaxonomy::TAXONOMY, false );
			if ( ! is_wp_error( $result ) ) {
				++$moved;
			}
		}
		if ( $moved > 0 ) {
			clean_term_cache( array(), FolderTaxonomy::TAXONOMY );
		}

		return $moved;
	}

	/**
	 * Attachments directly in a folder.
	 *
	 * @param int $id Folder.
	 * @return list<int>
	 */
	private function attachments_in( int $id ): array {
		$ids = get_objects_in_term( $id, FolderTaxonomy::TAXONOMY );

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * Every folder under one.
	 *
	 * @param int $id Folder.
	 * @return list<int>
	 */
	private function descendants( int $id ): array {
		$children = get_term_children( $id, FolderTaxonomy::TAXONOMY );

		return is_array( $children ) ? array_map( 'intval', $children ) : array();
	}

	/**
	 * Levels in a folder's subtree, counting itself (1 for a leaf).
	 *
	 * @param int $id Folder.
	 */
	private function height( int $id ): int {
		$base = $this->depth( $id );
		$max  = $base;
		foreach ( $this->descendants( $id ) as $child ) {
			$max = max( $max, $this->depth( $child ) );
		}

		return $max - $base + 1;
	}

	/**
	 * Trim and check a name.
	 *
	 * @param string $name Name.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function clean_name( string $name ): string {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name || mb_strlen( $name ) > self::MAX_NAME ) {
			/* translators: %d: most characters. */
			$message = sprintf( __( 'Enter a name of up to %d characters.', 'editorialorbit' ), self::MAX_NAME );
			throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( 'name' => $message ) ) );
		}

		return $name;
	}

	/**
	 * Refuse a name that a sibling already has (case-insensitive).
	 *
	 * @param string $name    Name.
	 * @param int    $parent  Parent.
	 * @param int    $exclude Folder being renamed.
	 * @throws RestError `400 eorb_folder_exists`.
	 */
	private function assert_unique( string $name, int $parent, int $exclude ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- descriptive parameter name.
		$siblings = get_terms(
			array(
				'taxonomy'   => FolderTaxonomy::TAXONOMY,
				'hide_empty' => false,
				'parent'     => $parent,
			)
		);
		foreach ( is_array( $siblings ) ? $siblings : array() as $sibling ) {
			if ( $sibling instanceof WP_Term && $sibling->term_id !== $exclude && 0 === strcasecmp( $sibling->name, $name ) ) {
				throw new RestError( 'eorb_folder_exists', __( 'A folder with this name is already here. Choose another name.', 'editorialorbit' ), 400 );
			}
		}
	}

	/**
	 * `400 eorb_folder_depth`.
	 */
	private function too_deep(): RestError {
		/* translators: %d: most levels. */
		return new RestError( 'eorb_folder_depth', sprintf( __( 'Folders can go %d levels deep.', 'editorialorbit' ), self::MAX_DEPTH ), 400 );
	}

	/**
	 * Shape a folder by ID.
	 *
	 * @param int $id Folder.
	 * @return Folder
	 */
	private function shape_id( int $id ): array {
		clean_term_cache( $id, FolderTaxonomy::TAXONOMY );
		foreach ( $this->tree() as $folder ) {
			if ( $folder['id'] === $id ) {
				return $folder;
			}
		}
		$term = $this->find( $id );

		return null === $term ? array(
			'id'                  => $id,
			'name'                => '',
			'parent'              => 0,
			'count'               => 0,
			'count_with_children' => 0,
		) : $this->shape( $term, (int) $term->count );
	}

	/**
	 * Public shape.
	 *
	 * @param WP_Term $term  Term.
	 * @param int     $total Count with subfolders.
	 * @return Folder
	 */
	private function shape( WP_Term $term, int $total ): array {
		return array(
			'id'                  => (int) $term->term_id,
			'name'                => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
			'parent'              => (int) $term->parent,
			'count'               => (int) $term->count,
			'count_with_children' => $total,
		);
	}
}
// phpcs:enable
