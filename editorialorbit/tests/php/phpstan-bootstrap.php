<?php
/**
 * Constants PHPStan should know about while it reads the plugin.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// WordPress core's own constant, stubbed only so PHPStan can read the plugin files.
defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

// The plugin's own constants, defined in editorialorbit.php at runtime.
defined( 'EORB_VERSION' ) || define( 'EORB_VERSION', '0.0.0' );
defined( 'EORB_FILE' ) || define( 'EORB_FILE', dirname( __DIR__, 2 ) . '/editorialorbit.php' );
defined( 'EORB_PATH' ) || define( 'EORB_PATH', dirname( __DIR__, 2 ) . '/' );
defined( 'EORB_URL' ) || define( 'EORB_URL', 'https://example.org/wp-content/plugins/editorialorbit/' );
