<?php
/**
 * Modules service provider tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Modules;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleDefinition;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Core\Modules\ModulesServiceProvider;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * The provider wires the loader and loads on boot; activation stores the defaults.
 */
final class ModulesServiceProviderTest extends TestCase {

	public function test_register_binds_the_services_and_boot_loads(): void {
		$container = new Container();
		$provider  = new ModulesServiceProvider();
		$provider->register( $container );

		// The real table without providers: booting every module's hooks is integration-level.
		$table = new ModuleRegistry();
		foreach ( ModuleRegistry::with_built_ins()->all() as $definition ) {
			$table->add( ModuleDefinition::define( $definition->key(), null, $definition->depends_on(), $definition->default_on() ) );
		}
		$container->instance( ModuleRegistry::class, $table );

		Functions\when( 'get_option' )->justReturn( array( 'plan' => false ) );
		Actions\expectDone( 'eorb_modules_loaded' )->once();

		$provider->boot();

		$loader = $container->get( ModuleLoader::class );
		$this->assertTrue( $loader->is_loaded() );
		$this->assertSame( $table, $container->get( ModuleRegistry::class ) );
	}

	public function test_activate_adds_the_defaults_without_overwriting(): void {
		$container = new Container();
		$provider  = new ModulesServiceProvider();
		$provider->register( $container );

		Functions\expect( 'add_option' )->once()->with( ModuleLoader::OPTION, ModuleRegistry::with_built_ins()->defaults() );
		Functions\expect( 'update_option' )->never();

		$provider->activate();
		$provider->deactivate();

		$this->assertSame( array(), $container->get( ModuleLoader::class )->providers() );
	}
}
