<?php
/**
 * A module provider that records each lifecycle call in a shared log.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Modules\Fixtures;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;

/**
 * Concrete fixtures extend this; the log holds "ShortClass:method" entries in call order.
 */
abstract class RecordingProvider implements ServiceProvider {

	/**
	 * Every call, in order, across all fixtures.
	 *
	 * @var string[]
	 */
	public static array $log = array();

	/**
	 * Record a call.
	 *
	 * @param string $method Lifecycle method.
	 */
	private function record( string $method ): void {
		$parts       = explode( '\\', static::class );
		self::$log[] = end( $parts ) . ':' . $method;
	}

	public function register( Container $container ): void {
		$this->record( 'register' );
	}

	public function boot(): void {
		$this->record( 'boot' );
	}

	public function activate(): void {
		$this->record( 'activate' );
	}

	public function deactivate(): void {
		$this->record( 'deactivate' );
	}
}
