<?php
/**
 * A stand-in for ACF's functions, for TC-SET-007e and TC-SET-019 (ACF is not installed in the
 * test site). Values are kept as post meta under the selector, as ACF does for a field name.
 * Field groups come from `$GLOBALS['eorb_test_acf_groups']`:
 * `[{key, title, post_types[], fields: [{key, name, label, type, choices?, multiple?}]}]`.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- ACF's own function names.

if ( ! function_exists( 'get_field' ) ) {
	/**
	 * Read an ACF field.
	 *
	 * @param string $selector Field name.
	 * @param int    $post_id  Post ID.
	 * @param bool   $format   Ignored.
	 * @return mixed
	 */
	function get_field( $selector, $post_id = 0, $format = true ) {
		unset( $format );
		$value = get_post_meta( (int) $post_id, (string) $selector, true );

		return '' === $value ? null : $value;
	}
}

if ( ! function_exists( 'update_field' ) ) {
	/**
	 * Write an ACF field.
	 *
	 * @param string $selector Field name.
	 * @param mixed  $value    Value.
	 * @param int    $post_id  Post ID.
	 */
	function update_field( $selector, $value, $post_id = 0 ): bool {
		if ( null === $value ) {
			delete_post_meta( (int) $post_id, (string) $selector );
			return true;
		}

		return false !== update_post_meta( (int) $post_id, (string) $selector, $value );
	}
}

if ( ! function_exists( 'acf_get_field_groups' ) ) {
	/**
	 * ACF field groups, optionally only those shown on a post type.
	 *
	 * @param array<string, mixed> $filter `post_type`.
	 * @return list<array<string, mixed>>
	 */
	function acf_get_field_groups( $filter = array() ): array {
		$groups = is_array( $GLOBALS['eorb_test_acf_groups'] ?? null ) ? $GLOBALS['eorb_test_acf_groups'] : array();
		$type   = is_array( $filter ) && isset( $filter['post_type'] ) ? (string) $filter['post_type'] : '';

		return array_values( array_filter( $groups, static fn( array $group ): bool => '' === $type || in_array( $type, (array) ( $group['post_types'] ?? array() ), true ) ) );
	}
}

if ( ! function_exists( 'acf_get_fields' ) ) {
	/**
	 * The fields of a group.
	 *
	 * @param mixed $group Group or key.
	 * @return list<array<string, mixed>>
	 */
	function acf_get_fields( $group ): array {
		return is_array( $group ) && is_array( $group['fields'] ?? null ) ? $group['fields'] : array();
	}
}

if ( ! function_exists( 'acf_get_field' ) ) {
	/**
	 * One field by key or name.
	 *
	 * @param string $selector Key or name.
	 * @return array<string, mixed>|false
	 */
	function acf_get_field( $selector ) {
		foreach ( acf_get_field_groups() as $group ) {
			foreach ( acf_get_fields( $group ) as $field ) {
				if ( ( $field['key'] ?? '' ) === $selector || ( $field['name'] ?? '' ) === $selector ) {
					return $field;
				}
			}
		}

		return false;
	}
}
