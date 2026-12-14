<?php
/**
 * Settings › EditorialOrbit Cloud: opt-in, connect, plan, switches, disconnect (M8-T06).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Core\Notifications\Jobs\SendEmailJob;
use EditorialOrbit\Modules\Cloud\Admin\CloudAdmin;
use EditorialOrbit\Modules\Cloud\Announcements;
use EditorialOrbit\Modules\Cloud\CloudService;
use EditorialOrbit\Modules\Cloud\CloudSettings;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Signing\Headers;

/**
 * EO-CLD-005 (plugin side), EO-CLD-006 (plugin side), EO-CLD-007, EO-CLD-020 (plugin side).
 */
final class CloudConnectionTest extends CloudTestCase {

	/**
	 * A fresh install sends nothing anywhere: loading the Cloud screen's data, What's new, the
	 * dashboard widget, the notice, the health route, a notification email and the cloud jobs
	 * make zero requests to the cloud.
	 *
	 * @covers TC-CLD-007
	 */
	public function test_nothing_is_sent_before_the_site_connects(): void {
		$state = $this->rest( 'GET', '/cloud' );
		$this->assertSame( 200, $state->get_status() );
		$this->assertFalse( $state->get_data()['connected'] );
		$this->assertSame( 200, $this->rest( 'GET', '/cloud/announcements' )->get_status() );

		$_GET['page'] = 'eorb-plan';
		$admin        = new CloudAdmin(
			fn() => $this->container()->get( Announcements::class ),
			fn() => $this->settings(),
			static fn() => null
		);
		ob_start();
		$admin->notice();
		$admin->render_widget();
		ob_end_clean();

		do_action( Announcements::JOB ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- eorb_cloud_announcements_fetch.
		do_action( 'eorb_cloud_update_check' );
		$sent = apply_filters(
			'eorb_pre_notification_email',
			null,
			array(
				'to'      => 'maya@lumen.test',
				'subject' => 'S',
				'message' => 'M',
				'headers' => array(),
			),
			array(),
			array()
		);
		$this->assertNull( $sent, 'Not connected: WordPress sends the email.' );

		$health = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/editorialorbit/v1/cloud/health' ) );
		$this->assertSame( 401, $health->get_status() );

		$this->assertSame( array(), $this->cloud_requests() );
	}

	/**
	 * Connect with a cloud code: a new key pair, a signed connect with the site's details, and
	 * the screen shows the organisation, plan and "1 of 5".
	 *
	 * @covers TC-CLD-007b
	 */
	public function test_connect_shows_the_organisation_plan_and_sites_used(): void {
		$data = $this->connect()->get_data();

		$this->assertTrue( $data['connected'] );
		$this->assertSame( 'Lumen Media', $data['organization']['name'] );
		$this->assertSame( '5 sites', $data['plan']['name'] );
		$this->assertSame( 1, $data['sites_used'] );
		$this->assertSame( 5, $data['site_allowance'] );
		$this->assertSame( 1199, $data['credits']['left'] );

		$connect = $this->cloud->requests_to( '/v1/sites/connect' );
		$this->assertCount( 1, $connect );
		$this->assertTrue( $connect[0]['verified'], 'Signed with the new key in the body.' );
		$body = $connect[0]['body'];
		foreach ( array( 'code', 'site_url', 'site_uuid', 'name', 'environment', 'plugin_version', 'wp_version', 'locale', 'public_key' ) as $key ) {
			$this->assertArrayHasKey( $key, $body );
		}
		$this->assertSame( home_url( '/' ), Headers::get( $connect[0]['headers'], Headers::SITE_URL ) );
		$this->assertStringStartsWith( 'EditorialOrbit/', $connect[0]['agent'] );

		// The secret key is stored encrypted, never in the clear.
		$stored = get_option( CloudSettings::OPTION );
		$this->assertStringStartsWith( 'eo1:', $stored['secret_key'] );
		$this->assertSame( KeyPair::key_id( (string) $this->cloud->site_key ), $stored['key_id'] );
		$this->assertSame( $this->cloud->keys->id(), $stored['cloud_key_id'] );

		// Every later call is signed with the stored key and verifies at the cloud.
		foreach ( $this->cloud->requests as $request ) {
			if ( '/v1/health' !== $request['path'] ) {
				$this->assertTrue( $request['verified'], $request['path'] );
			}
		}
	}

	/**
	 * Connect errors in plain words.
	 *
	 * @covers TC-CLD-007b
	 */
	public function test_connect_errors_are_plain(): void {
		$bad = $this->rest( 'POST', '/cloud/connect', array( 'code' => 'EO-PAIR-1234' ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'eorb_cloud_code_invalid', $bad->get_data()['code'] );
		$this->assertSame( array(), $this->cloud_requests(), 'A malformed code is refused before anything is sent.' );

		foreach ( array(
			array( 400, 'eorb_cloud_code_used', 'That code was already used. Make a new one in your account.' ),
			array( 400, 'eorb_cloud_code_expired', 'That code expired. Make a new one in your account.' ),
			array( 409, 'eorb_cloud_site_limit', 'Your plan includes 5 sites and all are connected. Disconnect one or change plan.' ),
		) as [ $status, $code, $message ] ) {
			$this->cloud->routes['POST /v1/sites/connect'] = static fn(): array => array( $status, MockCloud::error( $code, 'Your plan includes 5 sites and all are connected. Disconnect one or change plan.', $status ) );
			$response                                      = $this->rest( 'POST', '/cloud/connect', array( 'code' => MockCloud::code( $code ) ) );
			$this->assertSame( $status, $response->get_status(), $code );
			$this->assertSame( $code, $response->get_data()['code'] );
			$this->assertSame( $message, $response->get_data()['message'] );
			$this->assertFalse( $this->settings()->is_connected() );
		}

		unset( $this->cloud->routes['POST /v1/sites/connect'] );
		$this->cloud->unreachable = true;
		$down                     = $this->rest( 'POST', '/cloud/connect', array( 'code' => MockCloud::code() ) );
		$this->assertSame( 502, $down->get_status() );
		$this->assertStringContainsString( 'Couldn’t reach EditorialOrbit Cloud', $down->get_data()['message'] );
	}

	/**
	 * An answer that isn't signed by the cloud's key is dropped: no connection.
	 *
	 * @covers TC-CLD-007b
	 */
	public function test_unsigned_answers_are_dropped(): void {
		$this->cloud->unsigned = true;
		$response              = $this->rest( 'POST', '/cloud/connect', array( 'code' => MockCloud::code() ) );
		$this->assertSame( 502, $response->get_status() );
		$this->settings()->flush();
		$this->assertFalse( $this->settings()->is_connected() );
	}

	/**
	 * A switch off is saved here and told to the cloud; with Notifications off, a notification
	 * goes out with WordPress email and the cloud isn't called; on, it's handed to the cloud.
	 *
	 * @covers TC-CLD-007b
	 * @covers TC-CLD-011
	 */
	public function test_notifications_switch_off_uses_wordpress_email(): void {
		$this->connect();

		$off = $this->rest( 'PATCH', '/cloud/services', array( 'services' => array( 'notifications' => false ) ) );
		$this->assertSame( 200, $off->get_status() );
		$this->assertFalse( $off->get_data()['switches']['notifications'] );
		$this->assertFalse( $this->cloud->services['notifications'], 'The cloud was told.' );
		$this->settings()->flush();

		$before = count( $this->cloud->requests );
		$mails  = array();
		$catch  = static function ( $pre, $atts ) use ( &$mails ) {
			$mails[] = $atts;
			return true;
		};
		add_filter( 'pre_wp_mail', $catch, 10, 2 );
		$job = $this->container()->get( SendEmailJob::class );
		$this->send_one( $job );
		$this->assertCount( 1, $mails, 'WordPress sent it.' );
		$this->assertSame( array(), $this->cloud->requests_to( '/v1/notifications' ) );
		$this->assertSame( $before, count( $this->cloud->requests ) );

		$this->rest( 'PATCH', '/cloud/services', array( 'services' => array( 'notifications' => true ) ) );
		$this->settings()->flush();
		$mails = array();
		$this->send_one( $job );
		remove_filter( 'pre_wp_mail', $catch, 10 );
		$this->assertSame( array(), $mails, 'The cloud sent it.' );
		$handed = $this->cloud->requests_to( '/v1/notifications' );
		$this->assertCount( 1, $handed );
		$this->assertSame( 'email', $handed[0]['body']['messages'][0]['channel'] );
		$this->assertNotEmpty( $handed[0]['body']['reply_to'] );
		$this->assertArrayHasKey( 'broadcast', $handed[0]['body'] );
	}

	/**
	 * A delivery the cloud marks `failed` falls back to WordPress email.
	 *
	 * @covers TC-CLD-011
	 */
	public function test_permanent_cloud_failure_falls_back_to_wordpress_email(): void {
		$this->connect();
		$this->cloud->routes['POST /v1/notifications'] = static fn(): array => array(
			202,
			array(
				'deliveries' => array(
					array(
						'channel' => 'email',
						'status'  => 'failed',
						'error'   => 'bounced',
					),
				),
			),
		);
		$sent = apply_filters(
			'eorb_pre_notification_email',
			null,
			array(
				'to'      => 'maya@lumen.test',
				'subject' => 'S',
				'message' => '<p>M</p>',
				'headers' => array(),
			),
			array(
				array(
					'id'         => 1,
					'event_type' => 'task_needs_approval',
				),
			),
			array(
				'text' => 'M',
				'link' => admin_url(),
			)
		);
		$this->assertNull( $sent );

		$this->cloud->unreachable = true;
		$sent                     = apply_filters(
			'eorb_pre_notification_email',
			null,
			array(
				'to'      => 'maya@lumen.test',
				'subject' => 'S',
				'message' => 'M',
				'headers' => array(),
			),
			array(),
			array()
		);
		$this->assertNull( $sent, 'Unreachable: WordPress sends it.' );
	}

	/**
	 * With the cloud unreachable the screen keeps the last known plan and says so; with the plan
	 * gone the services are off; local features never ask.
	 *
	 * @covers TC-CLD-007c
	 */
	public function test_unreachable_cloud_keeps_the_last_plan(): void {
		$this->connect();
		$this->cloud->unreachable = true;

		$state = $this->container()->get( CloudService::class )->state( false );
		$this->container()->get( CloudService::class )->refresh( true );
		$state = $this->rest( 'GET', '/cloud' )->get_data();
		$this->assertTrue( $state['connected'] );
		$this->assertFalse( $state['reachable'] );
		$this->assertSame( '5 sites', $state['plan']['name'] );
		$this->assertTrue( $this->settings()->service_enabled( 'notifications' ), 'Last known answer.' );

		$this->cloud->unreachable = false;
		$this->cloud->plan        = null;
		$this->container()->get( CloudService::class )->refresh( true );
		$this->assertFalse( $this->settings()->service_enabled( 'notifications' ) );
		$this->assertFalse( $this->settings()->service_enabled( 'relay' ) );
	}

	/**
	 * No local feature reads the cloud plan (ADR-024): only the Cloud and AI modules use the
	 * cloud settings.
	 *
	 * @covers TC-CLD-007c
	 */
	public function test_no_local_code_path_reads_the_plan(): void {
		$root  = dirname( __DIR__, 5 ) . '/src';
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		$found = array();
		foreach ( $files as $file ) {
			$path = str_replace( '\\', '/', (string) $file );
			if ( ! str_ends_with( $path, '.php' ) || str_contains( $path, '/Modules/Cloud/' ) || str_contains( $path, '/Modules/Ai/' ) ) {
				continue;
			}
			$code = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading source in a test.
			if ( 1 === preg_match( '/CloudSettings|->serving\(\)|service_enabled\(/', $code ) ) {
				$found[] = substr( $path, strlen( $root ) );
			}
		}
		$this->assertSame( array(), $found );
	}

	/**
	 * The account disconnected the site: the next call answers unpaired and the keys go.
	 *
	 * @covers TC-CLD-006
	 */
	public function test_unpaired_answer_deletes_the_keys(): void {
		$this->connect();
		$this->cloud->site_key = null;

		$this->container()->get( CloudService::class )->refresh( true );
		$this->settings()->flush();
		$this->assertFalse( $this->settings()->is_connected() );
		$state = $this->rest( 'GET', '/cloud' )->get_data();
		$this->assertSame( 'unpaired', $state['notice'] );
	}

	/**
	 * Disconnect deletes the keys even when the cloud can't be reached.
	 *
	 * @covers TC-CLD-006
	 */
	public function test_disconnect_deletes_keys_even_when_unreachable(): void {
		$this->connect();
		$response = $this->rest( 'POST', '/cloud/disconnect' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['told'] );
		$this->assertNull( $this->cloud->site_key );

		$this->connect();
		$this->cloud->unreachable = true;
		$response                 = $this->rest( 'POST', '/cloud/disconnect' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['told'] );
		$this->settings()->flush();
		$this->assertFalse( $this->settings()->is_connected() );
		$this->assertArrayNotHasKey( 'secret_key', (array) get_option( CloudSettings::OPTION ) );
	}

	/**
	 * Only administrators reach the routes.
	 *
	 * @covers TC-CLD-007
	 */
	public function test_routes_need_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->rest( 'GET', '/cloud' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/cloud/connect', array( 'code' => MockCloud::code() ) )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/cloud/disconnect' )->get_status() );
		$this->assertSame( array(), $this->cloud_requests() );
	}

	/**
	 * Queue and send one notification email through the real job.
	 *
	 * @param SendEmailJob $job Job.
	 */
	private function send_one( SendEmailJob $job ): void {
		$send = new \ReflectionMethod( $job, 'send' );
		$send->setAccessible( true );
		$send->invoke(
			$job,
			array(
				'to'      => 'maya@lumen.test',
				'subject' => 'Spring launch needs your approval',
				'html'    => '<p>Hi</p>',
				'text'    => 'Hi',
				'link'    => admin_url( 'admin.php?page=eorb-task&id=1' ),
			),
			array(
				array(
					'id'         => 7,
					'event_type' => 'task_needs_approval',
				),
			)
		);
	}
}
