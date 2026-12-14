<?php
/**
 * A minimal WP_Error for the unit suite, loaded only when WordPress's isn't.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Generic.Files.OneObjectStructurePerFile -- stands in for the core class.

/**
 * Holds one error code and message, like core's class for these tests.
 */
class WP_Error {

	/**
	 * Error codes and messages.
	 *
	 * @var array<string, array<int, string>>
	 */
	public array $errors = array();

	/**
	 * Build an error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	public function __construct( string $code = '', string $message = '' ) {
		if ( '' !== $code ) {
			$this->errors[ $code ][] = $message;
		}
	}

	/**
	 * The first code.
	 */
	public function get_error_code(): string {
		$codes = array_keys( $this->errors );

		return (string) ( $codes[0] ?? '' );
	}
}
