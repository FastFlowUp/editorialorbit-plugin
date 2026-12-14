<?php
/**
 * A provider the loader cannot build: its constructor needs an argument.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Modules\Fixtures;

/**
 * Never instantiated by the loader.
 */
final class NeedsArgumentsProvider extends RecordingProvider {

	/**
	 * Needs a value.
	 *
	 * @param string $value Anything.
	 */
	public function __construct( string $value ) {
		unset( $value );
	}
}
