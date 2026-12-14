<?php
/**
 * Module switching rules (dependencies, entitlements, saving, the toggle hook).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Settings;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Modules\ModuleDefinition;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Settings\ModuleSwitcher;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\BriefsProvider;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\PlanProvider;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\RecordingProvider;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\StorageProvider;
use EditorialOrbit\Tests\Unit\Core\Modules\Fixtures\WorkflowsProvider;
use EditorialOrbit\Tests\Unit\TestCase;
use Mockery;

/**
 * EO-CORE-002, EO-CORE-003 and EO-SET-008 at the service level; the REST and
 * WordPress-level cases live in tests/php/Integration/Core/Settings.
 */
final class ModuleSwitcherTest extends TestCase {

	/**
	 * Stored `eorb_modules`; null means missing.
	 *
	 * @var mixed
	 */
	private $stored = null;

	/**
	 * Options written, as [name, value].
	 *
	 * @var array<int, array{0: string, 1: mixed}>
	 */
	private array $writes = array();

	protected function set_up(): void {
		parent::set_up();
		RecordingProvider::$log = array();
		$this->stored           = null;
		$this->writes           = array();

		Functions\stubTranslationFunctions();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'get_option' )->alias(
			function ( string $name, $fallback = false ) {
				return ModuleLoader::OPTION === $name && null !== $this->stored ? $this->stored : $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->writes[] = array( $name, $value );
				if ( ModuleLoader::OPTION === $name ) {
					$this->stored = $value;
				}
				return true;
			}
		);
	}

	/**
	 * Plan ← Workflows ← Briefs, a Storage module that needs Plan, and an AI module that
	 * needs Plan and has no code yet.
	 */
	private function registry(): ModuleRegistry {
		$registry = new ModuleRegistry();
		$registry->add( ModuleDefinition::define( 'plan', PlanProvider::class ) );
		$registry->add( ModuleDefinition::define( 'workflows', WorkflowsProvider::class, array( 'plan' ) ) );
		$registry->add( ModuleDefinition::define( 'briefs', BriefsProvider::class, array( 'workflows' ) ) );
		$registry->add( ModuleDefinition::define( 'storage', StorageProvider::class, array( 'plan' ), false ) );
		$registry->add( ModuleDefinition::define( 'ai', null, array( 'plan' ), false ) );

		return $registry;
	}

	/**
	 * A switcher over the fixture registry.
	 *
	 * @param array<int, string> $forced_off Keys forced off.
	 * @param ModuleLoader|null  $loader     Loader to use.
	 */
	private function switcher( array $forced_off = array(), ?ModuleLoader &$loader = null ): ModuleSwitcher {
		$registry  = $this->registry();
		$resolver  = new DependencyResolver( $registry );
		$container = new Container();
		$loader    = new ModuleLoader( $container, $registry, $resolver, $forced_off );

		return new ModuleSwitcher( $container, $registry, $resolver, $loader );
	}

	/**
	 * Capture a refusal.
	 *
	 * @param callable $callback Runs the change.
	 */
	private function refusal( callable $callback ): RestError {
		try {
			$callback();
		} catch ( RestError $e ) {
			return $e;
		}

		$this->fail( 'Expected a RestError.' );
	}

	/**
	 * Turning Briefs on turns Plan and Workflows on too and lists them; one hook per module.
	 *
	 * @covers TC-CORE-003
	 * @covers TC-CORE-002d
	 */
	public function test_turning_on_adds_dependencies(): void {
		$this->stored = array(
			'plan'      => false,
			'workflows' => false,
			'briefs'    => false,
		);

		Actions\expectDone( 'eorb_module_toggled' )->times( 3 )->with( Mockery::anyOf( 'plan', 'workflows', 'briefs' ), true, 7, ModuleSwitcher::SOURCE_REST );

		$change = $this->switcher()->change( array( 'briefs' => true ), false, 7, ModuleSwitcher::SOURCE_REST );

		$this->assertSame( array( 'plan', 'workflows', 'briefs' ), $change['added'] );
		$this->assertSame( array(), $change['removed'] );
		$this->assertTrue( $this->stored['plan'] );
		$this->assertTrue( $this->stored['workflows'] );
		$this->assertTrue( $this->stored['briefs'] );
		$this->assertFalse( $this->stored['storage'] );
	}

	/**
	 * Plan off with active dependants: 409 with the dependants and nothing saved; with confirm all three go.
	 *
	 * @covers TC-CORE-003c
	 */
	public function test_turning_off_with_dependants_needs_confirmation(): void {
		$this->stored = array(
			'plan'      => true,
			'workflows' => true,
			'briefs'    => true,
		);

		$error = $this->refusal( fn() => $this->switcher()->change( array( 'plan' => false ), false, 1, ModuleSwitcher::SOURCE_REST ) );
		$data  = ( new \ReflectionProperty( RestError::class, 'data' ) )->getValue( $error ); // WP_Error isn't loaded in the unit suite.

		$this->assertSame( 'eorb_confirm_required', $error->error_code() );
		$this->assertSame( 409, $error->status() );
		$this->assertIsArray( $data );
		$this->assertSame( array( 'workflows', 'briefs' ), $data['dependants'] );
		$this->assertSame( array(), $this->writes );

		$change = $this->switcher()->change( array( 'plan' => false ), true, 1, ModuleSwitcher::SOURCE_REST );

		$this->assertSame( array( 'plan', 'workflows', 'briefs' ), $change['removed'] );
		$this->assertFalse( $this->stored['plan'] );
		$this->assertFalse( $this->stored['workflows'] );
		$this->assertFalse( $this->stored['briefs'] );
	}

	/**
	 * A dependant that has no code yet isn't listed and keeps its switch.
	 *
	 * @covers TC-CORE-003c
	 */
	public function test_dependant_without_code_is_left_alone(): void {
		$this->stored = array(
			'plan'      => true,
			'workflows' => false,
			'briefs'    => false,
			'storage'   => false,
			'ai'        => true,
		);

		$change = $this->switcher()->change( array( 'plan' => false ), false, 1, ModuleSwitcher::SOURCE_REST );

		$this->assertSame( array( 'plan' ), $change['removed'] );
		$this->assertTrue( $this->stored['ai'] );
	}

	/**
	 * Naming every dependant in the request needs no confirmation.
	 *
	 * @covers TC-CORE-003c
	 */
	public function test_named_dependants_need_no_confirmation(): void {
		$change = $this->switcher()->change(
			array(
				'plan'      => false,
				'workflows' => false,
				'briefs'    => false,
			),
			false,
			1,
			ModuleSwitcher::SOURCE_REST
		);

		$this->assertSame( array( 'plan', 'workflows', 'briefs' ), $change['removed'] );
	}

	/**
	 * A module that has no code yet can't be turned on: `409 eorb_module_unavailable`.
	 *
	 * @covers TC-SET-008c
	 */
	public function test_module_without_code_is_refused(): void {
		$error = $this->refusal( fn() => $this->switcher()->change( array( 'ai' => true ), false, 1, ModuleSwitcher::SOURCE_REST ) );

		$this->assertSame( 'eorb_module_unavailable', $error->error_code() );
		$this->assertSame( 409, $error->status() );
		$this->assertSame( array(), $this->writes );
	}

	/**
	 * Storage turns on and its provider's activate() runs (it boots on the next request).
	 */
	public function test_turning_on_runs_the_provider_activate(): void {
		$this->stored = array( 'plan' => true );

		$change = $this->switcher()->change( array( 'storage' => true ), false, 1, ModuleSwitcher::SOURCE_REST );

		$this->assertSame( array( 'storage' ), $change['added'] );
		$this->assertSame( array( 'StorageProvider:register', 'StorageProvider:activate' ), RecordingProvider::$log );
	}

	/**
	 * Turning off a module that loaded this request runs its deactivate(); nothing else is written.
	 *
	 * @covers TC-CORE-002
	 */
	public function test_turning_off_only_changes_the_switch(): void {
		$this->stored = array(
			'plan'      => true,
			'workflows' => true,
			'briefs'    => true,
		);

		$loader   = null;
		$switcher = $this->switcher( array(), $loader );
		$this->assertInstanceOf( ModuleLoader::class, $loader );
		$loader->load();
		RecordingProvider::$log = array();
		$this->writes           = array();

		$switcher->change( array( 'briefs' => false ), false, 1, ModuleSwitcher::SOURCE_CLI );

		$this->assertSame( array( 'BriefsProvider:deactivate' ), RecordingProvider::$log );
		$this->assertCount( 1, $this->writes );
		$this->assertSame( ModuleLoader::OPTION, $this->writes[0][0] );
	}

	/**
	 * Unknown keys and self-contradicting requests are refused with `400 rest_invalid_param`.
	 */
	public function test_invalid_requests_are_refused(): void {
		$unknown = $this->refusal( fn() => $this->switcher()->change( array( 'nope' => true ), false, 1, ModuleSwitcher::SOURCE_REST ) );
		$this->assertSame( 'rest_invalid_param', $unknown->error_code() );
		$this->assertSame( 400, $unknown->status() );

		$contradiction = $this->refusal(
			fn() => $this->switcher()->change(
				array(
					'plan'   => false,
					'briefs' => true,
				),
				true,
				1,
				ModuleSwitcher::SOURCE_REST
			)
		);
		$this->assertSame( 'rest_invalid_param', $contradiction->error_code() );
		$this->assertSame( array(), $this->writes );
	}

	/**
	 * No change, no write and no hook.
	 */
	public function test_unchanged_request_writes_nothing(): void {
		$this->stored = array( 'plan' => true );
		Actions\expectDone( 'eorb_module_toggled' )->never();

		$change = $this->switcher()->change( array( 'plan' => true ), false, 1, ModuleSwitcher::SOURCE_REST );

		$this->assertSame( array(), $change['added'] );
		$this->assertSame( array(), $this->writes );
	}

	/**
	 * Keys an inactive add-on stored are kept when saving.
	 */
	public function test_unknown_stored_keys_are_kept(): void {
		$this->stored = array(
			'plan'        => true,
			'addon_thing' => true,
		);

		$this->switcher()->change( array( 'briefs' => true ), false, 1, ModuleSwitcher::SOURCE_REST );

		$this->assertTrue( $this->stored['addon_thing'] );
	}

	/**
	 * A module whose dependency is off is switched on but not effective.
	 *
	 * @covers TC-CORE-003d
	 */
	public function test_effective_follows_dependencies(): void {
		$this->stored = array(
			'plan'      => true,
			'workflows' => false,
			'briefs'    => true,
		);

		$switcher = $this->switcher();

		$this->assertTrue( $switcher->switches()['briefs'] );
		$this->assertSame( array( 'plan' ), $switcher->effective() );
	}

	/**
	 * Lock reasons: forced off by the constant, or no code yet.
	 *
	 * @covers TC-CORE-001e
	 */
	public function test_lock_reasons(): void {
		$switcher = $this->switcher( array( 'briefs' ) );

		$this->assertSame( ModuleSwitcher::LOCK_FORCED_OFF, $switcher->lock( 'briefs' ) );
		$this->assertNull( $switcher->lock( 'plan' ) );
		$this->assertNull( $switcher->lock( 'storage' ) );
		$this->assertSame( ModuleSwitcher::LOCK_NOT_AVAILABLE, $switcher->lock( 'ai' ) );
	}
}
