<?php
/**
 * Shared base for `wp editorialorbit …` commands.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Cli;

use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Small output helpers so every command prints the same way.
 */
abstract class Command {

	/**
	 * Print a success line.
	 *
	 * @param string $message Message.
	 */
	protected function success( string $message ): void {
		WP_CLI::success( $message );
	}

	/**
	 * Print a warning line.
	 *
	 * @param string $message Message.
	 */
	protected function warning( string $message ): void {
		WP_CLI::warning( $message );
	}

	/**
	 * Print an error and stop with exit code 1.
	 *
	 * @param string $message Message.
	 */
	protected function fail( string $message ): void {
		WP_CLI::error( $message );
	}

	/**
	 * Print rows as a table, JSON, CSV or YAML (`--format`).
	 *
	 * @param array<string, mixed>             $assoc_args Command flags.
	 * @param array<int, array<string, mixed>> $items      Rows.
	 * @param array<int, string>               $fields     Columns, in order.
	 */
	protected function print_items( array $assoc_args, array $items, array $fields ): void {
		$format = isset( $assoc_args['format'] ) && is_string( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';

		Utils\format_items( $format, $items, $fields );
	}
}
