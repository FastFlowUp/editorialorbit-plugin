<?php
/**
 * The event list, its defaults and the copy filling.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Notifications;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Notifications\EmailRenderer;
use EditorialOrbit\Core\Notifications\EventTypes;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Notifications.md §3 and §4 (R25, R51c, R73).
 */
final class EventTypesTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
	}

	/**
	 * 25 user events, with `site_post_changed` (R51c), `brand_check_issues` (R73) and
	 * `agent_disconnected` (R600), in 24 preference rows (`sent_back` follows `changes_requested`, R94); the parked intake keys are absent.
	 */
	public function test_25_user_events_with_their_email_defaults(): void {
		$defaults = EventTypes::email_defaults();

		$this->assertCount( 24, $defaults );
		$this->assertArrayNotHasKey( 'sent_back', $defaults );
		$this->assertSame( 'changes_requested', EventTypes::preference_key( 'sent_back' ) );
		$this->assertSame( 'approved', EventTypes::preference_key( 'approved' ) );
		$this->assertTrue( $defaults['site_post_changed'] );
		$this->assertFalse( $defaults['brand_check_issues'] );
		$this->assertTrue( $defaults['agent_disconnected'] );
		$this->assertTrue( $defaults['assigned'] );
		$this->assertFalse( $defaults['watched_task_changed'] );
		$this->assertArrayNotHasKey( 'intake_received', $defaults );
		$this->assertArrayNotHasKey( 'publishing_paused', $defaults );
		$this->assertSame( array( 'gate_overridden' ), EventTypes::email_locked_events() );
	}

	/**
	 * `publishing_paused` is an admin alert: always email, no per-user switch (R51c).
	 *
	 * @covers TC-CORE-009m
	 */
	public function test_admin_alerts_are_always_on(): void {
		$type = EventTypes::get( 'publishing_paused' );

		$this->assertNotNull( $type );
		$this->assertSame( EventTypes::GROUP_ADMIN, $type['group'] );
		$this->assertTrue( $type['default_email'] );
		$this->assertTrue( $type['email_locked'] );
		$this->assertCount( 25 + count( EventTypes::ADMIN_ALERTS ), EventTypes::all() );
		$this->assertSame( EventTypes::GROUP_USER, EventTypes::get( 'sent_back' )['group'] ?? null );
	}

	public function test_filter_adds_and_normalises_event_types(): void {
		Filters\expectApplied( 'eorb_notification_event_types' )->andReturnUsing(
			static function ( array $types ): array {
				$types['pro_thing'] = array(
					'label'         => 'A Pro thing happens',
					'default_email' => true,
					'in_app'        => '{actor} did a Pro thing',
				);
				$types['Bad Key']   = array( 'label' => 'ignored' );

				return $types;
			}
		);

		$all = EventTypes::all();

		$this->assertArrayHasKey( 'pro_thing', $all );
		$this->assertArrayNotHasKey( 'Bad Key', $all );
		$this->assertSame( EventTypes::GROUP_USER, $all['pro_thing']['group'] );
		$this->assertTrue( $all['pro_thing']['default_in_app'] );
		$this->assertFalse( $all['pro_thing']['email_locked'] );
	}

	public function test_fill_replaces_placeholders_and_drops_unknown_ones(): void {
		$this->assertSame(
			'Priya gave you "Launch" (Review)',
			EventTypes::fill(
				'{actor} gave you "{task}" ({step})',
				array(
					'actor' => 'Priya',
					'task'  => 'Launch',
					'step'  => 'Review',
				)
			)
		);
		$this->assertSame( 'Due soon:', EventTypes::fill( 'Due soon: {nothing}', array() ) );
	}

	public function test_fill_names_a_task_without_a_title(): void {
		$this->assertSame(
			'"Untitled task" is due in 22 hours',
			EventTypes::fill(
				'"{task}" is due {relative}',
				array(
					'task'     => '  ',
					'relative' => 'in 22 hours',
				)
			)
		);
		$this->assertSame( '"Untitled task" is due soon', EventTypes::fill( '"{task}" is due soon', array() ) );
	}

	/**
	 * Subject: `[{site}] …`, at most 78 characters, the task title shortened with "…".
	 *
	 * @covers TC-CORE-010
	 */
	public function test_subject_is_capped_by_shortening_the_task(): void {
		$renderer = new EmailRenderer();
		$vars     = array(
			'site' => 'Lumen',
			'task' => str_repeat( 'Introducing Lumen 3.0 faster dashboards ', 4 ),
		);

		$subject = $renderer->subject( 'Ready for your approval: {task}', $vars );

		$this->assertLessThanOrEqual( 78, mb_strlen( $subject ) );
		$this->assertStringStartsWith( '[Lumen] Ready for your approval: Introducing', $subject );
		$this->assertStringEndsWith( '…', $subject );
		$this->assertSame(
			'[Lumen] Approved: Short',
			$renderer->subject(
				'Approved: {task}',
				array(
					'site' => 'Lumen',
					'task' => 'Short',
				)
			)
		);
	}

	/**
	 * Task and campaign emails carry the reference instead of the site name (R172); the
	 * drawer heading reads `TSK-41 · Pricing explainer`.
	 *
	 * @covers TC-CORE-010h
	 * @covers TC-CORE-009o
	 */
	public function test_subject_and_heading_carry_the_reference(): void {
		$renderer = new EmailRenderer();

		$this->assertSame(
			'[TSK-41] Ready for your approval: Pricing explainer',
			$renderer->subject(
				'Ready for your approval: {task}',
				array(
					'site' => 'Lumen',
					'ref'  => 'TSK-41',
					'task' => 'Pricing explainer',
				)
			)
		);
		$this->assertSame(
			'[CPN-3] Launch week is At risk',
			$renderer->subject(
				'{campaign} is {health}',
				array(
					'site'     => 'Lumen',
					'ref'      => 'CPN-3',
					'campaign' => 'Launch week',
					'health'   => 'At risk',
				)
			)
		);
		$this->assertSame(
			'[Lumen] Import finished',
			$renderer->subject(
				'Import finished',
				array(
					'site' => 'Lumen',
					'ref'  => '',
				)
			)
		);

		$row = array(
			'id'           => 1,
			'user_id'      => 2,
			'event_type'   => 'approved',
			'task_id'      => 41,
			'object_type'  => null,
			'object_id'    => null,
			'actor_id'     => 0,
			'data'         => array(),
			'link'         => '',
			'group_key'    => null,
			'read_at'      => null,
			'email_status' => 'none',
			'emailed_at'   => null,
			'created_at'   => '2026-12-04 10:00:00',
		);
		$this->assertSame( 'TSK-41', EmailRenderer::ref( $row ) );
		$this->assertSame(
			'CPN-3',
			EmailRenderer::ref(
				array(
					'task_id'     => null,
					'object_type' => 'campaign',
					'object_id'   => 3,
				) + $row
			)
		);
		$this->assertSame( '', EmailRenderer::ref( array( 'task_id' => null ) + $row ) );

		$this->assertSame(
			'TSK-41 · Pricing explainer',
			EmailRenderer::heading(
				array(
					'ref'  => 'TSK-41',
					'task' => 'Pricing explainer',
				)
			)
		);
		$this->assertSame(
			'CPN-3 · Launch week',
			EmailRenderer::heading(
				array(
					'ref'      => 'CPN-3',
					'task'     => '',
					'campaign' => 'Launch week',
				)
			)
		);
		$this->assertSame( 'TSK-41', EmailRenderer::heading( array( 'ref' => 'TSK-41' ) ) );
		$this->assertNull( EmailRenderer::heading( array( 'ref' => '' ) ) );
	}
}
