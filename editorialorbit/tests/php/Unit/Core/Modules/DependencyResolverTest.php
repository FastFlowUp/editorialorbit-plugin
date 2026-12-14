<?php
/**
 * Dependency resolver tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Modules;

use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Modules\ModuleDefinition;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * A module whose dependency is off (or unknown) never loads; order is deterministic.
 */
final class DependencyResolverTest extends TestCase {

	/**
	 * TC-CORE-003e: every on/off combination of the Module switches table.
	 *
	 * The case was written for 11 modules; the table now has 15 keys
	 * (settings-schema.md `eorb_modules`), so all 2^15 combinations are checked.
	 *
	 * @covers TC-CORE-003e
	 */
	public function test_no_combination_loads_a_module_whose_dependency_is_off(): void {
		$registry = ModuleRegistry::with_built_ins();
		$resolver = new DependencyResolver( $registry );
		$keys     = $registry->keys();
		$count    = count( $keys );

		for ( $mask = 0; $mask < ( 1 << $count ); $mask++ ) {
			$candidates = array();
			foreach ( $keys as $i => $key ) {
				$candidates[ $key ] = (bool) ( $mask & ( 1 << $i ) );
			}

			$effective = $resolver->resolve( $candidates );
			$position  = array_flip( $effective );

			foreach ( $effective as $key ) {
				$this->assertTrue( $candidates[ $key ], "{$key} loaded while switched off (mask {$mask})" );

				foreach ( (array) $registry->get( $key )?->depends_on() as $dependency ) {
					$this->assertArrayHasKey( $dependency, $position, "{$key} loaded without {$dependency} (mask {$mask})" );
					$this->assertLessThan( $position[ $key ], $position[ $dependency ], "{$dependency} must load before {$key}" );
				}
			}

			// Maximal: a candidate whose dependencies all loaded must load too.
			foreach ( $keys as $key ) {
				$deps_loaded = array_diff( (array) $registry->get( $key )?->depends_on(), $effective ) === array();
				if ( $candidates[ $key ] && $deps_loaded ) {
					$this->assertArrayHasKey( $key, $position, "{$key} should load (mask {$mask})" );
				}
			}
		}
	}

	/**
	 * The same input always gives the same order.
	 *
	 * @covers TC-CORE-003e
	 */
	public function test_resolution_is_deterministic(): void {
		$resolver   = new DependencyResolver( ModuleRegistry::with_built_ins() );
		$candidates = array_fill_keys( ModuleRegistry::with_built_ins()->keys(), true );

		$first = $resolver->resolve( $candidates );

		$this->assertSame( $first, $resolver->resolve( array_reverse( $candidates, true ) ) );
		$this->assertSame( $first, ( new DependencyResolver( ModuleRegistry::with_built_ins() ) )->resolve( $candidates ) );
		$this->assertSame( array( 'plan', 'workflows', 'briefs' ), array_slice( $first, 0, 3 ) );
	}

	/**
	 * TC-CORE-003d at unit level: Workflows off, Briefs on → Briefs is not loaded.
	 *
	 * @covers TC-CORE-003d
	 */
	public function test_module_with_dependency_off_is_not_loaded_even_if_its_flag_is_on(): void {
		$resolver = new DependencyResolver( ModuleRegistry::with_built_ins() );

		$effective = $resolver->resolve(
			array(
				'plan'      => true,
				'workflows' => false,
				'briefs'    => true,
			)
		);

		$this->assertSame( array( 'plan' ), $effective );
	}

	/**
	 * TC-CORE-001f: a fake module whose dependency is unknown is skipped without throwing.
	 *
	 * @covers TC-CORE-001f
	 */
	public function test_unknown_dependency_is_skipped_without_throwing(): void {
		$registry = new ModuleRegistry();
		$registry->add( ModuleDefinition::define( 'plan', 'Vendor\\Plan' ) );
		$registry->add( ModuleDefinition::define( 'fake', 'Vendor\\Fake', array( 'does_not_exist' ) ) );

		$effective = ( new DependencyResolver( $registry ) )->resolve(
			array(
				'plan' => true,
				'fake' => true,
			)
		);

		$this->assertSame( array( 'plan' ), $effective );
	}

	public function test_cycles_never_load(): void {
		$registry = new ModuleRegistry();
		$registry->add( ModuleDefinition::define( 'alpha', 'Vendor\\A', array( 'beta' ) ) );
		$registry->add( ModuleDefinition::define( 'beta', 'Vendor\\B', array( 'alpha' ) ) );
		$registry->add( ModuleDefinition::define( 'gamma', 'Vendor\\C' ) );

		$resolver = new DependencyResolver( $registry );

		$this->assertSame(
			array( 'gamma' ),
			$resolver->resolve(
				array(
					'alpha' => true,
					'beta'  => true,
					'gamma' => true,
				)
			)
		);
		$this->assertCount( 3, $resolver->order() );
	}

	/**
	 * EO-CORE-003 AC1 support: turning Briefs on also needs Plan and Workflows.
	 *
	 * @covers TC-CORE-003
	 */
	public function test_dependencies_are_transitive_and_dependencies_first(): void {
		$resolver = new DependencyResolver( ModuleRegistry::with_built_ins() );

		$this->assertSame( array( 'plan', 'workflows' ), $resolver->dependencies( 'briefs' ) );
		$this->assertSame( array( 'plan', 'workflows' ), $resolver->dependencies( 'agents' ) );
		$this->assertSame( array(), $resolver->dependencies( 'plan' ) );
	}

	/**
	 * EO-CORE-003 AC2 support: turning Plan off lists its dependants.
	 *
	 * @covers TC-CORE-003b
	 * @covers TC-CORE-003c
	 */
	public function test_dependants_are_transitive(): void {
		$resolver = new DependencyResolver( ModuleRegistry::with_built_ins() );

		$this->assertSame( array( 'workflows', 'briefs', 'plan_pro', 'analytics', 'sites', 'agents' ), $resolver->dependants( 'plan' ) );
		$this->assertSame( array( 'storage' ), $resolver->dependants( 'library' ) );
		$this->assertSame( array(), $resolver->dependants( 'feeds' ) );
	}
}
