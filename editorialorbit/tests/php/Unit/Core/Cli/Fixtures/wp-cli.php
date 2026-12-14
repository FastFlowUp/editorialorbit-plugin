<?php
/**
 * A stand-in for WP-CLI in the unit suite.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

if ( ! class_exists( 'WP_CLI' ) ) {
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- stand-in for the WP-CLI class.

	/**
	 * Records WP-CLI output; error() and an unanswered confirm() throw instead of exiting.
	 */
	final class WP_CLI {

		/**
		 * Output lines as "type: message".
		 *
		 * @var string[]
		 */
		public static array $lines = array();

		public static function success( string $message ): void {
			self::$lines[] = 'success: ' . $message;
		}

		public static function warning( string $message ): void {
			self::$lines[] = 'warning: ' . $message;
		}

		public static function log( string $message ): void {
			self::$lines[] = 'log: ' . $message;
		}

		public static function line( string $message ): void {
			self::$lines[] = 'line: ' . $message;
		}

		/**
		 * Record and stop.
		 *
		 * @param string $message Message.
		 * @throws \RuntimeException Always.
		 */
		public static function error( string $message ): void {
			self::$lines[] = 'error: ' . $message;
			throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test stand-in.
		}

		/**
		 * Continue only with --yes.
		 *
		 * @param string               $question   Question.
		 * @param array<string, mixed> $assoc_args Flags.
		 * @throws \RuntimeException Without --yes.
		 */
		public static function confirm( string $question, array $assoc_args = array() ): void {
			self::$lines[] = 'confirm: ' . $question;
			if ( empty( $assoc_args['yes'] ) ) {
				throw new \RuntimeException( 'not confirmed' );
			}
		}
	}
}
