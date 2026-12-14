<?php
/**
 * Pause everything when the site's address or environment changes (EO-CORE-018, M2-T51).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Instance;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Instance\CloneGuard;
use EditorialOrbit\Core\Instance\InstanceBanner;
use EditorialOrbit\Core\Instance\InstanceIdentity;
use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Core\Instance\InstanceServiceProvider;
use EditorialOrbit\Core\Instance\ReleaseJob;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Plugin;
use WP_Error;

/**
 * CloneGuard, the quiet address-form update, `423 eorb_safe_mode`, outgoing requests, and the
 * end of safe mode when the address comes back.
 */
final class SafeModeTest extends InstanceTestCase {

	/**
	 * A database copy at a new address turns safe mode on at the first admin page, logs it,
	 * fires the hook once, and alerts administrators in-app only.
	 *
	 * @covers TC-CORE-018
	 */
	public function test_a_new_address_turns_safe_mode_on(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$emails = count( $this->pending( 'eorb_notification_email' ) );
		$this->move_to( 'https://staging.lumen.com' );
		$this->environment = 'staging';

		wp_set_current_user( $admin );
		$this->admin_page();
		$this->admin_page();

		$safe = $this->stored()['safe_mode'];
		$this->assertTrue( $safe['on'] );
		$this->assertSame( 'both', $safe['reason'] );
		$this->assertNotEmpty( $safe['since'] );
		$this->assertSame( 'staging.lumen.com', $safe['seen_url'] );
		$this->assertSame( 'staging', $safe['seen_environment'] );

		$this->assertSame( array( 'instance.safe_mode_on' ), array_column( $this->activity(), 'action' ) );
		$this->assertSame( array( array( true, 'both' ) ), $this->changes );

		$alerts = $this->notifications( 'instance_changed' );
		$this->assertCount( 1, array_filter( $alerts, static fn( array $row ): bool => $row['user_id'] === $admin ) );
		$this->assertSame( array( 'none' ), array_values( array_unique( array_column( $alerts, 'email_status' ) ) ) );
		$this->assertCount( $emails, $this->pending( 'eorb_notification_email' ) );
	}

	/**
	 * A staging refresh runs search-replace over the copied database, rewriting the recorded
	 * address to the copy's: the base64 copy still knows the original, so the copy pauses and
	 * the banner names both addresses (R355).
	 *
	 * @covers TC-CORE-018
	 */
	public function test_a_search_replaced_copy_still_pauses(): void {
		$stored        = $this->stored();
		$stored['url'] = 'https://staging.lumen.com';
		update_option( InstanceService::OPTION, $stored );
		$this->move_to( 'https://staging.lumen.com' );

		$this->assertTrue( $this->guard()->check() );
		$after = $this->stored();
		$this->assertSame( 'url_changed', $after['safe_mode']['reason'] );
		$this->assertSame(
			"This site's address changed from lumen.com to staging.lumen.com. Publishing is paused until you tell us what this site is.",
			InstanceService::changed_title( InstanceService::shape( $after ), (string) $after['safe_mode']['seen_url'], (string) $after['safe_mode']['seen_environment'] )
		);
	}

