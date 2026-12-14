<?php
/**
 * `'Class::method'` callbacks (WooCommerce's shortcodes) are traced to their file without the
 * PHP 8.4 deprecation of one-argument `ReflectionMethod` (compatibility QA).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Modules\FocusedAdmin\NoticeFilter;
use EditorialOrbit\Modules\Workflows\Editor\Elements\ElementCatalog;
use WP_UnitTestCase;

/**
 * Against real WordPress.
 */
final class StaticCallbackSourceTest extends WP_UnitTestCase {

	/**
	 * A static method named as a string finds its plugin, with no deprecation.
	 *
	 * @covers TC-WF-047a
	 */
	public function test_static_method_string_callback(): void {
		$callback   = ElementCatalog::class . '::offered';
		$deprecated = array();
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the test watches for deprecations.
			static function ( int $errno, string $message ) use ( &$deprecated ): bool {
				$deprecated[] = $message;
				return true;
			},
			E_DEPRECATED | E_USER_DEPRECATED
		);
		try {
			$source = ( new ElementCatalog() )->source_of_callable( $callback );
			$file   = NoticeFilter::file_of( $callback );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( array(), $deprecated );
		$this->assertSame( 'plugin', $source['type'] );
		$this->assertSame( 'EditorialOrbit', $source['name'] );
		$this->assertIsString( $file );
		$this->assertStringEndsWith( 'ElementCatalog.php', (string) $file );
		$this->assertSame( 'other', ( new ElementCatalog() )->source_of_callable( 'NoSuchClass::nope' )['type'] );
	}
}
