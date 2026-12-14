<?php
/**
 * Uninstall entry point. WordPress runs this when the plugin is deleted.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Bootstrap/Autoloader.php';
EditorialOrbit\Bootstrap\Autoloader::register( 'EditorialOrbit\\', __DIR__ . '/src/' );

EditorialOrbit\Bootstrap\Uninstaller::run();
