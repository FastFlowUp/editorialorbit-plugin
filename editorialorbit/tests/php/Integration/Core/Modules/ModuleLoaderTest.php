<?php
/**
 * Module loader integration tests (real options and hooks, inside wp-env).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Modules;

use EditorialOrbit\Plugin;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Modules\ModuleDefinition;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Core\ServiceProvider;
use WP_UnitTestCase;

/**
 * EO-CORE-001 and EO-CORE-003 against real WordPress options and hooks.
 *
 * Fixture providers stand in for the modules, which arrive in later tasks.
 * The activity entry of TC-CORE-001c/d arrives with the activity log (M1-T13).
 */
final class ModuleLoaderTest extends WP_UnitTestCase {

	/**
	 * Calls recorded by the fixture providers.
	 *
	 * @var string[]
	 */
	public static array $log = array();

	public function set_up(): void {
		parent::set_up();
		self::$log = array();
		delete_option( ModuleLoader::OPTION );
	}

	/**
	 * A registry with fixture providers for plan, workflows, briefs and a storage module.
	 */
	private function registry(): ModuleRegistry {
		$fixtures = new ModuleRegistry();
		$fixtures->add( ModuleDefinition::define( 'plan', IntegrationPlanProvider::class ) );
		$fixtures->add( ModuleDefinition::define( 'workflows', IntegrationWorkflowsProvider::class, array( 'plan' ) ) );
		$fixtures->add( ModuleDefinition::define( 'briefs', IntegrationBriefsProvider::class, array( 'workflows' ) ) );
		$fixtures->add( ModuleDefinition::define( 'storage', IntegrationStorageProvider::class, array( 'plan' ), false ) );

		return $fixtures;
	}

	/**
	 * Build a loader.
	 *
	 * @param ModuleRegistry $registry Registry.
	 */
	private function loader( ModuleRegistry $registry ): ModuleLoader {
		// The built-in modules need the core services (activity, statuses, …): use the
		// plugin's container for them; fixture modules get a bare one.
		$container = new Container();
		if ( $registry->has( 'sign_in' ) ) {
			// A separate plugin whose core services are registered but never booted, so
			// nothing is hooked twice.
			$plugin = new Plugin( $container );
			$plugin->register_core_providers();
		}

		return new ModuleLoader( $container, $registry, new DependencyResolver( $registry ), array() );
	}

	/**
	 * Plan, workflows and briefs each boot once, in order; `eorb_modules_loaded` fires once.
	 *
	 * @covers TC-CORE-001b
	 */
	public function test_modules_boot_once_in_dependency_order(): void {
		update_option(
			ModuleLoader::OPTION,
			array(
				'plan'      => true,
				'workflows' => true,
				'briefs'    => true,
			)
		);

		$order = array();
		foreach ( array( 'plan', 'workflows', 'briefs' ) as $key ) {
			add_action(
				'eorb_module_loaded_' . $key,
				static function ( ModuleDefinition $definition ) use ( &$order ): void {
					$order[] = $definition->key();
				}
			);
		}

		$before = did_action( 'eorb_modules_loaded' );
		$loaded = array();
		add_action(
			'eorb_modules_loaded',
			static function ( array $keys ) use ( &$loaded ): void {
				$loaded = $keys;
			}
		);

		$loader = $this->loader( $this->registry() );
		$loader->load();
		$loader->load();

		$this->assertSame( array( 'plan', 'workflows', 'briefs' ), $order );
		$this->assertSame( array( 'plan', 'workflows', 'briefs' ), $loaded );
		$this->assertSame( $before + 1, did_action( 'eorb_modules_loaded' ) );
		$this->assertSame( array( 'IntegrationPlanProvider:boot', 'IntegrationWorkflowsProvider:boot', 'IntegrationBriefsProvider:boot' ), self::$log );
	}

	/**
	 * Option deleted → defaults; written back so it happens once.
	 *
	 * @covers TC-CORE-001c
	 */
	public function test_missing_option_falls_back_to_defaults(): void {
		$loader = $this->loader( ModuleRegistry::with_built_ins() );
		$loader->load();

		$this->assertTrue( $loader->used_fallback() );
		$this->assertSame( ModuleRegistry::with_built_ins()->defaults(), get_option( ModuleLoader::OPTION ) );

		$next = $this->loader( ModuleRegistry::with_built_ins() );
		$next->load();
		$this->assertFalse( $next->used_fallback() );
	}

	/**
	 * A non-array option falls back the same way, without a PHP warning.
	 *
	 * @covers TC-CORE-001d
	 */
	public function test_corrupt_option_falls_back_to_defaults(): void {
		update_option( ModuleLoader::OPTION, 'corrupt' );

		$loader = $this->loader( ModuleRegistry::with_built_ins() );
		$loader->load();

		$this->assertTrue( $loader->used_fallback() );
		$this->assertSame( ModuleRegistry::with_built_ins()->defaults(), get_option( ModuleLoader::OPTION ) );
	}

	/**
	 * AI switched on, but it has no code yet (no provider) → AI does not load.
	 *
	 * @covers TC-CORE-001e
	 */
	public function test_module_without_code_is_off(): void {
		update_option(
			ModuleLoader::OPTION,
			array(
				'plan' => true,
				'ai'   => true,
			)
		);

		$registry = $this->registry();
		$registry->add( ModuleDefinition::define( 'ai', null, array( 'plan' ), false ) );
		$loader = $this->loader( $registry );
		$loader->load();

		$this->assertTrue( $loader->is_effective( 'plan' ) );
		$this->assertFalse( $loader->is_effective( 'ai' ) );
	}

	/**
	 * Workflows off, Briefs on → Briefs is not loaded.
	 *
	 * @covers TC-CORE-003d
	 */
	public function test_dependant_of_an_off_module_is_not_loaded(): void {
		update_option(
			ModuleLoader::OPTION,
			array(
				'plan'      => true,
				'workflows' => false,
				'briefs'    => true,
			)
		);

		$loader = $this->loader( $this->registry() );
		$loader->load();

		$this->assertTrue( $loader->enabled()['briefs'] );
		$this->assertFalse( $loader->is_effective( 'briefs' ) );
	}
}

/**
 * Records boots in the test log.
 */
abstract class IntegrationProvider implements ServiceProvider {

	public function register( Container $container ): void {
	}

	public function boot(): void {
		$parts                   = explode( '\\', static::class );
		ModuleLoaderTest::$log[] = end( $parts ) . ':boot';
	}

	public function activate(): void {
	}

	public function deactivate(): void {
	}
}

/**
 * Plan fixture.
 */
final class IntegrationPlanProvider extends IntegrationProvider {
}

/**
 * Workflows fixture.
 */
final class IntegrationWorkflowsProvider extends IntegrationProvider {
}

/**
 * Briefs fixture.
 */
final class IntegrationBriefsProvider extends IntegrationProvider {
}

/**
 * Storage fixture.
 */
final class IntegrationStorageProvider extends IntegrationProvider {
}
