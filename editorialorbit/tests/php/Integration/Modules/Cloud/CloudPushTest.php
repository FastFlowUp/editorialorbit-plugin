<?php
/**
 * Browser notifications and one-click unsubscribe (M8-T10, R611).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Core\Notifications\Jobs\SendEmailJob;
use EditorialOrbit\Core\Notifications\Unsubscribe;
use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Modules\Cloud\Admin\PushProfile;
use EditorialOrbit\Modules\Cloud\CloudPush;

/**
 * EO-CLD-011 (plugin side): web push sign-up per user, and the signed one-click unsubscribe the
 * cloud puts in `List-Unsubscribe`.
 */
final class CloudPushTest extends CloudTestCase {

	private const SUBSCRIPTION = array(
		'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123',
		'keys'     => array(
			'p256dh' => 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM',
			'auth'   => 'tBHItJI5svbpez7KI4CCXg',
		),
	);

	/**
	 * Set up: the cloud's VAPID key and push routes.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->cloud->routes['GET /v1/notifications/vapid-key']             = static fn(): array => array( 200, array( 'public_key' => str_repeat( 'B', 87 ) ) );
		$this->cloud->routes['POST /v1/notifications/push-subscriptions']   = static fn(): array => array( 201, array( 'id' => 'ch_1' ) );
		$this->cloud->routes['DELETE /v1/notifications/push-subscriptions'] = static fn(): array => array( 200, array( 'removed' => 1 ) );
	}

	/**
	 * Not offered before connecting; connected, a user signs a browser up with an opaque
	 * user_ref and removes it again; the profile row shows on their own profile only.
	 *
	 * @covers TC-CLD-011b
	 */
	public function test_browser_sign_up_per_user(): void {
		$me = get_current_user_id();
		$this->assertFalse( $this->rest( 'GET', '/cloud/push' )->get_data()['available'] );
		$this->assertSame( 409, $this->rest( 'POST', '/cloud/push', array( 'subscription' => self::SUBSCRIPTION ) )->get_status() );
		$this->assertSame( array(), $this->cloud_requests(), 'Nothing is sent before connecting.' );

		$this->connect();
		$state = $this->rest( 'GET', '/cloud/push' )->get_data();
		$this->assertTrue( $state['available'] );
		$this->assertSame( str_repeat( 'B', 87 ), $state['public_key'] );

		$this->assertSame( 400, $this->rest( 'POST', '/cloud/push', array( 'subscription' => array( 'endpoint' => 'http://insecure.test' ) ) )->get_status() );
		$on = $this->rest( 'POST', '/cloud/push', array( 'subscription' => self::SUBSCRIPTION ) );
		$this->assertSame( 200, $on->get_status(), (string) wp_json_encode( $on->get_data() ) );
		$this->assertSame( array( self::SUBSCRIPTION['endpoint'] ), $on->get_data()['endpoints'] );
		$sent = $this->cloud->requests_to( '/v1/notifications/push-subscriptions' );
		$this->assertCount( 1, $sent );
		$this->assertTrue( $sent[0]['verified'] );
		$this->assertSame( CloudPush::user_ref( $me ), $sent[0]['body']['user_ref'] );
		$this->assertMatchesRegularExpression( '/^u_[0-9a-f]{24}$/', $sent[0]['body']['user_ref'] );

		// The profile row: own profile only.
		$profile = new PushProfile( fn(): CloudPush => $this->container()->get( CloudPush::class ) );
		ob_start();
		$profile->render( wp_get_current_user() );
		$this->assertStringContainsString( 'Browser notifications', (string) ob_get_clean() );
		ob_start();
		$profile->render( get_userdata( self::factory()->user->create( array( 'role' => 'editor' ) ) ) );
		$this->assertSame( '', (string) ob_get_clean() );

		$off = $this->rest( 'DELETE', '/cloud/push', array( 'endpoint' => self::SUBSCRIPTION['endpoint'] ) );
		$this->assertSame( array(), $off->get_data()['endpoints'] );
		$this->assertSame( self::SUBSCRIPTION['endpoint'], $this->cloud->requests_to( '/v1/notifications/push-subscriptions' )[1]['body']['endpoint'] );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->rest( 'GET', '/cloud/push' )->get_status() );
	}

	/**
	 * The hand-off carries the recipient's user_ref and a signed one-click unsubscribe address;
	 * POSTing it turns that email off (GET only asks); a changed link is refused.
	 *
	 * @covers TC-CLD-011c
	 */
	public function test_one_click_unsubscribe(): void {
		$this->connect();
		$sam = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'sam@lumen.test',
			)
		);
		add_filter( 'pre_wp_mail', '__return_true' );
		$send = new \ReflectionMethod( SendEmailJob::class, 'send' );
		$send->setAccessible( true );
		$send->invoke(
			$this->container()->get( SendEmailJob::class ),
			array(
				'to'      => 'sam@lumen.test',
				'subject' => 'Spring launch needs your approval',
				'html'    => '<p>Hi</p>',
				'text'    => 'Hi',
				'link'    => admin_url( 'admin.php?page=eorb-task&id=1' ),
			),
			array(
				array(
					'id'         => 9,
					'user_id'    => $sam,
					'event_type' => 'submitted_for_review',
				),
			)
		);
		remove_filter( 'pre_wp_mail', '__return_true' );

		$message = $this->cloud->requests_to( '/v1/notifications' )[0]['body']['messages'][0];
		$this->assertSame( CloudPush::user_ref( $sam ), $message['user_ref'] );
		$url = (string) $message['unsubscribe_url'];
		$this->assertStringStartsWith( admin_url( 'admin-post.php' ), $url );
		$query = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( Unsubscribe::ACTION, $query['action'] );

		$prefs = $this->container()->get( UserPreferences::class );
		$event = (string) $query['e'];
		$this->assertTrue( $prefs->notifications( $sam )[ $event ]['email'] );
		$this->assertNull( Unsubscribe::verify( $query['u'], $query['e'], $query['t'] . 'x' ), 'A changed token is refused.' );
		$this->assertNull( Unsubscribe::verify( (string) ( $sam + 1 ), $query['e'], $query['t'] ), 'Another user is refused.' );

		// GET asks, POST unsubscribes (RFC 8058 one-click).
		$this->assertSame( 'Unsubscribe', $this->handle( 'GET', $query )['title'] );
		$this->assertTrue( $prefs->notifications( $sam )[ $event ]['email'], 'Opening the link changes nothing.' );
		$done = $this->handle( 'POST', $query );
		$this->assertSame( 'Unsubscribed', $done['title'] );
		$this->assertFalse( $prefs->notifications( $sam )[ $event ]['email'] );
		$this->assertTrue( $prefs->notifications( $sam )[ $event ]['in_app'], 'Only email is turned off.' );
		$this->assertSame( 400, $this->handle( 'POST', array( 't' => 'nope' ) + $query )['status'] );
	}

	/**
	 * Run the admin-post handler, catching wp_die.
	 *
	 * @param string               $method Method.
	 * @param array<string, mixed> $query  Query.
	 * @return array{title: string, status: int}
	 */
	private function handle( string $method, array $query ): array {
		$_GET                      = $query;
		$_SERVER['REQUEST_METHOD'] = $method;
		$caught                    = array(
			'title'  => '',
			'status' => 0,
		);
		$handler                   = static function () use ( &$caught ) {
			return static function ( $message, $title, $args ) use ( &$caught ) {
				unset( $message );
				$caught = array(
					'title'  => (string) $title,
					'status' => (int) ( $args['response'] ?? 0 ),
				);
				throw new \RuntimeException( 'wp_die' );
			};
		};
		add_filter( 'wp_die_handler', $handler, 9999 );
		try {
			do_action( 'admin_post_nopriv_' . Unsubscribe::ACTION ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own admin-post hook.
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		remove_filter( 'wp_die_handler', $handler, 9999 );
		$_GET                      = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';

		return $caught;
	}

	/**
	 * The reference is random and stored: other salts give the same one, it can't be worked out
	 * from the user ID, and a sign-up from before it was stored is renewed by the profile screen.
	 *
	 * @covers TC-CLD-011d
	 */
	public function test_user_ref_survives_a_salt_change_and_old_sign_ups_are_renewed(): void {
		$this->connect();
		$me  = get_current_user_id();
		$old = self::SUBSCRIPTION['endpoint'];
		update_user_meta( $me, CloudPush::META, array( $old ) ); // Signed up by a version without stored references.

		$state = $this->rest( 'GET', '/cloud/push' )->get_data();
		$this->assertSame( array(), $state['endpoints'] );
		$this->assertSame( array( $old ), $state['renew'], 'The browser is asked to sign up again.' );

		$ref = CloudPush::user_ref( $me );
		add_filter( 'salt', static fn(): string => 'rotated' );
		wp_cache_flush();
		$this->assertSame( $ref, CloudPush::user_ref( $me ) );
		$this->assertNotSame( $ref, CloudPush::user_ref( self::factory()->user->create() ) );

		$state = $this->rest( 'POST', '/cloud/push', array( 'subscription' => self::SUBSCRIPTION ) )->get_data();
		$this->assertSame( array( $old ), $state['endpoints'] );
		$this->assertSame( array(), $state['renew'] );
		$sent = $this->cloud->requests_to( '/v1/notifications/push-subscriptions' );
		$this->assertSame( $ref, end( $sent )['body']['user_ref'] );

		CloudPush::forget_all();
		$this->assertNotSame( $ref, CloudPush::user_ref( $me ), 'A new connection starts with a new reference.' );
	}
}
