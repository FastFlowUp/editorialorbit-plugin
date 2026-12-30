<?php
/**
 * Module registry tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Modules;

use EditorialOrbit\Core\Modules\ModuleDefinition;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * The built-in table matches settings-schema.md `eorb_modules`; a provider added later fills in the provider only.
 */
final class ModuleRegistryTest extends TestCase {

	public function test_built_in_defaults_match_the_settings_schema(): void {
		$this->assertSame(
			array(
				'plan'          => true,
				'workflows'     => true,
				'briefs'        => true,
				'plan_pro'      => true,
				'library'       => true,
				'storage'       => false,
				'ai'            => false,
				'analytics'     => true,
				'feeds'         => true,
				'focused_admin' => false,
				'sites'         => false,
				'sso'           => false,
				'agents'        => false,
				'images'        => false,
				'sign_in'       => false,
			),
			ModuleRegistry::with_built_ins()->defaults()
		);
	}

	public function test_built_in_dependencies_match_the_module_table(): void {
		$registry = ModuleRegistry::with_built_ins();
		$graph    = array();

		foreach ( $registry->all() as $key => $definition ) {
			if ( array() !== $definition->depends_on() ) {
				$graph[ $key ] = $definition->depends_on();
			}
		}

		$this->assertSame(
			array(
				'workflows' => array( 'plan' ),
				'briefs'    => array( 'workflows' ),
				'plan_pro'  => array( 'plan' ),
				'storage'   => array( 'library' ),
				'analytics' => array( 'plan' ),
				'sites'     => array( 'workflows' ),
				'agents'    => array( 'plan', 'workflows' ),
			),
			$graph
		);
	}

	public function test_every_built_in_module_has_a_provider(): void {
		$registry = ModuleRegistry::with_built_ins();

		foreach ( $registry->all() as $definition ) {
			$this->assertStringStartsWith( 'EditorialOrbit\\Modules\\', (string) $definition->provider(), $definition->key() );
		}
	}

	public function test_built_in_extensions_are_listed(): void {
		$registry = ModuleRegistry::with_built_ins();

		$core = $registry->extensions_of( ModuleRegistry::CORE );
		$this->assertContains( 'EditorialOrbit\\Core\\Fields\\FieldsExtension', $core );
		$this->assertContains( 'EditorialOrbit\\Modules\\ConnectedSite\\ConnectedSiteServiceProvider', $core );
		$this->assertSame( array( 'EditorialOrbit\\Modules\\Workflows\\MultiStepExtension' ), $registry->extensions_of( 'workflows' ) );
		// Writing without Workflows comes with Plan (R815).
		$this->assertSame( array( 'EditorialOrbit\\Modules\\Plan\\Writing\\WritingServiceProvider' ), $registry->extensions_of( 'plan' ) );
	}

	public function test_a_provider_fills_a_listed_module_but_not_the_graph(): void {
		$registry = new ModuleRegistry();
		$registry->add( ModuleDefinition::define( 'agents', null, array( 'plan', 'workflows' ), false ) );

		$this->assertTrue( $registry->add( ModuleDefinition::define( 'agents', 'Vendor\\AgentsProvider' ) ) );

		$agents = $registry->get( 'agents' );
		$this->assertNotNull( $agents );
		$this->assertSame( 'Vendor\\AgentsProvider', $agents->provider() );
		$this->assertSame( array( 'plan', 'workflows' ), $agents->depends_on() );
		$this->assertFalse( $agents->default_on() );
	}

	public function test_first_provider_wins(): void {
		$registry = ModuleRegistry::with_built_ins();

		$this->assertFalse( $registry->add( ModuleDefinition::define( 'plan', 'Vendor\\OtherPlan' ) ), 'Plan already has a provider.' );
		$this->assertFalse( $registry->add( ModuleDefinition::define( 'ai', 'Vendor\\Ai' ) ), 'AI already has a provider.' );
		$this->assertTrue( $registry->add( ModuleDefinition::define( 'vendor_x', 'Vendor\\X' ) ) );
		$this->assertFalse( $registry->add( ModuleDefinition::define( 'vendor_x', 'Vendor\\X2' ) ) );
		$this->assertSame( 'EditorialOrbit\\Modules\\Plan\\PlanServiceProvider', $registry->get( 'plan' )?->provider() );
	}

	public function test_new_keys_are_added_as_given(): void {
		$registry = new ModuleRegistry();
		$registry->add( ModuleDefinition::define( 'extra', 'Vendor\\Extra', array( 'plan' ), false ) );

		$this->assertSame( array( 'extra' ), $registry->keys() );
		$this->assertSame( array( 'extra' => false ), $registry->defaults() );
	}

	public function test_extensions_are_kept_per_parent_once(): void {
		$registry = new ModuleRegistry();
		$registry->extend( 'workflows', '\\Vendor\\WorkflowsPro' );
		$registry->extend( 'workflows', 'Vendor\\WorkflowsPro' );
		$registry->extend( ModuleRegistry::CORE, 'Vendor\\Fields' );

		$this->assertSame( array( 'Vendor\\WorkflowsPro' ), $registry->extensions_of( 'workflows' ) );
		$this->assertSame( array( 'Vendor\\Fields' ), $registry->extensions_of( 'core' ) );
		$this->assertSame( array(), $registry->extensions_of( 'library' ) );
	}
}
