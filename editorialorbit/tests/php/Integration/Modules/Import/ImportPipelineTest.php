<?php
/**
 * The full import of the fixture bundle: order, totals, idempotency (M2-T10…T15).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Import;

use EditorialOrbit\Modules\Import\ImportRun;

/**
 * Imports `valid.zip` (the mock tenant: 7 campaigns, 20 tasks, 3 workflows, 15 files).
 */
final class ImportPipelineTest extends ImportTestCase {

	/**
	 * Valid bundle imports in dependency order.
	 *
	 * @covers TC-IMP-001b
	 * @covers TC-IMP-004
	 */
	public function test_valid_bundle_imports_in_dependency_order(): void {
		$run = $this->import( self::fixture( 'valid.zip' ) );

		$this->assertSame( ImportRun::DONE, $run->status, (string) $run->error );
		$report = $this->report( $run );
		$this->assertSame( array(), $report['validation']['errors'] );
		$this->assertSame( array(), $report['failures'], (string) wp_json_encode( $report['failures'] ) );

		$this->assertSame( 7, $report['totals']['campaigns']['created'] );
		$this->assertSame( 20, $report['totals']['tasks']['created'] );
		$this->assertSame( 3, $report['totals']['workflows']['created'] );
		$this->assertSame( 15, $report['totals']['assets']['created'] );
		$this->assertSame( 60, $report['totals']['comments']['created'] );
		$this->assertSame( 80, $report['totals']['history']['created'] );
		$this->assertSame( 10, $report['totals']['briefs']['created'] );

		$order = array_keys( $report['phases'] );
		$this->assertSame( array( 'labels', 'fields', 'users', 'teams', 'workflows', 'campaigns', 'assets', 'campaign_files', 'tasks', 'task_links', 'briefs', 'comments', 'publish_targets', 'history' ), $order );
	}
}
