<?php
/**
 * Preference merging and validation behind /me/preferences.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Rest;

use Brain\Monkey\Functions;
use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Site defaults merge under personal overrides; invalid input is reported per field.
 */
final class UserPreferencesTest extends TestCase {

	/**
	 * Fake user options: key => value.
	 *
	 * @var array<string, mixed>
	 */
	private array $store = array();

	/**
	 * Fake `eorb_settings_general`.
	 *
	 * @var array<string, mixed>
	 */
	private array $general = array();

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		$this->store   = array();
		$this->general = array();

		Functions\when( 'get_user_option' )->alias( fn( string $key ) => $this->store[ $key ] ?? false );
		Functions\when( 'update_user_option' )->alias(
			function ( int $user_id, string $key, $value ): bool {
				$this->store[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_option' )->alias( fn() => $this->general );
	}

	public function test_defaults_follow_the_event_table(): void {
		$prefs = ( new UserPreferences() )->all( 7 );

		$this->assertCount( 24, $prefs['notifications'] ); // 25 events; `sent_back` shares the `changes_requested` row (R94).
		$this->assertSame(
			array(
				'in_app' => true,
				'email'  => true,
			),
			$prefs['notifications']['assigned']
		);
		$this->assertFalse( $prefs['notifications']['reassigned_away']['email'] );
		$this->assertSame( UserPreferences::plan_defaults(), $prefs['plan'] );
	}

	public function test_site_defaults_apply_under_personal_overrides(): void {
		$this->general = array(
			'notifications' => array(
				'mentioned' => array( 'email' => false ),
				'bogus'     => array( 'email' => true ),
			),
		);
		$prefs         = new UserPreferences();

		$this->assertFalse( $prefs->notifications( 7 )['mentioned']['email'] );

		$prefs->update( 7, array( 'mentioned' => array( 'email' => true ) ), null );

		$this->assertTrue( $prefs->notifications( 7 )['mentioned']['email'] );
		$this->assertArrayNotHasKey( 'bogus', $prefs->notifications( 7 ) );
	}

	/**
	 * TC-CORE-010b, preference part: `assigned` email off is stored, in-app stays on.
	 *
	 * @covers TC-CORE-010b
	 */
	public function test_turning_an_email_off_keeps_in_app(): void {
		$prefs = new UserPreferences();
		$prefs->update( 7, array( 'assigned' => array( 'email' => false ) ), null );

		$this->assertSame(
			array(
				'in_app' => true,
				'email'  => false,
			),
			$prefs->notifications( 7 )['assigned']
		);
		$this->assertIsString( $this->store[ UserPreferences::NOTIFICATIONS_KEY ], 'Stored as JSON.' );
	}

	/**
	 * TC-CORE-010f, preference part: the `gate_overridden` email can't be turned off (ignored).
	 *
	 * @covers TC-CORE-010f
	 */
	public function test_gate_overridden_email_cannot_be_turned_off(): void {
		$prefs = new UserPreferences();

		$this->assertSame( array(), $prefs->validate( array( 'gate_overridden' => array( 'email' => false ) ), null ) );

		$prefs->update( 7, array( 'gate_overridden' => array( 'email' => false ) ), null );
		$this->assertTrue( $prefs->notifications( 7 )['gate_overridden']['email'] );

		$this->store[ UserPreferences::NOTIFICATIONS_KEY ] = '{"gate_overridden":{"email":false}}';
		$this->assertTrue( $prefs->notifications( 7 )['gate_overridden']['email'], 'Even when stored by hand.' );
	}

	public function test_invalid_notifications_are_reported_per_field(): void {
		$errors = ( new UserPreferences() )->validate(
			array(
				'nope'      => array( 'email' => true ),
				'assigned'  => array(
					'email' => 'yes',
					'sms'   => true,
				),
				'mentioned' => true,
			),
			null
		);

		$this->assertArrayHasKey( 'notifications.nope', $errors );
		$this->assertArrayHasKey( 'notifications.assigned.email', $errors );
		$this->assertArrayHasKey( 'notifications.assigned.sms', $errors );
		$this->assertArrayHasKey( 'notifications.mentioned', $errors );
	}

	/**
	 * Plan preferences (EO-PLAN-005 `list_columns`, EO-PLAN-014 zoom and collapsed rows) merge.
	 *
	 * @covers TC-PLAN-005e
	 */
	public function test_plan_preferences_merge_and_dedupe(): void {
		$prefs = new UserPreferences();
		$prefs->update(
			7,
			null,
			array(
				'list_columns'       => array( 'ref', 'title', 'ref' ),
				'timeline_collapsed' => array( 4, 4, 9 ),
			)
		);
		$prefs->update( 7, null, array( 'timeline_zoom' => 'quarter' ) );

		$plan = $prefs->plan( 7 );
		$this->assertSame( array( 'ref', 'title' ), $plan['list_columns'] );
		$this->assertSame( array( 4, 9 ), $plan['timeline_collapsed'] );
		$this->assertSame( 'quarter', $plan['timeline_zoom'] );
		$this->assertSame( 'month', $plan['calendar_view'] );
		$this->assertSame( 'calendar', $plan['last_view'] );
	}

	public function test_the_last_plan_view_is_remembered(): void {
		$prefs = new UserPreferences();
		$prefs->update( 7, null, array( 'last_view' => 'board' ) );

		$this->assertSame( 'board', $prefs->plan( 7 )['last_view'] );
		$this->assertSame(
			array( 'plan.last_view' ),
			array_keys( $prefs->validate( null, array( 'last_view' => 'kanban' ) ) )
		);
	}

	/**
	 * Board folded columns and card fields are remembered per user (SCR-PLAN-02, R121).
	 */
	public function test_board_preferences_default_and_are_remembered(): void {
		$prefs = new UserPreferences();
		$plan  = $prefs->plan( 7 );

		$this->assertSame( array( 'published' ), $plan['board_folded'] );
		$this->assertSame(
			array(
				'ref'      => false,
				'campaign' => true,
				'step'     => true,
				'sites'    => true,
				'due'      => true,
			),
			$plan['board_fields']
		);

		$prefs->update(
			7,
			null,
			array(
				'board_folded' => array( 'draft', 'my-custom', 'draft' ),
				'board_fields' => array(
					'ref' => true,
					'due' => false,
				),
			)
		);

		$plan = $prefs->plan( 7 );
		$this->assertSame( array( 'draft', 'my-custom' ), $plan['board_folded'] );
		$this->assertTrue( $plan['board_fields']['ref'] );
		$this->assertFalse( $plan['board_fields']['due'] );
		$this->assertTrue( $plan['board_fields']['campaign'] );

		$prefs->update( 7, null, array( 'board_folded' => array() ) );
		$this->assertSame( array(), $prefs->plan( 7 )['board_folded'] );
	}

	/**
	 * Calendar mode and the No date tray are remembered per user (R144): planning and shown
	 * by default.
	 *
	 * @covers TC-PLAN-040c
	 * @covers TC-PLAN-009
	 */
	public function test_calendar_mode_and_tray_default_and_are_remembered(): void {
		$prefs = new UserPreferences();
		$plan  = $prefs->plan( 7 );

		$this->assertSame( 'planning', $plan['calendar_mode'] );
		$this->assertTrue( $plan['calendar_tray'] );

		$prefs->update(
			7,
			null,
			array(
				'calendar_mode' => 'scheduled',
				'calendar_tray' => false,
			)
		);
		$plan = $prefs->plan( 7 );
		$this->assertSame( 'scheduled', $plan['calendar_mode'] );
		$this->assertFalse( $plan['calendar_tray'] );

		$prefs->update( 7, null, array( 'calendar_view' => 'week' ) );
		$this->assertSame( 'scheduled', $prefs->plan( 7 )['calendar_mode'] );
	}

	/**
	 * "Show campaign hierarchy" and the open campaign rows of the List are remembered per user
	 * (EO-PLAN-026): off and nothing open by default; bad values are refused per field.
	 *
	 * @covers TC-PLAN-026b
	 */
	public function test_list_hierarchy_and_open_rows_are_remembered(): void {
		$prefs = new UserPreferences();
		$plan  = $prefs->plan( 7 );

		$this->assertFalse( $plan['list_hierarchy'] );
		$this->assertSame( array(), $plan['list_expanded'] );

		$prefs->update(
			7,
			null,
			array(
				'list_hierarchy' => true,
				'list_expanded'  => array( 12, 4, 12 ),
			)
		);
		$plan = $prefs->plan( 7 );
		$this->assertTrue( $plan['list_hierarchy'] );
		$this->assertSame( array( 12, 4 ), $plan['list_expanded'] );

		foreach ( array( 'true', 1, null ) as $value ) {
			$this->assertSame(
				array( 'plan.list_hierarchy' ),
				array_keys( $prefs->validate( null, array( 'list_hierarchy' => $value ) ) )
			);
		}
		foreach ( array( array( 0 ), array( '3' ), 'c12', array( 'a' => 1 ) ) as $value ) {
			$this->assertSame(
				array( 'plan.list_expanded' ),
				array_keys( $prefs->validate( null, array( 'list_expanded' => $value ) ) )
			);
		}
	}

	/**
	 * The List's row density is remembered per user (R854): comfortable by default, compact
	 * when chosen, anything else refused.
	 */
	public function test_list_density_is_remembered(): void {
		$prefs = new UserPreferences();

		$this->assertSame( 'comfortable', $prefs->plan( 7 )['list_density'] );

		$prefs->update( 7, null, array( 'list_density' => 'compact' ) );
		$this->assertSame( 'compact', $prefs->plan( 7 )['list_density'] );

		foreach ( array( 'dense', 'Compact', 1, null, array( 'compact' ) ) as $value ) {
			$this->assertSame(
				array( 'plan.list_density' ),
				array_keys( $prefs->validate( null, array( 'list_density' => $value ) ) )
			);
		}
	}

	public function test_invalid_calendar_preferences_are_refused(): void {
		$prefs = new UserPreferences();

		foreach ( array( 'published', 'Planning', 1, array( 'planning' ) ) as $mode ) {
			$this->assertSame(
				array( 'plan.calendar_mode' ),
				array_keys( $prefs->validate( null, array( 'calendar_mode' => $mode ) ) )
			);
		}

		foreach ( array( 'true', 1, 0, null ) as $tray ) {
			$this->assertSame(
				array( 'plan.calendar_tray' ),
				array_keys( $prefs->validate( null, array( 'calendar_tray' => $tray ) ) )
			);
		}
	}

	public function test_invalid_board_preferences_are_refused(): void {
		$prefs = new UserPreferences();

		foreach ( array( 'Published', array( 'Bad Slug' ), array( 3 ), array( 'a' => 'draft' ), array_fill( 0, 51, 'draft' ) ) as $folded ) {
			$this->assertSame(
				array( 'plan.board_folded' ),
				array_keys( $prefs->validate( null, array( 'board_folded' => $folded ) ) )
			);
		}

		foreach ( array( 'ref', array( true ), array( 'title' => true ), array( 'ref' => 'yes' ) ) as $fields ) {
			$this->assertSame(
				array( 'plan.board_fields' ),
				array_keys( $prefs->validate( null, array( 'board_fields' => $fields ) ) )
			);
		}
	}

	public function test_invalid_plan_values_are_reported_per_field(): void {
		$errors = ( new UserPreferences() )->validate(
			null,
			array(
				'list_columns'       => array( 'Title<script>' ),
				'timeline_zoom'      => 'year',
				'timeline_collapsed' => array( 0 ),
				'calendar_view'      => 'day',
				'colour'             => 'campaign',
			)
		);

		$this->assertSame(
			array( 'plan.list_columns', 'plan.timeline_zoom', 'plan.timeline_collapsed', 'plan.calendar_view', 'plan.colour' ),
			array_keys( $errors )
		);
	}

	public function test_non_objects_are_refused(): void {
		$errors = ( new UserPreferences() )->validate( 'x', 3 );

		$this->assertArrayHasKey( 'notifications', $errors );
		$this->assertArrayHasKey( 'plan', $errors );
	}

	/**
	 * `sent_back` has no row of its own: input writes `changes_requested`; a stored value is ignored (R94).
	 */
	public function test_sent_back_follows_changes_requested(): void {
		$prefs = new UserPreferences();

		$this->assertSame( array(), $prefs->validate( array( 'sent_back' => array( 'email' => false ) ), null ) );
		$prefs->update( 7, array( 'sent_back' => array( 'email' => false ) ), null );

		$notifications = $prefs->notifications( 7 );
		$this->assertArrayNotHasKey( 'sent_back', $notifications );
		$this->assertFalse( $notifications['changes_requested']['email'] );

		$this->store['eorb_notification_prefs'] = '{"sent_back":{"in_app":false}}';
		$this->assertTrue( $prefs->notifications( 7 )['changes_requested']['in_app'] );
	}
}
