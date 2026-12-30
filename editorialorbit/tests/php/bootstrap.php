<?php
/**
 * PHPUnit bootstrap.
 *
 * The unit suite needs only Composer's autoloader: Brain Monkey fakes the
 * WordPress functions each test touches. The integration suite runs inside
 * wp-env, where WP_TESTS_DIR points at the WordPress test library.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$editorialorbit_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( false === $editorialorbit_tests_dir || ! is_file( $editorialorbit_tests_dir . '/includes/functions.php' ) ) {
	// Unit suite: plugin files guard with `defined( 'ABSPATH' ) || exit;`, so give them one.
	defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant.
}

if ( false !== $editorialorbit_tests_dir && is_file( $editorialorbit_tests_dir . '/includes/functions.php' ) ) {
	/*
	 * The suite gets its own table prefix, `wptests_`, not the tests site's `wp_`. The test
	 * library reinstalls only core tables, so rows that the tests site's seed, e2e runs or
	 * WP-CLI write to wp_eorb_* would otherwise leak into every test, and the reinstall would
	 * wipe the tests site. wp-env's wp-tests-config.php reads the prefix from
	 * WORDPRESS_TABLE_PREFIX (it becomes WP_TESTS_TABLE_PREFIX); the library's install.php
	 * runs in a child process and inherits it. Free and Pro share the prefix.
	 */
	if ( false === getenv( 'WORDPRESS_TABLE_PREFIX' ) ) {
		putenv( 'WORDPRESS_TABLE_PREFIX=wptests_' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- the test library's config reads it, here and in its install.php child process.
	}

	require_once $editorialorbit_tests_dir . '/includes/functions.php';

	tests_add_filter(
		'muplugins_loaded',
		static function (): void {
			// No type has review steps on a new site (R1002). Most tests are about posts that do;
			// UngatedPostsTest covers the default.
			EditorialOrbit\Tests\Support\ReviewSteps::on_for( 'post' );

			// The Sign-in page module is off on a new site (R1002); its tests need it loaded.
			update_option( 'eorb_modules', array_merge( (array) get_option( 'eorb_modules', array() ), array( 'sign_in' => true ) ) );

			require dirname( __DIR__, 2 ) . '/editorialorbit.php';
		}
	);

	require_once $editorialorbit_tests_dir . '/includes/bootstrap.php';

	// Install once, as activation would: the wptests_eorb_* tables, roles and capabilities. A
	// fresh test database (after wp-env restarts) has none of them otherwise.
	EditorialOrbit\Bootstrap\Activator::activate_site();

	// The receiving side of connector-core, as on a connected site or a main site that is itself
	// a destination (M7-T08), with the mock main site and the shared vectors from connector-core.
	EditorialOrbit\Modules\Sites\Destination\DestinationSide::boot();
	$editorialorbit_core_tests = dirname( __DIR__, 2 ) . '/vendor/editorialorbit/connector-core/tests';
	require_once $editorialorbit_core_tests . '/vectors/VectorRunner.php';
	require_once $editorialorbit_core_tests . '/mocks/master/MockMaster.php';
	require_once __DIR__ . '/Integration/Modules/ConnectedSite/IntegrationTestCase.php';

	// Every test starts from the container as it is now (see ContainerReset).
	EditorialOrbit\Tests\Support\ContainerReset::snapshot();
}
