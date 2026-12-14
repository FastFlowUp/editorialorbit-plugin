<?php
/**
 * A connected site's `field_ignored` warnings reach the task's Publish tab (R750, R780).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldService;
use EditorialOrbit\Core\Fields\FieldsExtension;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Plugin;

/**
 * The warnings the site answered with are stored on the target and come back in
 * `GET /tasks/{id}/targets`, each `field_ignored` one with the field's label.
 */
final class FieldWarningsTest extends SitesTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! $this->container()->has( FieldService::class ) ) {
			Plugin::instance()->add_provider( new FieldsExtension() );
		}
		$this->container()->get( FieldRepository::class )->forget();
		$this->container()->get( FieldService::class )->create(
			array(
				'key'     => 'wpt_tidy_region',
				'label'   => 'Region',
				'type'    => 'text',
				'targets' => array( 'post_types' => array( 'post' ) ),
			)
		);
		$this->container()->get( FieldRepository::class )->forget();
		$this->container()->get( FieldValues::class )->forget();
	}

	/**
	 * A field the site didn't save is named on the card's data by its label; a key the main site
	 * has no field for keeps its key; the next clean answer clears them.
	 *
	 * @covers TC-HUB-002o
	 */
	public function test_wpt_tidy_ignored_fields_come_back_with_their_labels(): void {
		[ $mock, $site ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$task = $this->task_with_post( 'publish', 'wpt_tidy_ fields warning' );
		$this->call( 'PUT', "/tasks/{$task}/targets", array( 'targets' => array( array( 'site_id' => $site ) ) ) );
		$target = $this->container()->get( PublishTargetRepository::class )->find_for_site( $task, $site );
		$this->assertNotNull( $target );

		$mock->publication_warnings = array(
			array(
				'code'  => 'field_ignored',
				'field' => 'meta.wpt_tidy_region',
			),
			array(
				'code'  => 'field_ignored',
				'field' => 'meta.wpt_tidy_gone',
			),
		);
		$this->assertSame( 'live', $this->push( $target->id ) );

		$card = $this->card( $task, $site );
		$this->assertSame(
			array(
				array(
					'code'  => 'field_ignored',
					'field' => 'meta.wpt_tidy_region',
					'label' => 'Region',
				),
				array(
					'code'  => 'field_ignored',
					'field' => 'meta.wpt_tidy_gone',
					'label' => 'wpt_tidy_gone',
				),
			),
			$card['warnings']
		);

		$mock->publication_warnings = array();
		$this->call(
			'PUT',
			"/tasks/{$task}/targets",
			array(
				'targets' => array(
					array(
						'site_id'   => $site,
						'overrides' => array( 'title' => 'wpt_tidy_ fields saved' ),
					),
				),
			)
		);
		$this->assertSame( 'live', $this->push( $target->id ) );
		$this->assertSame( array(), $this->card( $task, $site )['warnings'], 'A clean answer clears the note.' );
	}

	/**
	 * The card of one site from `GET /tasks/{id}/targets`.
	 *
	 * @param int $task Task.
	 * @param int $site Site.
	 * @return array<string, mixed>
	 */
	private function card( int $task, int $site ): array {
		$response = $this->call( 'GET', "/tasks/{$task}/targets" );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		foreach ( (array) $response->get_data() as $card ) {
			if ( (int) ( $card['site']['id'] ?? 0 ) === $site ) {
				return $card;
			}
		}
		$this->fail( 'No card for the site.' );
	}
}