	/**
	 * An identity recorded before R355 has no `url_b64`: the next check at the original adds it,
	 * so a search-replace copy made afterwards still pauses (R977; found by the M2-T56 clone e2e,
	 * where the main site's identity dated from 5 Dec).
	 *
	 * @covers TC-CORE-018
	 */
	public function test_an_identity_without_the_encoded_address_gets_it_at_the_original(): void {
		$stored = $this->stored();
		unset( $stored['url_b64'] );
		update_option( InstanceService::OPTION, $stored );

		$this->assertFalse( $this->guard()->check() );
		$this->assertSame( base64_encode( (string) $stored['url'] ), $this->stored()['url_b64'] ?? null ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the stored form.

		$copied        = $this->stored();
		$copied['url'] = 'https://staging.lumen.com';
		update_option( InstanceService::OPTION, $copied );
		$this->move_to( 'https://staging.lumen.com' );
		$this->assertTrue( $this->guard()->check() );
		$this->assertSame( 'url_changed', $this->stored()['safe_mode']['reason'] );
	}

	/**
	 * Only the environment changed: `environment_changed`, and the banner says so.
	 *
	 * @covers TC-CORE-018b
	 */
	public function test_only_the_environment_changed(): void {
		$this->environment = 'staging';
		$this->assertTrue( $this->guard()->check() );

		$stored = $this->stored();
		$this->assertSame( 'environment_changed', $stored['safe_mode']['reason'] );
		$this->assertSame(
			'This site changed from Production to Staging. Publishing is paused until you tell us what this site is.',
			InstanceService::changed_title( $stored, (string) $stored['safe_mode']['seen_url'], (string) $stored['safe_mode']['seen_environment'] )
		);
	}

	/**
	 * Address and environment both changed: `both`, with both seen values.
	 *
	 * @covers TC-CORE-018c
	 */
	public function test_address_and_environment_changed(): void {
		$this->move_to( 'https://staging.lumen.com' );
		$this->environment = 'development';
		$this->guard()->check();

		$safe = $this->stored()['safe_mode'];
		$this->assertSame( 'both', $safe['reason'] );
		$this->assertSame( 'staging.lumen.com', $safe['seen_url'] );
		$this->assertSame( 'development', $safe['seen_environment'] );
	}

	/**
	 * HTTP ↔ HTTPS alone isn't a new address.
	 *
	 * @covers TC-CORE-018d
	 */
	public function test_scheme_only_is_the_same_instance(): void {
		$this->move_to( 'http://lumen.com' );
		$this->guard()->check();
		$this->move_to( 'https://lumen.com' );
		$this->assertFalse( $this->guard()->check() );
		$this->assertFalse( $this->service()->in_safe_mode() );
		$this->assertSame( array(), $this->activity() );
	}

	/**
	 * A leading `www.` and a trailing slash: no safe mode, no alert; the recorded address takes
	 * the current form with one `address_form_changed` history entry each time.
	 *
	 * @covers TC-CORE-018e
	 */
	public function test_www_and_trailing_slash_only_update_the_recorded_form(): void {
		$this->move_to( 'https://www.lumen.com/' );
		$this->admin_page();
		$this->assertSame( 'https://www.lumen.com', $this->stored()['url'] );

		$this->move_to( 'http://lumen.com' );
		$this->admin_page();

		$stored = $this->stored();
		$this->assertSame( 'http://lumen.com', $stored['url'] );
		$this->assertFalse( $stored['safe_mode']['on'] );
		$this->assertSame( array( 'recorded', 'address_form_changed', 'address_form_changed' ), array_column( $stored['history'], 'event' ) );
		$this->assertSame( array(), $this->activity() );
		$this->assertSame( array(), $this->notifications( 'instance_changed' ) );
		$this->assertSame( array(), $this->changes );
	}

	/**
	 * Any other host, port or path change is a new address.
	 *
	 * @covers TC-CORE-018s
	 */
	public function test_other_host_port_or_path_changes_are_new_addresses(): void {
		$cases = array(
			'https://news.lumen.com' => 'news.lumen.com',
			'https://lumen.com/news' => 'lumen.com/news',
			'https://lumen.com:8443' => 'lumen.com:8443',
			'https://lumenhq.com'    => 'lumenhq.com',
		);
		foreach ( $cases as $url => $key ) {
			$this->move_to( $url );
			$this->assertTrue( $this->guard()->check(), $url );
			$this->assertSame( 'url_changed', $this->stored()['safe_mode']['reason'], $url );
			$this->assertSame( $key, $this->stored()['safe_mode']['seen_url'], $url );

			$this->move_to( 'https://lumen.com' );
			$this->assertFalse( $this->guard()->check(), $url );
		}
	}

	/**
	 * Publishing routes answer `423` with a message that names nothing about the original.
	 *
	 * @covers TC-CORE-018h
	 */
	public function test_publishing_routes_are_refused_with_423(): void {
		$this->become_staging_copy();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$install_id = (string) $this->stored()['install_id'];

		$requests = array(
			array( 'PATCH', '/tasks/1', array( 'status' => 'published' ) ),
			array( 'PATCH', '/tasks/1', array( 'status' => 'scheduled' ) ),
			array(
				'POST',
				'/tasks/bulk',
				array(
					'ids'     => array( 1 ),
					'changes' => array( 'status' => 'published' ),
				),
			),
			array( 'POST', '/sites', array( 'url' => 'https://blog.lumen.com' ) ),
			array( 'PUT', '/tasks/1/targets', array() ),
			array( 'POST', '/agents/abilities/publish-task', array() ),
		);
		foreach ( $requests as list( $method, $path, $body ) ) {
			$response = $this->call( $method, $path, $body );
			$this->assertSame( 423, $response->get_status(), $method . ' ' . $path );
			$this->assertSame( 'eorb_safe_mode', $response->get_data()['code'] );
			$this->assertSame( "Publishing is paused because this site's address changed.", $response->get_data()['message'] );
			$encoded = (string) wp_json_encode( $response->get_data() );
			$this->assertStringNotContainsString( 'lumen.com', $encoded );
			$this->assertStringNotContainsString( $install_id, $encoded );
		}

		// Reading and the choice itself still work.
		$this->assertSame( 200, $this->call( 'GET', '/instance' )->get_status() );
	}

	/**
	 * A site in safe mode answers every signed connector request with `423` and does nothing.
	 *
	 * @covers TC-CORE-018p
	 */
	public function test_connector_requests_answer_423_in_safe_mode(): void {
		$this->assertNotSame( 423, $this->call( 'GET', '/connector/health' )->get_status() );

		$this->become_staging_copy();
		foreach ( array( array( 'PUT', '/connector/publications/pt_01' ), array( 'GET', '/connector/health' ), array( 'POST', '/connector/v1/webhooks' ) ) as list( $method, $path ) ) {
			$response = $this->call( $method, $path, array() );
			$this->assertSame( 423, $response->get_status(), $method . ' ' . $path );
			$this->assertSame( 'eorb_safe_mode', $response->get_data()['code'] );
		}
	}

	/**
	 * Nothing leaves: every EditorialOrbit request returns the paused error; other plugins'
	 * requests are untouched.
	 *
	 * @covers TC-CORE-018j
	 */
	public function test_outgoing_requests_are_refused(): void {
		$this->become_staging_copy();

		$ours = wp_remote_get( 'https://license.editorialorbit.com/check', array( 'user-agent' => 'EditorialOrbit-Pro/1.0; https://staging.lumen.com' ) );
		$this->assertInstanceOf( WP_Error::class, $ours );
		$this->assertSame( 'eorb_safe_mode', $ours->get_error_code() );

		$theirs = wp_remote_get( 'https://example.org/feed', array( 'user-agent' => 'WordPress/6.6' ) );
		$this->assertNotInstanceOf( WP_Error::class, $theirs );
		$this->assertSame( array( 'https://example.org/feed' ), $this->sent );
	}

	/**
	 * Safe mode, then the address comes back before anyone chose: safe mode ends by itself,
	 * `address_restored` is logged, and the held actions run again in their original order.
	 *
	 * @covers TC-CORE-018m
	 */
	public function test_restored_address_ends_safe_mode_and_releases_in_order(): void {
		$order = array();
		$hook  = 'eorb_test_held_work';
		$track = static function ( $payload ) use ( &$order ): void {
			$order[] = (int) ( $payload['n'] ?? 0 );
		};
		add_action( $hook, $track );

		$this->become_staging_copy();
		$ids = array();
		for ( $n = 1; $n <= 5; $n++ ) {
			$ids[] = as_schedule_single_action( time() - 60 + $n, $hook, array( array( 'n' => $n ) ), JobScheduler::group( 'library' ) );
		}
		foreach ( $ids as $id ) {
			$this->process( (int) $id );
		}
		$this->assertSame( array(), $order );
		$this->assertCount( 5, $this->stored()['safe_mode']['held'] );

		$this->move_to( 'https://lumen.com' );
		$this->environment = 'production';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->admin_page();

		$stored = $this->stored();
		$this->assertFalse( $stored['safe_mode']['on'] );
		$off = array_values( array_filter( $this->activity(), static fn( array $row ): bool => 'instance.safe_mode_off' === $row['action'] ) );
		$this->assertCount( 1, $off );
		$this->assertSame( 'address_restored', $off[0]['meta']['reason'] );
		$this->assertContains( array( false, 'address_restored' ), $this->changes );

		$release = array_keys( $this->pending( ReleaseJob::HOOK ) );
		$this->assertCount( 1, $release );
		$this->process( (int) $release[0] );

		$queued = array_keys( $this->pending( $hook ) );
		$this->assertCount( 5, $queued );
		foreach ( $queued as $id ) {
			$this->process( (int) $id );
		}
		$this->assertSame( array( 1, 2, 3, 4, 5 ), $order );
		remove_action( $hook, $track );

		// The toast, for administrators.
		$state = ( new InstanceBanner( $this->service() ) )->state();
		$this->assertSame( 'This site is back at lumen.com. Publishing is on again.', $state['restored'] ?? null );
	}

	/**
	 * `EORB_INSTANCE_CHECK = false`: no safe mode, and Site Health recommends turning it on.
	 *
	 * @covers TC-CORE-018n
	 */
	public function test_check_off_means_no_safe_mode_and_a_recommendation(): void {
		$identity = new InstanceIdentity( static fn( string $name ) => InstanceIdentity::CHECK_CONSTANT === $name ? false : ( defined( $name ) ? constant( $name ) : null ) );
		$service  = new InstanceService( $identity );
		$guard    = new CloneGuard( $service );

		$this->move_to( 'https://staging.lumen.com' );
		$this->assertFalse( $guard->check() );
		$this->assertFalse( $this->stored()['safe_mode']['on'] );

		$container = new Container();
		$provider  = new InstanceServiceProvider();
		$provider->register( $container );
		$container->instance( InstanceIdentity::class, $identity );
		$result = $provider->check_off_test();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertSame( InstanceServiceProvider::TEST_CHECK_OFF, $result['test'] );
		$this->assertStringContainsString( 'EORB_INSTANCE_CHECK', $result['description'] );
	}

	/**
	 * A mention in safe mode: the in-app notification is created, its email job is held and
	 * `wp_mail` is never called.
	 *
	 * @covers TC-CORE-018i
	 */
	public function test_mentions_notify_in_app_and_hold_the_email(): void {
		$mails = 0;
		$count = static function ( $preempt ) use ( &$mails ) {
			++$mails;
			return $preempt;
		};
		add_filter( 'pre_wp_mail', $count );

		$this->become_staging_copy();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$ids = Plugin::instance()->container()->get( Notifier::class )->notify( 'mentioned', array( $editor ), array( 'vars' => array( 'task' => 'Launch post' ) ) );
		$this->assertCount( 1, $ids );

		$jobs = array_keys( $this->pending( 'eorb_notification_email' ) );
		$this->assertNotEmpty( $jobs );
		foreach ( $jobs as $id ) {
			$this->process( (int) $id );
		}
		$this->assertSame( 0, $mails );
		$this->assertNotEmpty( $this->pending( 'eorb_notification_email' ) );
		remove_filter( 'pre_wp_mail', $count );
	}
}
