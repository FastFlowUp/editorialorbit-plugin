<?php
/**
 * Uninstall entry point. WordPress runs this when the plugin is deleted.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// WordPress runs this file on its own, without editorialorbit.php: the areas that clean up need
// the same constants and bundled libraries.
defined( 'EORB_FILE' ) || define( 'EORB_FILE', __DIR__ . '/editorialorbit.php' );
defined( 'EORB_VERSION' ) || define( 'EORB_VERSION', get_file_data( EORB_FILE, array( 'version' => 'Version' ) )['version'] );
defined( 'EORB_PATH' ) || define( 'EORB_PATH', plugin_dir_path( EORB_FILE ) );
defined( 'EORB_URL' ) || define( 'EORB_URL', plugin_dir_url( EORB_FILE ) );

require_once EORB_PATH . 'src/Bootstrap/Autoloader.php';
EditorialOrbit\Bootstrap\Autoloader::register( 'EditorialOrbit\\', EORB_PATH . 'src/' );

if ( is_readable( EORB_PATH . 'vendor-prefixed/autoload.php' ) ) {
	require_once EORB_PATH . 'vendor-prefixed/autoload.php';
}

EditorialOrbit\Bootstrap\Uninstaller::run();
