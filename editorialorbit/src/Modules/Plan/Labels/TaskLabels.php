<?php
/**
 * Labels on tasks for the Plan (R42, EO-PLAN-005, EO-PLAN-006, EO-PLAN-007): every label type
 * as a filter, the `label[]` query, the Task `labels` shape and bulk add/remove.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Labels;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * A task's labels live on its linked post (the label type's taxonomy, `wp_term_relationships`)
 * or, for a task without a post, in `eorb_object_terms` (data-model.md §3.13). Terms are
 * addressed by slug, as in the Task shape: `{"content_pillar": ["pricing"]}`.
 */
final class TaskLabels {

	/**
	 * Most terms listed per label type in `GET /tasks/filters`.
	 */
	public const MAX_TERMS = 500;

	/**
	 * Label types.
	 *
	 * @var LabelTypeRegistry
	 */
	private LabelTypeRegistry $types;

	/**
	 * Labels on tasks without a post.
	 *
	 * @var ObjectTermsRepository
	 */
	private ObjectTermsRepository $object_terms;

	/**
	 * Build the service.
	 *
	 * @param LabelTypeRegistry     $types        Label types.
	 * @param ObjectTermsRepository $object_terms Labels on tasks without a post.
	 */
	public function __construct( LabelTypeRegistry $types, ObjectTermsRepository $object_terms ) {
		$this->types        = $types;
		$this->object_terms = $object_terms;
	}

	/**
	 * Live label types by slug.
	 *
	 * @return array<string, LabelType>
	 */
	public function types(): array {
		$out = array();
		foreach ( $this->types->all() as $type ) {
			if ( taxonomy_exists( $type->taxonomy ) ) {
				$out[ $type->slug ] = $type;
			}
		}

		return $out;
	}

	/**
	 * `label_types` of `GET /tasks/filters`: every label type with its terms, no setup (R42).
	 *
	 * @return list<array{slug: string, name: string, show_by_default: bool, terms: list<array{slug: string, name: string}>}>
	 */
	public function filter_types(): array {
		$out = array();
		foreach ( $this->types() as $type ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $type->taxonomy,
					'hide_empty' => false,
					'number'     => self::MAX_TERMS,
				)
			);

