<?php
/**
 * "Original page address" values (R562): one set, `self|master|custom`, for the site setting
 * and each task's target, and the upgrade that renames stored `source`.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Modules\Sites\Schema;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;

/**
 * EO-HUB-011, settings-schema.md `defaults.canonical`.
 */
final class CanonicalValuesTest extends SitesTestCase {

	/**
	 * A site set to "The main site's address" gives new targets `master`; a target set by hand
	 * keeps `master`, and the old name `source` is read as `master`.
	 *
	 * @covers TC-HUB-011
	 */
	public function test_targets_use_the_settings_values(): void {
		[ , $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$patch = $this->call( 'PATCH', "/sites/{$id}", array( 'settings' => array( 'canonical' => 'master' ) ) );
		$this->assertSame( 200, $patch->get_status(), (string) wp_json_encode( $patch->get_data() ) );

		$task = $this->task_with_post( 'publish' );
		$put  = $this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$this->assertSame( 200, $put->get_status(), (string) wp_json_encode( $put->get_data() ) );
		$this->assertSame( 'master', $this->stored( $task, $id ) );

		$this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => $id,
						'canonical' => 'self',
					),
				),
			)
		);
		$this->assertSame( 'self', $this->stored( $task, $id ) );

		$this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => $id,
						'canonical' => 'source',
					),
				),
			)
		);
		$this->assertSame( 'master', $this->stored( $task, $id ) );
	}

	/**
	 * The schema upgrade to version 2 renames `source` to `master`, once, and leaves other
	 * values alone.
	 *
	 * @covers TC-HUB-011
	 */
	public function test_upgrade_renames_source_to_master(): void {
		global $wpdb;
		[ , $id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$old  = $this->task_with_post( 'publish' );
		$mine = $this->task_with_post( 'publish', 'Second' );
		$this->call( 'PUT', "/tasks/{$old}/targets", array( 'targets' => array( array( 'site_id' => $id ) ) ) );
		$this->call(
			'PUT',
			"/tasks/{$mine}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => $id,
						'canonical' => 'custom',
					),
				),
			)
		);

		$table = $wpdb->prefix . 'eorb_publish_targets';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up: a row stored before R562.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET canonical = %s WHERE task_id = %d', $table, 'source', $old ) );
		update_option( Schema::VERSION_OPTION, 1, false );

		$schema = $this->container()->get( Schema::class );
		$this->assertFalse( $schema->is_current() );
		$schema->install();

		$this->assertTrue( $schema->is_current() );
		$this->assertSame( 'master', $this->stored( $old, $id ) );
		$this->assertSame( 'custom', $this->stored( $mine, $id ) );
		$this->assertSame( 0, $schema->upgrade_canonical_values() );
	}

	/**
	 * The stored policy of a task's target on a site.
	 *
	 * @param int $task    Task.
	 * @param int $site_id Site.
	 */
	private function stored( int $task, int $site_id ): string {
		$target = $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $site_id );
		$this->assertNotNull( $target );

		return $target->canonical;
	}
}
