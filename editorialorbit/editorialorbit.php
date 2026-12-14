<?php
/**
 * Plugin Name:       EditorialOrbit
 * Plugin URI:        https://editorialorbit.com
 * Description:       Plan, write, approve and publish your editorial work in one calm place inside WordPress.
 * Version:           1.0.0
 * Requires at least: 6.6
 * Requires PHP:      8.1
 * Author:            Rhythm Shahriar
 * Author URI:        https://rhy.io
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       editorialorbit
 * Domain Path:       /languages
 *
 * EditorialOrbit is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation, either version 3 of the License, or (at your option)
 * any later version.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/*
 * The orbit begins here.
 *
 * This file stays small on purpose: it names the plugin, refuses to run where
 * it cannot run well, and hands over to EditorialOrbit\Plugin. It must parse
 * on old PHP versions too, so the refusal notice can be shown there.
 */

define( 'EORB_VERSION', '1.0.0' );
define( 'EORB_FILE', __FILE__ );
define( 'EORB_PATH', plugin_dir_path( __FILE__ ) );
define( 'EORB_URL', plugin_dir_url( __FILE__ ) );

require_once EORB_PATH . 'src/Bootstrap/Requirements.php';

if ( ! EditorialOrbit\Bootstrap\Requirements::met() ) {
	EditorialOrbit\Bootstrap\Requirements::refuse( EORB_FILE );
	return;
}

require_once EORB_PATH . 'src/Bootstrap/Autoloader.php';
EditorialOrbit\Bootstrap\Autoloader::register( 'EditorialOrbit\\', EORB_PATH . 'src/' );

if ( is_readable( EORB_PATH . 'vendor-prefixed/autoload.php' ) ) {
	require_once EORB_PATH . 'vendor-prefixed/autoload.php';
}

// Action Scheduler registers itself and picks the newest copy loaded by any plugin.
if ( is_readable( EORB_PATH . 'vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
	require_once EORB_PATH . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
}

register_activation_hook( EORB_FILE, array( EditorialOrbit\Bootstrap\Activator::class, 'activate' ) );
register_deactivation_hook( EORB_FILE, array( EditorialOrbit\Bootstrap\Deactivator::class, 'deactivate' ) );

// EditorialOrbit Pro and EditorialOrbit Connector are part of this plugin now: while either is
// still active, keep it from loading a second copy (M7-T09; LegacyPlugins turns them off).
add_action( 'plugins_loaded', array( EditorialOrbit\Modules\ConnectedSite\LegacyPlugins::class, 'neutralise' ), 4 );

add_action( 'plugins_loaded', array( EditorialOrbit\Plugin::class, 'load' ), 5 );
