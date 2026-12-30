<?php
/**
 * Review steps for post types, as an administrator saves them in setup or Settings › Steps.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Support;

/**
 * No type has review steps until an administrator chooses it (R1002), so tests say which.
 */
final class ReviewSteps {

	/**
	 * Only these types have review steps; other workflow settings stay.
	 *
	 * @param string ...$post_types Post types; none for a new site's default.
	 */
	public static function on_for( string ...$post_types ): void {
		update_option( 'eorb_settings_workflows', array( 'gated_post_types' => $post_types ) + (array) get_option( 'eorb_settings_workflows', array() ) );
	}

	/**
	 * Forget every workflow setting, then turn review steps on for these types.
	 *
	 * @param string ...$post_types Post types.
	 */
	public static function reset_to( string ...$post_types ): void {
		delete_option( 'eorb_settings_workflows' );
		self::on_for( ...$post_types );
	}
}
