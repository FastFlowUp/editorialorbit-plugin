<?php
/**
 * Plugin boot tests.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core;

use Brain\Monkey\Actions;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Providers register before any boots, and boot happens once.
 */
final class PluginTest extends TestCase {

	protected function tear_down(): void {
		Plugin::reset();
		parent::tear_down();
	}

	public function test_boot_runs_every_provider_and_fires_eorb_loaded_once(): void {
		$plugin   = new Plugin( null, array() );
		$provider = new RecordingProvider();
		$plugin->add_provider( $provider );

		Actions\expectDone( 'eorb_loaded' )->once()->with( $plugin );

		$plugin->boot();
		$plugin->boot();

		$this->assertSame( array( 'register', 'boot' ), $provider->calls );
	}

	public function test_provider_added_after_boot_boots_at_once(): void {
		$plugin = new Plugin( null, array() );
		$plugin->boot();

		$provider = new RecordingProvider();
		$plugin->add_provider( $provider );

		$this->assertSame( array( 'register', 'boot' ), $provider->calls );
	}

	public function test_same_provider_class_is_added_once(): void {
		$plugin = new Plugin( null, array() );
		$plugin->add_provider( new RecordingProvider() );
		$plugin->add_provider( new RecordingProvider() );

		$this->assertCount( 1, $plugin->providers() );
	}

	public function test_container_holds_the_plugin(): void {
		$plugin = new Plugin( null, array() );

		$this->assertSame( $plugin, $plugin->container()->get( Plugin::class ) );
		$this->assertSame( $plugin->container(), $plugin->container()->get( Container::class ) );
	}
}

/**
 * A provider that records what was called on it.
 */
final class RecordingProvider implements ServiceProvider {

	/**
	 * Calls, in order.
	 *
	 * @var string[]
	 */
	public array $calls = array();

	public function register( Container $container ): void {
		$this->calls[] = 'register';
	}

	public function boot(): void {
		$this->calls[] = 'boot';
	}

	public function activate(): void {
		$this->calls[] = 'activate';
	}

	public function deactivate(): void {
		$this->calls[] = 'deactivate';
	}
}
