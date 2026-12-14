<?php
/**
 * `wp editorialorbit modules` tests, with a stand-in for WP-CLI.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Cli;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Cli\ModulesCommand;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Modules\ModuleDefinition;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Core\Settings\ModuleSwitcher;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\BriefsProvider;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\PlanProvider;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\WorkflowsProvider;
use EditorialOrbit\Tests\Unit\TestCase;
use RuntimeException;
use WP_CLI;

require_once __DIR__ . '/Fixtures/wp-cli.php';

/**
 * List, enable and disable through the same switching rules as REST, with source `cli`.
 */
final class ModulesCommandTest extends TestCase {

	/**
	 * Stored `eorb_modules`.
	 *
	 * @var array<string, bool>
	 */
	private array $stored = array();

	protected function set_up(): void {
		parent::set_up();
		WP_CLI::$lines = array();
		$this->stored  = array(
			'plan'      => true,
			'workflows' => true,
			'briefs'    => true,
			'ai'        => false,
		);

		Functions\stubTranslationFunctions();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'get_option' )->alias(
			function ( string $name, $fallback = false ) {
				if ( ModuleLoader::OPTION === $name ) {
					return $this->stored;
				}
				return $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->stored = $value;
				return true;
			}
		);
	}

	/**
	 * The command over plan ← workflows ← briefs and an `ai` module that has no code yet.
	 */
	private function command(): ModulesCommand {
		$registry = new ModuleRegistry();
		$registry->add( ModuleDefinition::define( 'plan', PlanProvider::class ) );
		$registry->add( ModuleDefinition::define( 'workflows', WorkflowsProvider::class, array( 'plan' ) ) );
		$registry->add( ModuleDefinition::define( 'briefs', BriefsProvider::class, array( 'workflows' ) ) );
		$registry->add( ModuleDefinition::define( 'ai', null, array(), false ) );

		$resolver  = new DependencyResolver( $registry );
		$container = new Container();
		$loader    = new ModuleLoader( $container, $registry, $resolver, array() );

		return new ModulesCommand( new ModuleSwitcher( $container, $registry, $resolver, $loader ), $resolver );
	}

	/**
	 * Disabling fires `eorb_module_toggled` with source `cli` and the WP-CLI user.
	 *
	 * @covers TC-CORE-002d
	 */
	public function test_disable_fires_the_hook_with_source_cli(): void {
		Actions\expectDone( 'eorb_module_toggled' )->once()->with( 'briefs', false, 3, ModuleSwitcher::SOURCE_CLI );

		$this->command()->disable( array( 'briefs' ), array() );

		$this->assertFalse( $this->stored['briefs'] );
		$this->assertSame( array( 'success: Turned off: briefs. Their data is kept.' ), WP_CLI::$lines );
	}

	/**
	 * Dependants turn off only after confirmation (`--yes`).
	 *
	 * @covers TC-CORE-003c
	 */
	public function test_disable_with_dependants_asks_first(): void {
		try {
			$this->command()->disable( array( 'plan' ), array() );
			$this->fail( 'Expected the confirmation to stop the command.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'not confirmed', $e->getMessage() );
		}
		$this->assertTrue( $this->stored['plan'] );

		$this->command()->disable( array( 'plan' ), array( 'yes' => true ) );

		$this->assertFalse( $this->stored['plan'] );
		$this->assertFalse( $this->stored['workflows'] );
		$this->assertFalse( $this->stored['briefs'] );
		$this->assertStringContainsString( 'workflows, briefs', WP_CLI::$lines[0] );
	}

	/**
	 * Enable turns dependencies on too.
	 *
	 * @covers TC-CORE-003
	 */
	public function test_enable_adds_dependencies(): void {
		$this->stored = array(
			'plan'      => false,
			'workflows' => false,
			'briefs'    => false,
		);

		$this->command()->enable( array( 'briefs' ), array() );

		$this->assertSame( array( 'success: Turned on: plan, workflows, briefs.' ), WP_CLI::$lines );
	}

	/**
	 * A module that has no code yet is refused with the REST message.
	 *
	 * @covers TC-SET-008c
	 */
	public function test_enable_module_without_code_fails(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'ai isn\'t available yet.' );

		$this->command()->enable( array( 'ai' ), array() );
	}

	/**
	 * Unknown keys are refused by name.
	 */
	public function test_unknown_key_fails(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Unknown module: nope.' );

		$this->command()->enable( array( 'nope' ), array() );
	}

	/**
	 * List prints one row per module.
	 */
	public function test_list_prints_every_module(): void {
		$rows = array();
		Functions\when( 'WP_CLI\Utils\format_items' )->alias(
			function ( string $format, array $items ) use ( &$rows ): void {
				$rows = $items;
			}
		);

		$this->command()->list_( array(), array() );

		$this->assertSame( array( 'plan', 'workflows', 'briefs', 'ai' ), array_column( $rows, 'key' ) );
		$this->assertSame( 'plan, workflows', $rows[2]['depends'] );
		$this->assertSame( 'not_available', $rows[3]['locked'] );
		$this->assertArrayNotHasKey( 'tier', $rows[0] );
	}
}
