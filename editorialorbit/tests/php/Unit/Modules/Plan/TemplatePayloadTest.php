<?php
/**
 * Template payload checks, date offsets and title placeholders (EO-PLAN-029).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Plan;

use Brain\Monkey\Functions;
use EditorialOrbit\Modules\Plan\Templates\TemplatePayload;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Pure payload rules: no database, no WordPress beyond translations.
 *
 * @covers \EditorialOrbit\Modules\Plan\Templates\TemplatePayload
 */
final class TemplatePayloadTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
	}

	/**
	 * A campaign tree is cleaned: offsets kept, unknown keys dropped, counts summed.
	 *
	 * @covers TC-PLAN-029
	 */
	public function test_clean_campaign_tree(): void {
		$errors  = array();
		$payload = TemplatePayload::clean(
			'campaign',
			array(
				'campaign' => array(
					'title'    => 'Launch {month}',
					'color'    => '#2271b1',
					'duration' => 6,
					'secret'   => 'dropped',
					'tasks'    => array(
						array(
							'title'          => 'Press release',
							'planned_offset' => 1,
							'planned_time'   => '09:30',
							'due_offset'     => '3',
							'labels'         => array( 'audience' => array( 'smb', 'SMB!' ) ),
							'fields'         => array( 'target_market' => 'EMEA' ),
							'brief'          => array( 'sections' => array( 'objective' => 'Explain' ) ),
							'content'        => 'never kept',
						),
					),
					'children' => array(
						array(
							'title'        => 'Follow-up',
							'start_offset' => 7,
						),
					),
				),
			),
			$errors
		);

		$this->assertSame( array(), $errors );
		$this->assertSame( TemplatePayload::DATES_RELATIVE, $payload['dates'] );
		$this->assertArrayNotHasKey( 'secret', $payload['campaign'] );
		$this->assertSame( 0, $payload['campaign']['start_offset'] );
		$task = $payload['campaign']['tasks'][0];
		$this->assertSame( 3, $task['due_offset'] );
		$this->assertSame( '09:30', $task['planned_time'] );
		$this->assertSame( array( 'smb' ), $task['labels']['audience'] );
		$this->assertArrayNotHasKey( 'content', $task );
		$this->assertSame( 7, $payload['campaign']['children'][0]['start_offset'] );

		$summary = TemplatePayload::summary( $payload );
		$this->assertSame( 2, $summary['campaigns'] );
		$this->assertSame( 1, $summary['tasks'] );
		$this->assertTrue( $summary['brief'] );
		$this->assertSame( 2, TemplatePayload::levels( $payload['campaign'] ) );
	}

	/**
	 * "No dates" drops every offset and time.
	 *
	 * @covers TC-PLAN-029
	 */
	public function test_no_dates_drops_offsets(): void {
		$errors  = array();
		$payload = TemplatePayload::clean(
			'task',
			array(
				'dates' => 'none',
				'task'  => array(
					'title'          => 'Release notes',
					'planned_offset' => 2,
					'due_offset'     => 4,
					'due_time'       => '17:00',
				),
			),
			$errors
		);

		$this->assertSame( array(), $errors );
		$this->assertNull( $payload['task']['planned_offset'] );
		$this->assertNull( $payload['task']['due_offset'] );
		$this->assertNull( $payload['task']['due_time'] );
	}

	/**
	 * Bad shapes are refused per field; trees deeper than 5 levels are refused.
	 */
	public function test_errors(): void {
		$deep = array( 'title' => 'L5' );
		for ( $i = 4; $i >= 1; $i-- ) {
			$deep = array(
				'title'    => 'L' . $i,
				'children' => array( $deep ),
			);
		}
		$deep['children'][0]['children'][0]['children'][0]['children'][0]['children'] = array( array( 'title' => 'L6' ) );

		$errors = array();
		TemplatePayload::clean( 'campaign', array( 'campaign' => $deep ), $errors );
		$this->assertArrayHasKey( 'payload.campaign.children.0.children.0.children.0.children.0.children', $errors );

		$errors = array();
		TemplatePayload::clean(
			'task',
			array(
				'task' => array(
					'title'          => '',
					'planned_offset' => 'soon',
					'labels'         => 'smb',
				),
			),
			$errors
		);
		$this->assertArrayHasKey( 'payload.task.title', $errors );
		$this->assertArrayHasKey( 'payload.task.planned_offset', $errors );
		$this->assertArrayHasKey( 'payload.task.labels', $errors );

		$errors = array();
		TemplatePayload::clean( 'campaign', array(), $errors );
		$this->assertArrayHasKey( 'payload', $errors );
	}

	/**
	 * Placeholders fill in; empty ones leave no stray separators; unknown ones stay.
	 *
	 * @covers TC-PLAN-029b
	 */
	public function test_fill_title(): void {
		$vars = array(
			'start_date' => '1 February 2027',
			'year'       => '2027',
			'month'      => 'February',
			'campaign'   => 'Spring launch',
		);

		$this->assertSame( 'Spring launch: press release (February 2027)', TemplatePayload::fill_title( '{campaign}: press release ({month} {year})', $vars, 'x' ) );
		$this->assertSame( 'Press release', TemplatePayload::fill_title( 'Press release – {campaign}', array(), 'x' ) );
		$this->assertSame( 'Fallback', TemplatePayload::fill_title( '{campaign}', array(), 'Fallback' ) );
		$this->assertSame( 'Keep {other}', TemplatePayload::fill_title( 'Keep {other}', $vars, 'x' ) );
	}

	/**
	 * Day arithmetic in whole days, across month ends and DST-free UTC.
	 *
	 * @covers TC-PLAN-029b
	 */
	public function test_dates(): void {
		$this->assertSame( '2027-03-03', TemplatePayload::add_days( '2027-02-01', 30 ) );
		$this->assertSame( '2027-01-29', TemplatePayload::add_days( '2027-02-01', -3 ) );
		$this->assertSame( 30, TemplatePayload::days_between( '2026-10-01', '2026-10-31' ) );
		$this->assertSame( -2, TemplatePayload::days_between( '2026-10-03', '2026-10-01' ) );
		$this->assertTrue( TemplatePayload::is_date( '2027-02-01' ) );
		$this->assertFalse( TemplatePayload::is_date( '2027-02-30' ) );
		$this->assertFalse( TemplatePayload::is_date( 'soon' ) );
	}
}