			$list = array();
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( $term instanceof WP_Term ) {
					$list[] = array(
						'slug' => $term->slug,
						'name' => $term->name,
					);
				}
			}

			$out[] = array(
				'slug'            => $type->slug,
				'name'            => $type->name,
				'show_by_default' => $type->show_by_default,
				'terms'           => $list,
			);
		}

		return $out;
	}

	/**
	 * The labels of many tasks: task ID → type slug → term slugs.
	 *
	 * @param array<int, Task> $tasks Tasks.
	 * @return array<int, array<string, list<string>>>
	 */
	public function for_tasks( array $tasks ): array {
		$types = $this->types();
		if ( array() === $types || array() === $tasks ) {
			return array();
		}

		$by_taxonomy = array();
		foreach ( $types as $type ) {
			$by_taxonomy[ $type->taxonomy ] = $type->slug;
		}

		$out      = array();
		$post_ids = array();
		$no_post  = array();
		foreach ( $tasks as $task ) {
			if ( null === $task->post_id ) {
				$no_post[] = $task->id;
			} else {
				$post_ids[ $task->post_id ] = $task->id;
			}
		}

		foreach ( $post_ids as $post_id => $task_id ) {
			foreach ( $by_taxonomy as $taxonomy => $slug ) {
				// The list primes the posts' term caches, so this reads from the cache.
				$terms = get_the_terms( $post_id, $taxonomy );
				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					$out[ $task_id ][ $slug ][] = $term->slug;
				}
			}
		}

		if ( array() !== $no_post ) {
			foreach ( $this->object_terms->term_taxonomy_ids_for( 'task', $no_post ) as $task_id => $tt_ids ) {
				foreach ( $tt_ids as $tt_id ) {
					$term = get_term_by( 'term_taxonomy_id', $tt_id );
					if ( $term instanceof WP_Term && isset( $by_taxonomy[ $term->taxonomy ] ) ) {
						$out[ $task_id ][ $by_taxonomy[ $term->taxonomy ] ][] = $term->slug;
					}
				}
			}
		}

		return $out;
	}

	/**
	 * Of some label types a step requires (EO-WF-020), those the task has no label of, as
	 * `missing[]` items. Types that no longer exist are skipped: they can't be filled in.
	 *
	 * @param string[] $slugs Label type slugs.
	 * @param Task     $task  Task.
	 * @return list<array{type: string, key: string, label: string}>
	 */
	public function missing( array $slugs, Task $task ): array {
		$types = $this->types();
		$have  = array() === $slugs ? array() : ( $this->for_tasks( array( $task ) )[ $task->id ] ?? array() );
		$out   = array();
		foreach ( array_unique( $slugs ) as $slug ) {
			$type = $types[ $slug ] ?? null;
			if ( null !== $type && array() === ( $have[ $slug ] ?? array() ) ) {
				$out[] = array(
					'type'  => 'label',
					'key'   => $slug,
					'label' => $type->name,
				);
			}
		}

		return $out;
	}

	/**
	 * Task IDs carrying the asked labels: any term within a type, every type asked (AND).
	 *
	 * @param string[] $specs `type:slug` values of `label[]`.
	 * @return list<int>|null Matching task IDs; null when no spec names a known label type.
	 */
	public function matching_task_ids( array $specs ): ?array {
		$types  = $this->types();
		$wanted = array();
		foreach ( $specs as $spec ) {
			$parts = explode( ':', (string) $spec, 2 );
			if ( 2 !== count( $parts ) || '' === $parts[1] ) {
				continue;
			}
			$wanted[ sanitize_key( $parts[0] ) ][] = sanitize_title( $parts[1] );
		}

		$result = null;
		foreach ( $wanted as $slug => $terms ) {
			$type = $types[ $slug ] ?? null;
			$ids  = null === $type ? array() : $this->tasks_with_terms( $type, $terms );

			$result = null === $result ? $ids : array_values( array_intersect( $result, $ids ) );
		}

		return null === $result ? null : array_values( array_unique( $result ) );
	}

	/**
	 * Add and remove terms on a task; terms that don't exist are skipped.
	 *
	 * @param Task                        $task   Task.
	 * @param array<string, list<string>> $add    Type slug → term slugs to add.
	 * @param array<string, list<string>> $remove Type slug → term slugs to remove.
	 * @return array{added: array<string, list<string>>, removed: array<string, list<string>>} What actually changed.
	 */
	public function change( Task $task, array $add, array $remove ): array {
		$types   = $this->types();
		$current = $this->for_tasks( array( $task ) )[ $task->id ] ?? array();
		$changed = array(
			'added'   => array(),
			'removed' => array(),
		);

		foreach ( array_unique( array_merge( array_keys( $add ), array_keys( $remove ) ) ) as $slug ) {
			$type = $types[ $slug ] ?? null;
			if ( null === $type ) {
				continue;
			}

			$have = $current[ $slug ] ?? array();
			$plus = array_values( array_diff( $this->existing( $type, $add[ $slug ] ?? array() ), $have ) );
			$less = array_values( array_intersect( $have, $remove[ $slug ] ?? array() ) );
			if ( $type->single_value && array() !== $plus ) {
				// One value only: the new one replaces what was there.
				$plus = array( $plus[0] );
				$less = array_values( array_unique( array_merge( $less, array_diff( $have, $plus ) ) ) );
			}
			if ( array() === $plus && array() === $less ) {
				continue;
			}

			$next = array_values( array_unique( array_merge( array_diff( $have, $less ), $plus ) ) );
			$this->write( $task, $type, $next );

			if ( array() !== $plus ) {
				$changed['added'][ $slug ] = $plus;
			}
			if ( array() !== $less ) {
				$changed['removed'][ $slug ] = $less;
			}
		}

		return $changed;
	}

	/**
	 * Valid label changes from a request: known types, existing terms.
	 *
	 * @param mixed $value `{type: [slug, …]}`.
	 * @return array<string, list<string>>|null Null when the shape is wrong or a type or term is unknown.
	 */
	public function clean_changes( $value ): ?array {
		if ( null === $value ) {
			return array();
		}
		if ( ! is_array( $value ) ) {
			return null;
		}

		$types = $this->types();
		$out   = array();
		foreach ( $value as $slug => $terms ) {
			$type = $types[ (string) $slug ] ?? null;
			if ( null === $type || ! is_array( $terms ) ) {
				return null;
			}
			$list = array_values( array_unique( array_map( static fn( $term ): string => sanitize_title( (string) $term ), $terms ) ) );
			if ( count( $this->existing( $type, $list ) ) !== count( $list ) ) {
				return null;
			}
			if ( array() !== $list ) {
				$out[ (string) $slug ] = $list;
			}
		}

		return $out;
	}

	/**
	 * Of some term slugs, those that exist in the type's taxonomy.
	 *
	 * @param LabelType $type  Label type.
	 * @param string[]  $slugs Term slugs.
	 * @return list<string>
	 */
	private function existing( LabelType $type, array $slugs ): array {
		$out = array();
		foreach ( $slugs as $slug ) {
			if ( get_term_by( 'slug', $slug, $type->taxonomy ) instanceof WP_Term ) {
				$out[] = $slug;
			}
		}

		return $out;
	}

	/**
	 * Write a task's terms within one type.
	 *
	 * @param Task      $task  Task.
	 * @param LabelType $type  Label type.
	 * @param string[]  $slugs The terms the task should have.
	 */
	private function write( Task $task, LabelType $type, array $slugs ): void {
		if ( null !== $task->post_id ) {
			wp_set_object_terms( $task->post_id, $slugs, $type->taxonomy, false );
			return;
		}

		$tt_ids = array();
		foreach ( $slugs as $slug ) {
			$term = get_term_by( 'slug', $slug, $type->taxonomy );
			if ( $term instanceof WP_Term ) {
				$tt_ids[] = $term->term_taxonomy_id;
			}
		}
		$this->object_terms->set( 'task', $task->id, $type->taxonomy, $tt_ids );
	}

	/**
	 * Tasks with any of the terms of one type: through the linked post or their own rows.
	 *
	 * @param LabelType $type  Label type.
	 * @param string[]  $slugs Term slugs.
	 * @return list<int>
	 */
	private function tasks_with_terms( LabelType $type, array $slugs ): array {
		$term_ids = array();
		$tt_ids   = array();
		foreach ( $slugs as $slug ) {
			$term = get_term_by( 'slug', $slug, $type->taxonomy );
			if ( $term instanceof WP_Term ) {
				$term_ids[] = $term->term_id;
				$tt_ids[]   = $term->term_taxonomy_id;
			}
		}
		if ( array() === $term_ids ) {
			return array();
		}

		$ids = array();
		foreach ( $tt_ids as $tt_id ) {
			foreach ( $this->object_terms->object_ids( 'task', $tt_id ) as $task_id ) {
				$ids[] = $task_id;
			}
		}

		$post_ids = get_objects_in_term( $term_ids, $type->taxonomy );
		$post_ids = is_array( $post_ids ) ? array_map( 'intval', $post_ids ) : array();
		if ( array() !== $post_ids ) {
			update_meta_cache( 'post', $post_ids );
			foreach ( $post_ids as $post_id ) {
				$task_id = (int) get_post_meta( $post_id, PostLinker::META_TASK_ID, true );
				if ( $task_id > 0 ) {
					$ids[] = $task_id;
				}
			}
		}

		return array_values( array_unique( $ids ) );
	}
}
