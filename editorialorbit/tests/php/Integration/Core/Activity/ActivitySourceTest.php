<?php
/**
 * Where a change came from, stored on its activity entry (M1-T13, `eorb_activity.source`).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Activity;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Plan\PlanTestCase;

/**
 * EO-CORE-007: the same task change made from the screens, cron and an import records `ui`,
 * `cron` and `import`. `rest` (application password) and `cli` depend on the `REST_REQUEST`
 * and `WP_CLI` constants, which can't be set inside this process without leaking into every
 * later test, and separate-process tests fail on wp-env's bootstrap warning
 * (`DISABLE_WP_CRON` defined twice); those two were checked on the dev site instead.
 */
final class ActivitySourceTest extends PlanTestCase {

	/**
	 * The task.
	 *
	 * @var int
	 */
	private int $task;

	public function set_up(): void {
		parent::set_up();
		$this->sign_in( 'editor' );
		$this->task = $this->make_task();
	}

	/**
	 * Rename the task through the service, as every entry point does.
	 *
	 * @param string $title New title.
	 */
	private function rename( string $title ): void {
		$task = $this->repository()->get( $this->task );
		$this->assertNotNull( $task );
		$this->service()->update( $task, array( 'title' => $title ) );
	}

	/**
	 * Source of the task's newest activity entry.
	 */
	private function last_source(): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT source FROM %i WHERE task_id = %d ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'eorb_activity', $this->task ) );
	}

	/**
	 * A save from the EditorialOrbit screens (REST with the cookie and nonce) is `ui`.
	 *
	 * @covers TC-CORE-007b
	 */
	public function test_screen_save_is_ui(): void {
		$response = $this->call( 'PATCH', '/tasks/' . $this->task, array( 'title' => 'From the screen' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$this->assertSame( 'ui', $this->last_source() );
	}

	/**
	 * A change made by a scheduled task is `cron`.
	 *
	 * @covers TC-CORE-007b
	 */
	public function test_cron_change_is_cron(): void {
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->rename( 'From cron' );

		$this->assertSame( 'cron', $this->last_source() );
	}

	/**
	 * An import passes its source; an unknown source falls back to detection.
	 *
	 * @covers TC-CORE-007b
	 */
	public function test_import_passes_its_source(): void {
		$logger = Plugin::instance()->container()->get( ActivityLogger::class );
		$logger->log( 'task.updated', 'task', $this->task, array( 'source' => 'import' ) );
		$this->assertSame( 'import', $this->last_source() );

		$logger->log( 'task.updated', 'task', $this->task, array( 'source' => 'spreadsheet' ) );
		$this->assertSame( 'ui', $this->last_source() );
	}
}
