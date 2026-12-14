<?php
/**
 * Puts the plugin container back as the bootstrap left it, before every integration test.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Support;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Plugin;
use PHPUnit\Runner\BeforeTestHook;
use ReflectionProperty;

/**
 * Many test base classes rebind services (fresh Plan services, a stand-in TaskLookup) and
 * some leave them changed. With campaigns, fields, multi-step workflows and sites in the same
 * suite (one plugin, ADR-024), a later test could meet a second set of repositories with
 * their own caches. Each test now starts from the bindings the bootstrap made.
 */
final class ContainerReset implements BeforeTestHook {

	/**
	 * Bindings saved after the bootstrap: factories, shared flags, built instances.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $saved = null;

	/**
	 * The module loader's loaded modules after the bootstrap. Tests that switch a module on
	 * (through `PUT /modules` or by marking it loaded) change the shared loader, so a later test
	 * would see that module as on.
	 *
	 * @var list<string>|null
	 */
	private static ?array $effective = null;

	/**
	 * Save the container as it is now. Called once by the integration bootstrap.
	 */
	public static function snapshot(): void {
		self::$saved = array();
		foreach ( self::properties() as $name => $property ) {
			self::$saved[ $name ] = (array) $property->getValue( Plugin::instance()->container() );
		}
		$loader          = self::loader();
		self::$effective = null !== $loader ? array_values( (array) self::effective_property()->getValue( $loader ) ) : null;
	}

	/**
	 * Before each test: put the saved bindings back (integration suite only).
	 *
	 * @param string $test Test name.
	 */
	public function executeBeforeTest( string $test ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- PHPUnit's interface.
		if ( null === self::$saved ) {
			return;
		}

		foreach ( self::properties() as $name => $property ) {
			$property->setValue( Plugin::instance()->container(), self::$saved[ $name ] );
		}

		$loader = self::loader();
		if ( null !== self::$effective && null !== $loader ) {
			self::effective_property()->setValue( $loader, self::$effective );
		}
	}

	/**
	 * The shared module loader, when the bootstrap built one.
	 */
	private static function loader(): ?ModuleLoader {
		$container = Plugin::instance()->container();
		if ( ! $container->has( ModuleLoader::class ) ) {
			return null;
		}
		$loader = $container->get( ModuleLoader::class );

		return $loader instanceof ModuleLoader ? $loader : null;
	}

	/**
	 * `ModuleLoader::$effective`.
	 */
	private static function effective_property(): ReflectionProperty {
		$property = new ReflectionProperty( ModuleLoader::class, 'effective' );
		$property->setAccessible( true );

		return $property;
	}

	/**
	 * The container's private arrays.
	 *
	 * @return array<string, ReflectionProperty>
	 */
	private static function properties(): array {
		$properties = array();
		foreach ( array( 'factories', 'shared', 'instances' ) as $name ) {
			$property = new ReflectionProperty( Container::class, $name );
			$property->setAccessible( true );
			$properties[ $name ] = $property;
		}

		return $properties;
	}
}
