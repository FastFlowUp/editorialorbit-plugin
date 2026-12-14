<?php
/**
 * Container tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Tests\Unit\TestCase;
use InvalidArgumentException;
use stdClass;

/**
 * The container builds bound services fresh and shares singletons.
 */
final class ContainerTest extends TestCase {

	public function test_bind_builds_a_new_value_each_time(): void {
		$container = new Container();
		$container->bind( 'thing', static fn() => new stdClass() );

		$this->assertNotSame( $container->get( 'thing' ), $container->get( 'thing' ) );
	}

	public function test_singleton_is_built_once(): void {
		$container = new Container();
		$built     = 0;
		$container->singleton(
			'thing',
			static function () use ( &$built ) {
				++$built;
				return new stdClass();
			}
		);

		$this->assertSame( $container->get( 'thing' ), $container->get( 'thing' ) );
		$this->assertSame( 1, $built );
	}

	public function test_factories_receive_the_container(): void {
		$container = new Container();
		$container->instance( 'name', 'orbit' );
		$container->bind( 'greeting', static fn( Container $c ) => 'hello ' . $c->get( 'name' ) );

		$this->assertSame( 'hello orbit', $container->get( 'greeting' ) );
	}

	public function test_unknown_id_throws(): void {
		\Brain\Monkey\Functions\when( 'esc_html' )->returnArg();
		$this->expectException( InvalidArgumentException::class );

		( new Container() )->get( 'missing' );
	}

	public function test_has(): void {
		$container = new Container();
		$container->instance( 'a', 1 );

		$this->assertTrue( $container->has( 'a' ) );
		$this->assertFalse( $container->has( 'b' ) );
	}
}
