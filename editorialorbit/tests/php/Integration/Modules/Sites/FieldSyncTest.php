<?php
/**
 * Custom fields go to connected sites matched by key (R750; EO-HUB-002, EO-HUB-009).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldService;
use EditorialOrbit\Core\Fields\FieldsExtension;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Plugin;

/**
 * The main site's payload carries `fields.meta[{field key}]`; the site's "Send custom fields"
 * switch leaves `fields` out.
 */
final class FieldSyncTest extends SitesTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! $this->container()->has( FieldService::class ) ) {
			Plugin::instance()->add_provider( new FieldsExtension() );
		}
		// The field list is cached per request; the rows of the last test were rolled back.
		$this->container()->get( FieldRepository::class )->forget();
		$service = $this->container()->get( FieldService::class );
		foreach (
			array(
				array( 'region', 'Region', 'text', array() ),
				array( 'reviewed', 'Reviewed', 'checkbox', array() ),
				array( 'markets', 'Markets', 'multi_select', array( 'UK', 'DE', 'FR' ) ),
				array( 'pages', 'Pages', 'number', array() ),
				array( 'notes', 'Notes', 'textarea', array() ),
			) as [ $key, $label, $type, $choices ]
		) {
			$service->create(
				array(
					'key'     => $key,
					'label'   => $label,
					'type'    => $type,
					'choices' => $choices,
					'targets' => array( 'post_types' => array( 'post' ) ),
				)
			);
		}
		$this->container()->get( FieldRepository::class )->forget();
		$this->container()->get( FieldValues::class )->forget();
	}

	/**
	 * A task with field values and a target on a paired site; returns the mock, site, task and target.
	 *
	 * @return array{0: MockSite, 1: int, 2: int, 3: int}
	 */
	private function task_on_site(): array {
		[ $mock, $site ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish', 'Fields explainer' );
		$post = (int) $this->container()->get( TaskRepository::class )->get( $task )->post_id;
		$this->container()->get( FieldValues::class )->write(
			'task',
			$task,
			array(
				'region'   => 'EMEA',
				'reviewed' => true,
				'markets'  => array( 'UK', 'DE' ),
				'pages'    => 12,
				'notes'    => null,
			),
			$post
		);
		$this->container()->get( FieldValues::class )->forget();

		$this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $site ) ) ) );
		$target = $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $site );
		$this->assertNotNull( $target );

		return array( $mock, $site, $task, $target->id );
	}

	/**
	 * The last publication body sent to the mock site.
	 *
	 * @param MockSite $mock Site.
	 * @return array<string, mixed>
	 */
	private static function last_sent( MockSite $mock ): array {
		$sent = $mock->requests_to( '/editorialorbit/v1/connector/publications' );

		return (array) json_decode( (string) end( $sent )['body'], true );
	}

	/**
	 * Filled fields go as `fields.meta` under their own keys.
	 *
	 * @covers TC-HUB-002n
	 */
	public function test_filled_fields_are_sent_under_their_own_keys(): void {
		[ $mock, , , $target ] = $this->task_on_site();
		$this->assertSame( 'live', $this->push( $target ) );

		$this->assertSame(
			array(
				'markets'  => array( 'UK', 'DE' ),
				'pages'    => 12,
				'region'   => 'EMEA',
				'reviewed' => '1',
			),
			self::last_sent( $mock )['fields']['meta'] ?? null,
			'Empty fields are left out; a checkbox goes as "1".'
		);
	}

	/**
	 * "Send custom fields" is on by default; off leaves `fields` out.
	 *
	 * @covers TC-HUB-009d
	 */
	public function test_send_custom_fields_off_leaves_fields_out(): void {
		[ $mock, $site, , $target ] = $this->task_on_site();

		$this->assertTrue( $this->call( 'GET', "/sites/{$site}" )->get_data()['settings']['sync_fields'], 'On by default.' );
		$saved = $this->call( 'PATCH', "/sites/{$site}", array( 'settings' => array( 'sync_fields' => false ) ) );
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$this->assertFalse( $saved->get_data()['settings']['sync_fields'] );

		$this->assertSame( 'live', $this->push( $target ) );
		$this->assertArrayNotHasKey( 'fields', self::last_sent( $mock ) );
	}
}
