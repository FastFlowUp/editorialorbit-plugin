<?php
/**
 * A stand-in for `WP_CLI\Utils\format_items()` that records the rows.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace WP_CLI\Utils; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- stand-in for WP-CLI.

if ( ! function_exists( __NAMESPACE__ . '\\format_items' ) ) {
	/**
	 * Record the rows as one JSON line.
	 *
	 * @param string                           $format Format.
	 * @param array<int, array<string, mixed>> $items  Rows.
	 * @param array<int, string>               $fields Columns.
	 */
	function format_items( $format, $items, $fields ): void { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed
		unset( $format, $fields );
		\WP_CLI::$lines[] = 'items: ' . wp_json_encode( $items );
	}
}
