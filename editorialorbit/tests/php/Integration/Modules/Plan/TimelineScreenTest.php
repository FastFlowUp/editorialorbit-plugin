<?php
/**
 * Plan › Timeline's loader (M1-T51, SCR-PLAN-04).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Timeline\TimelineScreen;

/**
 * EO-PLAN-014.
 */
final class TimelineScreenTest extends CampaignsTestCase {

	/**
	 * Fresh scripts and query string for each test.
	 */
	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fresh script registry per test.
		$_GET                  = array( 'page' => 'eorb-plan' );
		wp_register_script( TimelineScreen::PLAN_HANDLE, 'https://example.test/plan.js', array(), '1', true );
		wp_enqueue_script( TimelineScreen::PLAN_HANDLE );
	}

	/**
	 * Put the globals back.
	 */
	public function tear_down(): void {
		$_GET                  = array();
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fresh script registry per test.
		parent::tear_down();
	}

	/**
	 * Only the Plan page.
	 *
	 * @covers TC-PLAN-014
	 */
	public function test_applies_to_the_plan_page_only(): void {
		$this->assertTrue( TimelineScreen::applies( array( 'page' => 'eorb-plan' ) ) );
		$this->assertFalse( TimelineScreen::applies( array( 'page' => 'eorb-campaigns' ) ) );
		$this->assertFalse( TimelineScreen::applies( array() ) );
	}

	/**
	 * Someone with `eorb_view_timeline` gets the bundle, loaded before the Plan script so the
	 * view is registered when the page mounts.
	 *
	 * @covers TC-PLAN-014
	 */
	public function test_loads_before_the_plan_script(): void {
		if ( ! is_readable( EORB_PATH . 'build/' . TimelineScreen::ENTRY . '.asset.php' ) ) {
			$this->markTestSkipped( 'Run npm run build first.' );
		}
		$this->sign_in( 'editor' );

		( new TimelineScreen() )->enqueue();

		$handle = 'editorialorbit-' . TimelineScreen::ENTRY;
		$this->assertTrue( wp_script_is( $handle, 'enqueued' ) );
		$plan = wp_scripts()->query( TimelineScreen::PLAN_HANDLE, 'registered' );
		$this->assertInstanceOf( \_WP_Dependency::class, $plan );
		$this->assertContains( $handle, $plan->deps );
	}

	/**
	 * Without `eorb_view_timeline` (contributors by default) nothing loads, so the Plan page has
	 * no Timeline tab.
	 *
	 * @covers TC-PLAN-014b
	 */
	public function test_nothing_without_the_capability(): void {
		$this->sign_in( 'contributor' );

		( new TimelineScreen() )->enqueue();

		$this->assertFalse( wp_script_is( 'editorialorbit-' . TimelineScreen::ENTRY, 'enqueued' ) );
		$plan = wp_scripts()->query( TimelineScreen::PLAN_HANDLE, 'registered' );
		$this->assertInstanceOf( \_WP_Dependency::class, $plan );
		$this->assertSame( array(), $plan->deps );
	}

	/**
	 * Other admin pages load nothing.
	 *
	 * @covers TC-PLAN-014
	 */
	public function test_nothing_on_other_pages(): void {
		$_GET = array( 'page' => 'eorb-campaigns' );
		$this->sign_in( 'editor' );

		( new TimelineScreen() )->enqueue();

		$this->assertFalse( wp_script_is( 'editorialorbit-' . TimelineScreen::ENTRY, 'enqueued' ) );
	}
}
