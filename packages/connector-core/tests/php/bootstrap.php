<?php
/**
 * PHPUnit bootstrap: plain PHP; Brain Monkey fakes the few WordPress functions a test touches.
 *
 * @package EditorialOrbit\ConnectorCore\Tests
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant.

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
