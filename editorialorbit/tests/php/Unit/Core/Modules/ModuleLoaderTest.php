<?php
/**
 * Module loader tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Modules;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Modules\ModuleDefinition;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\BriefsProvider;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\CoreExtension;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\NeedsArgumentsProvider;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\PlanProvider;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\RecordingProvider;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\StorageProvider;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\WorkflowsExtension;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\WorkflowsProvider;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Unit-level checks of EO-CORE-001 and EO-CORE-003 in the loader. The
 * integration cases (real options, REST routes, menus) live in
 * tests/php/Integration/Core/Modules.
 */
final class ModuleLoaderTest extends TestCase {

	/**
	 * Stored `eorb_modules`; null means missing.
	 *
	 * @var mixed
	 */
	private $stored = null;

	/**
	 * Values written to `eorb_modules`.
	 *
	 * @var array<int, mixed>
	 */
	private array $writes = array();

	protected function set_up(): void {
		parent::set_up();
		RecordingProvider::$log = array();
		$this->stored           = null;
		$this->writes           = array();

		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'get_option' )->alias(
			function ( string $name, $fallback = false ) {
				if ( ModuleLoader::OPTION !== $name || null === $this->stored ) {
					return $fallback;
				}

				return $this->stored;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->writes[] = $value;
				$this->stored   = $value;
				return true;
			}
		);
	}

	/**
	 * A registry shaped like the Free table, with fixture providers.
	 */
	private function registry(): ModuleRegistry {
		$registry = new ModuleRegistry();
		$registry->add( ModuleDefinition::define( 'plan', PlanProvider::class ) );
		$registry->add( ModuleDefinition::define( 'workflows', WorkflowsProvider::class, array( 'plan' ) ) );
		$registry->add( ModuleDefinition::define( 'briefs', BriefsProvider::class, array( 'workflows' ) ) );
		$registry->add( ModuleDefinition::define( 'storage', null, array( 'plan' ), false ) );
		$registry->add( ModuleDefinition::define( 'ghost', 'EditorialOrbit\\Modules\\Ghost\\GhostServiceProvider', array(), true ) );

		return $registry;
	}

	/**
	 * Build a loader.
	 *
	 * @param ModuleRegistry     $registry   Registry.
	 * @param array<int, string> $forced_off Keys forced off.
	 */
	private function loader( ModuleRegistry $registry, array $forced_off = array() ): ModuleLoader {
		return new ModuleLoader( new Container(), $registry, new DependencyResolver( $registry ), $forced_off );
	}

	/**
	 * The Module switches table without providers or extensions: the option checks need the real
	 * keys and defaults, not every module's hooks (those are integration tests).
	 */
	private static function built_in_table(): ModuleRegistry {
		$registry = new ModuleRegistry();

		foreach ( ModuleRegistry::with_built_ins()->all() as $definition ) {
			$registry->add( ModuleDefinition::define( $definition->key(), null, $definition->depends_on(), $definition->default_on() ) );
		}

		return $registry;
	}

	/**
	 * TC-CORE-001b at unit level: each provider registers and boots once, dependencies first,
	 * `eorb_module_loaded_{key}` follows each boot and `eorb_modules_loaded` fires once.
	 *
	 * @covers TC-CORE-001b
	 */
	public function test_enabled_modules_register_then_boot_once_in_dependency_order(): void {
		$this->stored = array(
			'plan'      => true,
			'workflows' => true,
			'briefs'    => true,
		);
		$loader       = $this->loader( $this->registry() );

		foreach ( array( 'plan', 'workflows', 'briefs' ) as $key ) {
			Actions\expectDone( 'eorb_module_loaded_' . $key )
				->once()
				->whenHappen(
					static function ( ModuleDefinition $definition ) use ( $key ): void {
						RecordingProvider::$log[] = 'loaded:' . $definition->key();
						self::assertSame( $key, $definition->key() );
					}
				);
		}
		Actions\expectDone( 'eorb_modules_loaded' )->once()->with( array( 'plan', 'workflows', 'briefs' ) );

		$loader->load();
		$loader->load();

		$this->assertSame(
			array(
				'PlanProvider:register',
				'WorkflowsProvider:register',
				'BriefsProvider:register',
				'PlanProvider:boot',
				'loaded:plan',
				'WorkflowsProvider:boot',
				'loaded:workflows',
				'BriefsProvider:boot',
				'loaded:briefs',
			),
			RecordingProvider::$log
		);
		$this->assertTrue( $loader->is_loaded() );
		$this->assertCount( 3, $loader->providers() );
	}

	/**
	 * EO-CORE-001 AC1: a module that is off has nothing instantiated.
	 *
	 * @covers TC-CORE-001
	 */
	public function test_module_switched_off_loads_nothing(): void {
		$this->stored = array(
			'plan'      => true,
			'workflows' => false,
			'briefs'    => false,
		);
		$loader       = $this->loader( $this->registry() );

		$loader->load();

		$this->assertSame( array( 'plan' ), $loader->effective() );
		$this->assertSame( array( 'PlanProvider:register', 'PlanProvider:boot' ), RecordingProvider::$log );
		$this->assertSame( 0, did_action( 'eorb_module_loaded_workflows' ) );
	}

	/**
	 * TC-CORE-001c at unit level: missing option → defaults, written back.
	 *
	 * @covers TC-CORE-001c
	 */
	public function test_missing_option_falls_back_to_defaults_and_is_written_back_once(): void {
		$registry = self::built_in_table();
		$loader   = $this->loader( $registry );

		$loader->load();

		$this->assertTrue( $loader->used_fallback() );
		$this->assertSame( array( $registry->defaults() ), $this->writes );
		$this->assertSame( $registry->defaults(), $loader->enabled() );

		// Next request: the option is there, so no second fallback.
		$next = $this->loader( self::built_in_table() );
		$next->load();

		$this->assertFalse( $next->used_fallback() );
		$this->assertCount( 1, $this->writes );
	}

	/**
	 * TC-CORE-001d at unit level: a corrupt option (a string) falls back the same way, no warning.
	 *
	 * @covers TC-CORE-001d
	 */
	public function test_corrupt_option_falls_back_to_defaults(): void {
		$this->stored = 'a:1:{corrupt';
		$registry     = self::built_in_table();
		$loader       = $this->loader( $registry );

		$loader->load();

		$this->assertTrue( $loader->used_fallback() );
		$this->assertSame( $registry->defaults(), $loader->enabled() );
		$this->assertCount( 1, $this->writes );
	}

	/**
	 * The `eorb_module_defaults` filter changes the defaults.
	 *
	 * @covers TC-CORE-001c
	 */
	public function test_module_defaults_filter_is_applied(): void {
		Filters\expectApplied( 'eorb_module_defaults' )->andReturnUsing(
			static fn( array $defaults ): array => array_merge( $defaults, array( 'ai' => true ) )
		);

		$loader = $this->loader( ModuleRegistry::with_built_ins() );

		$this->assertTrue( $loader->defaults()['ai'] );
	}

	public function test_missing_keys_take_defaults_and_values_are_read_as_bools(): void {
		$this->stored = array(
			'plan'      => '1',
			'workflows' => 0,
			'unknown'   => true,
		);
		$loader       = $this->loader( $this->registry() );

		$loader->load();

		$this->assertSame(
			array(
				'plan'      => true,
				'workflows' => false,
				'briefs'    => true,
				'storage'   => false,
				'ghost'     => true,
			),
			$loader->enabled()
		);
		$this->assertFalse( $loader->used_fallback() );
	}

	/**
	 * A module switched on whose provider is supplied loads (no tiers, ADR-024).
	 */
	public function test_module_with_a_supplied_provider_loads(): void {
		$this->stored = array(
			'plan'    => true,
			'storage' => true,
		);
		$registry     = $this->registry();
		$registry->add( ModuleDefinition::define( 'storage', StorageProvider::class ) );
		$loader = $this->loader( $registry );

		$loader->load();

		$this->assertTrue( $loader->is_effective( 'storage' ) );
		$this->assertContains( 'StorageProvider:boot', RecordingProvider::$log );
	}

	/**
	 * A module switched on that has no code yet (no provider) is off.
	 *
	 * @covers TC-CORE-001e
	 */
	public function test_module_without_provider_is_off(): void {
		$this->stored = array( 'storage' => true );
		$loader       = $this->loader( $this->registry() );

		$loader->load();

		$this->assertFalse( $loader->is_effective( 'storage' ) );
	}

	/**
	 * TC-CORE-003d at unit level.
	 *
	 * @covers TC-CORE-003d
	 */
	public function test_dependency_off_keeps_the_dependant_unloaded(): void {
		$this->stored = array(
			'plan'      => true,
			'workflows' => false,
			'briefs'    => true,
		);
		$loader       = $this->loader( $this->registry() );

		$loader->load();

		$this->assertTrue( $loader->enabled()['briefs'] );
		$this->assertFalse( $loader->is_effective( 'briefs' ) );
		$this->assertNotContains( 'BriefsProvider:register', RecordingProvider::$log );
	}

	/**
	 * A missing provider class (module not built yet) is skipped, and so are its dependants.
	 *
	 * @covers TC-CORE-001f
	 */
	public function test_missing_provider_class_is_skipped_with_its_dependants(): void {
		$registry = new ModuleRegistry();
		$registry->add( ModuleDefinition::define( 'plan', 'EditorialOrbit\\Modules\\Plan\\Nope' ) );
		$registry->add( ModuleDefinition::define( 'workflows', WorkflowsProvider::class, array( 'plan' ) ) );
		$registry->add( ModuleDefinition::define( 'odd', NeedsArgumentsProvider::class ) );
		$this->stored = array(
			'plan'      => true,
			'workflows' => true,
			'odd'       => true,
		);
		$loader       = $this->loader( $registry );

		$loader->load();

		$this->assertSame( array(), $loader->effective() );
		$this->assertSame( array(), RecordingProvider::$log );
	}

	/**
	 * `EORB_MODULES_FORCE_OFF` switches a module and its dependants off for the request.
	 */
	public function test_forced_off_modules_and_their_dependants_do_not_load(): void {
		$this->stored = array(
			'plan'      => true,
			'workflows' => true,
			'briefs'    => true,
		);
		$loader       = $this->loader( $this->registry(), array( 'workflows' ) );

		$loader->load();

		$this->assertSame( array( 'plan' ), $loader->effective() );
		$this->assertTrue( $loader->enabled()['workflows'], 'The stored switch is not changed.' );
		$this->assertSame( array(), $this->writes );
	}

	public function test_force_off_constant_value_is_parsed_as_a_comma_list(): void {
		$this->assertSame( array( 'ai', 'storage' ), ModuleLoader::parse_key_list( ' AI, storage,,ai ' ) );
		$this->assertSame( array(), ModuleLoader::parse_key_list( '' ) );
		$this->assertSame( array(), ModuleLoader::parse_key_list( true ) );
		$this->assertSame( array( 'ai' ), ModuleLoader::parse_key_list( array( 'ai', 3 ) ) );
	}

	public function test_registration_hook_receives_the_registry(): void {
		$registry = $this->registry();
		Actions\expectDone( 'eorb_register_modules' )->once()->with( $registry );

		$loader = $this->loader( $registry );
		$loader->load();

		$this->assertTrue( $loader->is_loaded() );
	}

	/**
	 * Extensions load after their parent; Core extensions first.
	 */
	public function test_extensions_load_with_their_parent(): void {
		$this->stored = array(
			'plan'      => true,
			'workflows' => true,
			'briefs'    => false,
		);
		$registry     = $this->registry();
		$registry->extend( 'workflows', WorkflowsExtension::class );
		$registry->extend( ModuleRegistry::CORE, CoreExtension::class );
		$registry->extend( 'briefs', StorageProvider::class );
		$loader = $this->loader( $registry );

		$loader->load();

		$this->assertSame(
			array(
				'CoreExtension:register',
				'PlanProvider:register',
				'WorkflowsProvider:register',
				'WorkflowsExtension:register',
				'CoreExtension:boot',
				'PlanProvider:boot',
				'WorkflowsProvider:boot',
				'WorkflowsExtension:boot',
			),
			RecordingProvider::$log
		);
	}
}
