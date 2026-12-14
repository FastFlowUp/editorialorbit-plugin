<?php
/**
 * The shared vectors, run against this package's own copy (TC-HUB-SIG-04).
 *
 * @package EditorialOrbit\ConnectorCore\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Tests\Unit;

use EditorialOrbit\ConnectorCore\Tests\Vectors\VectorRunner;

require_once dirname( __DIR__, 2 ) . '/vectors/VectorRunner.php';

/**
 * Byte-identical canonical strings, signatures, pairing codes, content hashes and preview
 * signatures; the same verdicts. The Connector and Pro run the same file on their prefixed copies.
 *
 * @covers TC-HUB-SIG-04
 * @covers TC-HUB-SIG-01
 * @covers TC-HUB-SIG-02
 * @covers TC-HUB-SIG-03
 * @covers TC-HUB-001g
 */
final class VectorsTest extends TestCase {

	public function test_this_copy_agrees_with_every_vector(): void {
		$runner   = new VectorRunner( 'EditorialOrbit\\ConnectorCore\\' );
		$failures = $runner->run();

		$this->assertSame( array(), $failures );
		$this->assertGreaterThan( 60, $runner->checks );
	}
}
