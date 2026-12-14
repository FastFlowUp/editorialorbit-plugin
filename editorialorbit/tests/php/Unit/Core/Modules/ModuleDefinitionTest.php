<?php
/**
 * Module definition tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Modules;

use Brain\Monkey\Functions;
use EditorialOrbit\Core\Modules\ModuleDefinition;
use EditorialOrbit\Tests\Unit\TestCase;
use InvalidArgumentException;

/**
 * Definitions are validated and immutable.
 */
final class ModuleDefinitionTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'esc_html' )->returnArg();
	}

	public function test_define_factory(): void {
		$plan = ModuleDefinition::define( 'plan', '\\Vendor\\PlanProvider' );
		$ai   = ModuleDefinition::define( 'ai', 'Vendor\\AiProvider', array(), false );

		$this->assertTrue( $plan->default_on() );
		$this->assertSame( 'Vendor\\PlanProvider', $plan->provider() );
		$this->assertFalse( $ai->default_on() );
		$this->assertSame( array(), $ai->depends_on() );
	}

	public function test_with_provider_returns_a_copy(): void {
		$placeholder = ModuleDefinition::define( 'storage', null, array( 'library' ) );
		$filled      = $placeholder->with_provider( 'Vendor\\StorageProvider' );

		$this->assertNull( $placeholder->provider() );
		$this->assertSame( 'Vendor\\StorageProvider', $filled->provider() );
		$this->assertSame( array( 'library' ), $filled->depends_on() );
	}

	/**
	 * Bad keys.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function bad_keys(): array {
		return array(
			'empty'      => array( '' ),
			'upper case' => array( 'Plan' ),
			'dash'       => array( 'plan-pro' ),
			'core'       => array( 'core' ),
		);
	}

	/**
	 * Refuses bad keys.
	 *
	 * @dataProvider bad_keys
	 *
	 * @param string $key Key.
	 */
	public function test_bad_keys_are_refused( string $key ): void {
		$this->expectException( InvalidArgumentException::class );
		ModuleDefinition::define( $key, null );
	}

	public function test_self_dependency_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );
		ModuleDefinition::define( 'plan', null, array( 'plan' ) );
	}
}
