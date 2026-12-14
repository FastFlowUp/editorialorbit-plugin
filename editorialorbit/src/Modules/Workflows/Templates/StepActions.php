<?php
/**
 * The actions a step can list (EO-WF-008; data-model.md §3.6 `eorb_steps.actions`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Templates;

defined( 'ABSPATH' ) || exit;

/**
 * Keys keep the CMP names (importer-bundle.md); labels are the plain words the Steps panel
 * and the builder show as a to-do list. Filterable through `eorb_step_actions` (hooks.md §1.3).
 */
final class StepActions {

	/**
	 * Key => label, after `eorb_step_actions`.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		$actions = array(
			'writeEditContent' => __( 'Edit content', 'editorialorbit' ),
			'setPublishDate'   => __( 'Set publish date', 'editorialorbit' ),
			'selectImage'      => __( 'Select featured image', 'editorialorbit' ),
			'approve'          => __( 'Approve', 'editorialorbit' ),
			'editFields'       => __( 'Edit fields', 'editorialorbit' ),
			'editLabels'       => __( 'Edit labels', 'editorialorbit' ),
			'editCustomFields' => __( 'Edit custom fields', 'editorialorbit' ),
			'publish'          => __( 'Publish', 'editorialorbit' ),
		);

		/**
		 * Filters the actions a workflow step can list (EO-WF-008).
		 *
		 * @param array<string, string> $actions Key => label.
		 */
		$filtered = apply_filters( 'eorb_step_actions', $actions );
		if ( ! is_array( $filtered ) ) {
			return $actions;
		}

		$clean = array();
		foreach ( $filtered as $key => $label ) {
			if ( is_string( $key ) && self::is_key( $key ) && is_string( $label ) && '' !== $label ) {
				$clean[ $key ] = $label;
			}
		}

		return $clean;
	}

	/**
	 * Whether a string has the shape of an action key (letters and digits, camelCase kept).
	 *
	 * @param string $key Candidate.
	 */
	public static function is_key( string $key ): bool {
		return 1 === preg_match( '/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $key );
	}

	/**
	 * The known keys from a submitted list, in the order given, once each.
	 *
	 * @param mixed $value Submitted list.
	 * @return list<string>
	 */
	public static function clean( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$known = self::all();
		$keys  = array();
		foreach ( $value as $key ) {
			if ( is_string( $key ) && isset( $known[ $key ] ) && ! in_array( $key, $keys, true ) ) {
				$keys[] = $key;
			}
		}

		return $keys;
	}
}
