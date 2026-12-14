<?php
/**
 * The shared connector vectors on Pro's prefixed copy of connector-core (M2-T24, M2-T25).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Sites;

use EditorialOrbit\ConnectorCore\Tests\Vectors\VectorRunner;
use PHPUnit\Framework\TestCase;

/**
 * Pro (the main site) must sign and verify byte for byte like the Connector (TC-HUB-SIG-04):
 * same canonical strings, signatures, pairing codes, content hashes and verdicts.
 *
 * @covers TC-HUB-SIG-04
 */
final class ConnectorVectorsTest extends TestCase {

	public function test_pro_copy_agrees_with_every_vector(): void {
		$root = dirname( __DIR__, 5 );
		require_once $root . '/vendor-prefixed/autoload.php';
		require_once $root . '/vendor/editorialorbit/connector-core/tests/vectors/VectorRunner.php';

		$this->assertTrue( class_exists( 'EditorialOrbit\\Vendor\\EditorialOrbit\\ConnectorCore\\Registry' ), 'Strauss prefixed connector-core into EditorialOrbit\\Vendor\\.' );

		$runner = new VectorRunner( 'EditorialOrbit\\Vendor\\EditorialOrbit\\ConnectorCore\\' );

		$this->assertSame( array(), $runner->run() );
		$this->assertGreaterThan( 60, $runner->checks );
	}
}
