<?php
/**
 * The intake API on the site (M9-T03, EO-CLD-033).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Modules\Cloud\CloudIntake;
use EditorialOrbit\Modules\Cloud\CloudSettings;
use EditorialOrbit\Modules\Cloud\Rest\CloudController;
use EditorialOrbit\Modules\Cloud\Rest\IntakeController;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Signer;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Verifier;
use WP_REST_Request;

/**
 * Opt-in, signed both ways, draft only, idempotent, and collect mode.
 */
final class CloudIntakeTest extends CloudTestCase {

	/**
	 * Connect and turn intake on, then rebuild the REST routes.
	 */
	private function turn_on(): void {
		$this->connect();
		$response = $this->rest( 'PATCH', '/cloud/services', array( 'services' => array( 'intake' => true ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->settings()->flush();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, rebuilt with the new route.
		rest_get_server();
	}

	/**
	 * A delivery as the cloud sends it.
	 *
	 * @param array<string, mixed> $task  Task.
	 * @param string|null          $ext   External ID.
	 * @param string|null          $id    Request ID.
	 * @return array<string, mixed>
	 */
	private function delivery( array $task, ?string $ext = null, ?string $id = null ): array {
		return array(
			'site_uuid'   => $this->settings()->site_uuid(),
			'request_id'  => $id ?? wp_generate_uuid4(),
			'key_name'    => 'Newsroom CMS',
			'external_id' => $ext,
			'task'        => $task + array(
				'title'        => 'Storm warning',
				'status'       => 'draft',
				'categories'   => array(),
				'tags'         => array(),
				'create_terms' => false,
				'fields'       => array(),
			),
		);
	}

	/**
	 * A request to the receiver signed by a key.
	 *
	 * @param KeyPair              $keys     Keys.
	 * @param array<string, mixed> $delivery Body.
	 */
	private function signed( KeyPair $keys, array $delivery ): WP_REST_Request {
		$body    = (string) wp_json_encode( $delivery );
		$request = new WP_REST_Request( 'POST', IntakeController::ROUTE );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( $body );
		foreach ( ( new Signer( $keys ) )->sign_request( 'POST', IntakeController::ROUTE, array(), $body ) as $name => $value ) {
			$request->set_header( $name, $value );
		}

		return $request;
	}

	/**
	 * The receiver is opt-in: no route until connected and switched on (wordpress.org guideline 7).
	 *
	 * @covers TC-CLD-033i
	 */
	public function test_receiver_exists_only_when_connected_and_switched_on(): void {
		$this->assertArrayNotHasKey( IntakeController::ROUTE, rest_get_server()->get_routes(), 'Not connected: no route.' );

		$this->connect();
		$this->assertFalse( $this->settings()->switches()['intake'], 'Intake is off by default.' );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		$this->assertArrayNotHasKey( IntakeController::ROUTE, rest_get_server()->get_routes(), 'Connected, intake off: no route.' );
		$this->assertSame( array(), $this->cloud->requests_to( '/v1/intake/inbox' ), 'Nothing polled.' );

		$this->turn_on();
		$this->assertArrayHasKey( IntakeController::ROUTE, rest_get_server()->get_routes() );
		$this->assertTrue( $this->cloud->services['intake'], 'The switch is told to the cloud.' );
		$this->assertSame( get_current_user_id(), (int) $this->settings()->get( 'intake_user' ), 'Tasks are created as the administrator who turned it on.' );
	}

	/**
	 * A signed delivery makes a draft task with its post, terms, author and activity; the answer
	 * is signed with the site key; unsigned, other-key and replayed requests are refused.
	 *
	 * @covers TC-CLD-033i
	 * @covers TC-CLD-033j
	 */
	public function test_signed_delivery_creates_a_draft_task(): void {
		$this->turn_on();
		$author = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => 'writer@lumen.test',
			)
		);
		$news   = self::factory()->category->create( array( 'name' => 'News' ) );
		$admin  = get_current_user_id();
		wp_set_current_user( 0 ); // The cloud calls without a session.

		$delivery = $this->delivery(
			array(
				'content'        => '<p>Heavy rain.</p><script>alert(1)</script>',
				'excerpt'        => 'Rain all week.',
				'slug'           => 'storm-warning',
				'categories'     => array( 'news', 'Weather' ),
				'tags'           => array( 'breaking' ),
				'author_email'   => 'writer@lumen.test',
				'fields'         => array( 'no_such_field' => 'x' ),
				'featured_image' => array(
					'url' => 'http://127.0.0.1/secret.png',
					'alt' => 'Clouds',
				),
			),
			'cms-42'
		);

		$this->assertSame( 401, rest_get_server()->dispatch( $this->signed( KeyPair::generate(), $delivery ) )->get_status(), 'Another key is refused.' );
		$unsigned = new WP_REST_Request( 'POST', IntakeController::ROUTE );
		$unsigned->set_body( (string) wp_json_encode( $delivery ) );
		$this->assertSame( 401, rest_get_server()->dispatch( $unsigned )->get_status(), 'Unsigned is refused.' );

		$request  = $this->signed( $this->cloud->keys, $delivery );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 'created', $data['action'] );

		$headers = array();
		foreach ( $response->get_headers() as $name => $value ) {
			$headers[ strtolower( $name ) ] = $value;
		}
		$check = ( new Verifier( static fn(): ?string => null, NonceStore::memory() ) )->verify_response( 201, IntakeController::ROUTE, (string) $request->get_header( 'x_eo_nonce' ), CloudController::body( $response ), $headers, (string) $this->cloud->site_key );
		$this->assertNotInstanceOf( SignatureError::class, $check, 'The answer verifies with the site key.' );
		$this->assertSame( 401, rest_get_server()->dispatch( $request )->get_status(), 'A replay is refused.' );

		$task = $this->container()->get( TaskRepository::class )->get( (int) $data['task_id'] );
		$this->assertNotNull( $task );
		$this->assertSame( 'Storm warning', $task->title );
		$this->assertSame( $author, $task->assignee_id );
		$this->assertSame( $admin, $task->created_by );
		$post = get_post( (int) $data['post_id'] );
		$this->assertSame( 'draft', $post->post_status, 'Intake never publishes.' );
		$this->assertSame( $author, (int) $post->post_author );
		$this->assertSame( 'storm-warning', $post->post_name );
		$this->assertSame( 'Rain all week.', $post->post_excerpt );
		$this->assertStringContainsString( '<p>Heavy rain.</p>', $post->post_content );
		$this->assertStringNotContainsString( '<script>', $post->post_content, 'Content is filtered like a contributor’s.' );
		$this->assertSame( array( $news ), wp_get_object_terms( $post->ID, 'category', array( 'fields' => 'ids' ) ) );
		$this->assertSame( array(), wp_get_object_terms( $post->ID, 'post_tag', array( 'fields' => 'ids' ) ), 'Unknown tags aren’t created unless the account allows it.' );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $post->ID ), 'A private image address is refused (EO-WF-044).' );

		$warnings = implode( "\n", $data['warnings'] );
		$this->assertStringContainsString( 'Weather', $warnings );
		$this->assertStringContainsString( 'breaking', $warnings );
		$this->assertStringContainsString( 'no_such_field', $warnings );
		$this->assertStringContainsString( 'featured image', $warnings );

		$entry = $this->container()->get( ActivityRepository::class )->latest_of( 'task', $task->id, array( CloudIntake::ACTIVITY_CREATED ) );
		$this->assertNotNull( $entry, 'Activity: Created by intake.' );
		$this->assertSame( 'Newsroom CMS', $entry['actor_label'] );
	}

	/**
	 * The same external_id updates the task; the same request ID answers what it did before.
	 *
	 * @covers TC-CLD-033f
	 */
	public function test_external_id_updates_and_request_id_is_idempotent(): void {
		$this->turn_on();
		$intake = $this->container()->get( CloudIntake::class );

		$first = $intake->receive(
			$this->delivery(
				array(
					'create_terms' => true,
					'tags'         => array( 'breaking' ),
				),
				'cms-7',
				'0f0e0d0c-0b0a-4908-8706-050403020100'
			)
		);
		$this->assertSame( 201, $first['status'] );
		$again = $intake->receive( $this->delivery( array(), 'cms-7', '0f0e0d0c-0b0a-4908-8706-050403020100' ) );
		$this->assertSame( array( 201, 'created', $first['body']['task_id'] ), array( $again['status'], $again['body']['action'], $again['body']['task_id'] ), 'A redelivery answers the same.' );
		$this->assertNotFalse( get_term_by( 'name', 'breaking', 'post_tag' ), 'Tags are created when the account allows it.' );

		$update = $intake->receive( $this->delivery( array( 'title' => 'Storm warning (updated)' ), 'cms-7' ) );
		$this->assertSame( 200, $update['status'] );
		$this->assertSame( 'updated', $update['body']['action'] );
		$this->assertSame( $first['body']['task_id'], $update['body']['task_id'] );
		$this->assertSame( 'Storm warning (updated)', $this->container()->get( TaskRepository::class )->get( (int) $update['body']['task_id'] )->title );
		$this->assertSame(
			1,
			count(
				get_posts(
					array(
						'post_type'   => 'post',
						'post_status' => 'any',
						'meta_key'    => CloudIntake::META_EXTERNAL,
						'meta_value'  => 'cms-7',
						'fields'      => 'ids',
					)
				)
			)
		); // phpcs:ignore WordPress.DB.SlowDBQuery
	}

	/**
	 * A featured image already in the Library (this site's own file, or one fetched before from
	 * the same address) is reused instead of fetched again; the same request ID again answers
	 * the first answer's warnings too.
	 *
	 * @covers TC-CLD-033k
	 */
	public function test_library_images_are_reused_and_a_repeat_keeps_its_warnings(): void {
		$this->turn_on();
		$intake  = $this->container()->get( CloudIntake::class );
		$own     = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$before  = (int) ( new \WP_Query(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'fields'      => 'ids',
			)
		) )->found_posts;
		$fetches = 0;
		$count   = static function ( $pre ) use ( &$fetches ) {
			++$fetches;
			return $pre;
		};
		add_filter( 'pre_http_request', $count, 1 );

		$own_url = (string) wp_get_attachment_url( $own );
		$first   = $intake->receive(
			$this->delivery(
				array(
					'featured_image' => array( 'url' => $own_url ),
					'fields'         => array( 'no_such_field' => 'x' ),
				),
				'cms-img-1',
				'1a2b3c4d-0b0a-4908-8706-050403020101'
			)
		);
		$this->assertSame( 201, $first['status'], (string) wp_json_encode( $first ) );
		$this->assertSame( $own, (int) get_post_thumbnail_id( (int) $first['body']['post_id'] ), 'The site’s own image is used as it is.' );
		$this->assertNotSame( array(), $first['body']['warnings'] );

		// An image fetched before from an address (any query string) is reused too.
		$fetched = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		update_post_meta( $fetched, '_eorb_source_url', 'https://images.example.com/storm.jpg' );
		$second = $intake->receive(
			$this->delivery( array( 'featured_image' => array( 'url' => 'https://images.example.com/storm.jpg?w=1200' ) ), 'cms-img-2' )
		);
		$this->assertSame( 201, $second['status'] );
		$this->assertSame( $fetched, (int) get_post_thumbnail_id( (int) $second['body']['post_id'] ) );

		remove_filter( 'pre_http_request', $count, 1 );
		$this->assertSame( 0, $fetches, 'Nothing was downloaded.' );
		$after = (int) ( new \WP_Query(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'fields'      => 'ids',
			)
		) )->found_posts;
		$this->assertSame( $before + 1, $after, 'No copy was added (only the test’s own second image).' );

		$again = $intake->receive( $this->delivery( array(), 'cms-img-1', '1a2b3c4d-0b0a-4908-8706-050403020101' ) );
		$this->assertSame( 201, $again['status'] );
		$this->assertSame( $first['body']['warnings'], $again['body']['warnings'], 'A repeat answers the first warnings.' );
	}

	/**
	 * Every site pins the same cloud key, so a delivery made for another site (which that
	 * site's owner could replay here within the signature's 5 minutes) is refused.
	 *
	 * @group security
	 * @covers TC-CLD-033i
	 */
	public function test_delivery_for_another_site_is_refused(): void {
		$this->turn_on();
		$cloud = $this->cloud->keys;

		foreach ( array( wp_generate_uuid4(), null ) as $other ) {
			$delivery              = $this->delivery( array( 'title' => 'Replayed from another site' ) );
			$delivery['site_uuid'] = $other;
			$response              = rest_get_server()->dispatch( $this->signed( $cloud, $delivery ) );
			$this->assertSame( 403, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$this->assertSame( 'eorb_intake_wrong_site', $response->get_data()['code'] );
		}
		$this->assertSame( array(), get_posts( array( 'title' => 'Replayed from another site', 'post_status' => 'any' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short.
	}

	/**
	 * Intake never changes a post readers already see: an update by external_id to a published,
	 * scheduled or private post is refused and the post is unchanged.
	 *
	 * @group security
	 * @covers TC-CLD-033f
	 */
	public function test_external_id_never_updates_a_live_post(): void {
		$this->turn_on();
		$intake = $this->container()->get( CloudIntake::class );
		$first  = $intake->receive( $this->delivery( array( 'content' => '<p>Draft</p>' ), 'cms-live' ) );
		$this->assertSame( 201, $first['status'] );
		$post_id = (int) $first['body']['post_id'];

		foreach ( CloudIntake::LIVE_STATUSES as $status ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixture: the approval check isn't what this test is about.
			clean_post_cache( $post_id );
			$this->assertSame( $status, get_post_status( $post_id ) );
			$update = $intake->receive(
				$this->delivery(
					array(
						'title'   => 'Rewritten',
						'content' => '<p>Rewritten while live</p>',
						'slug'    => 'rewritten',
					),
					'cms-live'
				)
			);
			$this->assertSame( 409, $update['status'], $status );
			$this->assertSame( 'eorb_intake_published', $update['body']['code'], $status );
			$this->assertSame( '<p>Draft</p>', get_post_field( 'post_content', $post_id ), $status );
		}
	}

	/**
	 * "In review" sends the new task to review through the workflow; it never publishes.
	 *
	 * @covers TC-CLD-033j
	 */
	public function test_in_review_goes_through_the_workflow(): void {
		$this->turn_on();
		$out  = $this->container()->get( CloudIntake::class )->receive( $this->delivery( array( 'status' => 'in_review' ) ) );
		$task = $this->container()->get( TaskRepository::class )->get( (int) $out['body']['task_id'] );
		$this->assertTrue( 'in-review' === $task->status || array() !== preg_grep( '/^Left in Draft/', $out['body']['warnings'] ), (string) wp_json_encode( $out ) );
		$this->assertNotSame( 'publish', get_post_status( (int) $out['body']['post_id'] ) );
	}

	/**
	 * Collect mode: the site polls the signed inbox and acknowledges what it answered.
	 *
	 * @covers TC-CLD-033g
	 */
	public function test_collect_mode_polls_and_acknowledges(): void {
		$this->turn_on();
		$summary                       = $this->settings()->summary();
		$summary['site']['relay_mode'] = 'collect';
		$summary['services']['intake'] = true;
		$this->settings()->update( array( 'summary' => $summary ) );

		$delivery                                    = $this->delivery( array(), 'fw-1' );
		$this->cloud->routes['GET /v1/intake/inbox'] = static fn(): array => array(
			200,
			array(
				'requests' => array(
					array(
						'id'       => $delivery['request_id'],
						'delivery' => $delivery,
					),
				),
			),
		);
		$acks                                        = array();
		$this->cloud->routes['POST /v1/intake/inbox/ack'] = static function ( array $body ) use ( &$acks ): array {
			$acks[] = $body;
			return array( 200, array( 'acknowledged' => 1 ) );
		};

		$intake = $this->container()->get( CloudIntake::class );
		$this->assertTrue( $intake->collects() );
		$intake->sync_schedule();
		$this->assertNotFalse( wp_next_scheduled( CloudIntake::COLLECT_JOB ) );
		$this->assertSame( 1, $intake->collect() );
		$this->assertSame( $delivery['request_id'], $acks[0]['results'][0]['id'] );
		$this->assertSame( 201, $acks[0]['results'][0]['status'] );
		$this->assertSame( 'created', json_decode( $acks[0]['results'][0]['body'], true )['action'] );

		$this->rest( 'PATCH', '/cloud/services', array( 'services' => array( 'intake' => false ) ) );
		$this->settings()->flush();
		$intake->sync_schedule();
		$this->assertFalse( wp_next_scheduled( CloudIntake::COLLECT_JOB ), 'Off: the job stops.' );
		$this->assertSame( 0, $intake->collect() );
	}

	/**
	 * Settings › EditorialOrbit Cloud reports the intake state from the cloud.
	 *
	 * @covers TC-CLD-033j
	 */
	public function test_settings_state_carries_intake(): void {
		$this->cloud->extra['intake'] = array(
			'enabled'   => true,
			'site_on'   => false,
			'used'      => 12,
			'allowance' => 5000,
		);
		$this->connect();
		$state = $this->rest( 'GET', '/cloud' )->get_data();
		$this->assertSame( 5000, $state['intake']['allowance'] );
		$this->assertArrayHasKey( 'intake', $state['switches'] );
		$this->assertContains( 'intake', CloudSettings::OPT_IN );
	}
}
