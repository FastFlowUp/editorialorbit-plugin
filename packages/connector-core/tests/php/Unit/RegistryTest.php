<?php
/**
 * One active copy (M2-T24, EO-HUB-007).
 *
 * @package EditorialOrbit\ConnectorCore\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use EditorialOrbit\ConnectorCore\Registry;

/**
 * Highest version boots at plugins_loaded 30, once; Pro wins ties; the state is a global so
 * prefixed copies share it.
 *
 * @covers TC-HUB-007c
 */
final class RegistryTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Registry::reset();
		Functions\when( 'has_action' )->justReturn( false );
	}

	protected function tear_down(): void {
		Registry::reset();
		parent::tear_down();
	}

	public function test_highest_version_boots_once_at_priority_30(): void {
		Actions\expectAdded( 'plugins_loaded' )->with( array( Registry::class, 'boot_winner' ), 30 )->twice();

		$booted = array();
		Registry::offer(
			'1.0.0',
			static function () use ( &$booted ): void {
				$booted[] = 'connector';
			},
			'editorialorbit-connector'
		);
		Registry::offer(
			'1.1.0',
			static function () use ( &$booted ): void {
				$booted[] = 'pro';
			},
			'editorialorbit-pro'
		);

		Registry::boot_winner();
		Registry::boot_winner();

		$this->assertSame( array( 'pro' ), $booted );
		$this->assertSame(
			array(
				'version' => '1.1.0',
				'host'    => 'editorialorbit-pro',
			),
			Registry::booted()
		);
	}

	public function test_newer_connector_beats_older_pro(): void {
		$booted = array();
		Registry::offer(
			'1.0.0',
			static function () use ( &$booted ): void {
				$booted[] = 'pro';
			},
			'editorialorbit-pro'
		);
		Registry::offer(
			'1.2.0',
			static function () use ( &$booted ): void {
				$booted[] = 'connector';
			},
			'editorialorbit-connector'
		);
		Registry::boot_winner();

		$this->assertSame( array( 'connector' ), $booted );
	}

	public function test_pro_wins_a_tie_whatever_the_order(): void {
		$booted = array();
		Registry::offer(
			'1.0.0',
			static function () use ( &$booted ): void {
				$booted[] = 'connector';
			},
			'editorialorbit-connector'
		);
		Registry::offer(
			'1.0.0',
			static function () use ( &$booted ): void {
				$booted[] = 'pro';
			},
			'editorialorbit-pro'
		);
		Registry::boot_winner();

		$this->assertSame( array( 'pro' ), $booted );
		$this->assertCount( 2, Registry::offers() );
	}

	public function test_state_lives_in_one_global_shared_by_prefixed_copies(): void {
		Registry::offer( '1.0.0', static function (): void {}, 'editorialorbit-connector' );

		$this->assertArrayHasKey( 'eorb_connector_core', $GLOBALS );
		$this->assertCount( 1, $GLOBALS['eorb_connector_core']['offers'] );
		$this->assertNull( Registry::booted() );
	}
}
