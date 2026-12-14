<?php
/**
 * Add an image from a link, SSRF-safe (M1-T134, R66, EO-WF-044, security.md §5b).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Media;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Media\AddressGuard;
use EditorialOrbit\Core\Media\MediaServiceProvider;
use EditorialOrbit\Core\Media\RemoteMediaFetcher;
use EditorialOrbit\Core\Media\RemoteMediaStore;
use EditorialOrbit\Core\Security\ExternalRequests;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;
use WP_Error;

/**
 * The HTTP layer is mocked with `pre_http_request` (a spy that records every request and serves
 * canned answers, streaming the body to the requested file like WordPress does) and DNS with a
 * stub resolver, so no test leaves the machine.
 *
 * @covers TC-WF-044
 * @covers TC-WF-044b
 * @covers TC-WF-044c
 * @covers TC-WF-044d
 * @covers TC-WF-044e
 * @covers TC-WF-044f
 * @covers TC-WF-044g
 * @covers TC-WF-044h
 */
final class RemoteMediaSsrfTest extends RestTestCase {

	/**
	 * Canned answers: URL => response array or WP_Error.
	 *
	 * @var array<string, array<string, mixed>|WP_Error>
	 */
	private array $answers = array();

	/**
	 * Requests seen: `{url, args}`.
	 *
	 * @var list<array{url: string, args: array<string, mixed>}>
	 */
	private array $requests = array();

	/**
	 * DNS answers: host => list of lists (one per lookup; the last repeats).
	 *
	 * @var array<string, list<list<string>>>
	 */
	private array $dns = array();

	/**
	 * Lookups made: host => count.
	 *
	 * @var array<string, int>
	 */
	private array $lookups = array();

	/**
	 * For each request: whether the pinning callback was hooked while it was in flight.
	 *
	 * @var list<bool>
	 */
	private array $pinned_in_flight = array();

	/**
	 * Whether `EORB_DISABLE_EXTERNAL_REQUESTS` is on for the fetcher.
	 *
	 * @var bool
	 */
	private bool $disabled = false;

	public function set_up(): void {
		parent::set_up();
		$this->answers  = array();
		$this->requests = array();
		$this->lookups  = array();

		$this->pinned_in_flight = array();
		$this->disabled         = false;
		$this->dns              = array(
			'press.northwind.example'    => array( array( '93.184.216.34' ) ),
			'cdn.northwind.example'      => array( array( '93.184.216.35' ) ),
			'intranet.northwind.example' => array( array( '192.168.1.20' ) ),
		);
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
		$this->fresh_services();
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'answer' ), 10 );
		remove_all_filters( 'upload_size_limit' );
		remove_all_filters( 'eorb_remote_media_args' );
		// Put the real services back for the other tests.
		( new MediaServiceProvider() )->register( Plugin::instance()->container() );
		Plugin::instance()->container()->instance( ExternalRequests::class, new ExternalRequests() );
		parent::tear_down();
	}

	/**
	 * Fresh media services with the stub resolver and switch, and fresh routes.
	 */
	private function fresh_services(): void {
		$container = Plugin::instance()->container();
		( new MediaServiceProvider() )->register( $container );
		$container->instance(
			AddressGuard::class,
			new AddressGuard(
				function ( string $host ): array {
					$this->lookups[ $host ] = ( $this->lookups[ $host ] ?? 0 ) + 1;
					$answers                = $this->dns[ $host ] ?? array( array() );
					return $answers[ min( $this->lookups[ $host ], count( $answers ) ) - 1 ];
				}
			)
		);
		$container->instance( ExternalRequests::class, new ExternalRequests( fn( string $name ) => ExternalRequests::CONSTANT === $name && $this->disabled ? true : null ) );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * `pre_http_request`: record, then serve the canned answer (streamed to the file, cut at
	 * `limit_response_size` like WordPress), or a 404.
	 *
	 * @param mixed  $preempt Earlier value.
	 * @param mixed  $args    Arguments.
	 * @param string $url     Address.
	 * @return mixed
	 */
	public function answer( $preempt, $args, $url ) {
		if ( false !== $preempt ) {
			return $preempt;
		}

		$args             = (array) $args;
		$this->requests[] = array(
			'url'  => (string) $url,
			'args' => $args,
		);

		// What WordPress's cURL transport does just before sending: run `http_api_curl` on the handle.
		$fetcher                  = Plugin::instance()->container()->get( RemoteMediaFetcher::class );
		$this->pinned_in_flight[] = false !== has_action( 'http_api_curl', array( $fetcher, 'pin_connection' ) );
		$handle                   = curl_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- a real handle for the callback.
		do_action_ref_array( 'http_api_curl', array( &$handle, $args, (string) $url ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, as WordPress fires it.

		$answer = $this->answers[ (string) $url ] ?? self::reply( 404, '' );
		if ( $answer instanceof WP_Error ) {
			return $answer;
		}

		if ( ! empty( $args['stream'] ) && is_string( $args['filename'] ?? null ) ) {
			$body = (string) $answer['body'];
			if ( isset( $args['limit_response_size'] ) ) {
				$body = substr( $body, 0, (int) $args['limit_response_size'] );
			}
			file_put_contents( $args['filename'], $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the mock streams like WordPress.
			$answer['body']     = '';
			$answer['filename'] = $args['filename'];
		}

		return $answer;
	}

	/**
	 * A response array.
	 *
	 * @param int                   $code    Status.
	 * @param string                $body    Body.
	 * @param array<string, string> $headers Headers.
	 * @return array<string, mixed>
	 */
	private static function reply( int $code, string $body, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * PNG bytes of a given size.
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 */
	private static function png( int $width, int $height ): string {
		$image = imagecreatetruecolor( $width, $height );
		imagefilledrectangle( $image, 0, 0, (int) ( $width / 2 ), $height, (int) imagecolorallocate( $image, 200, 40, 40 ) );
		ob_start();
		imagepng( $image );
		return (string) ob_get_clean();
	}

	/**
	 * Files in the temporary folder, without the deny files.
	 *
	 * @return list<string>
	 */
	private static function temp_files(): array {
		$folder = ( new RemoteMediaStore() )->folder();
		$files  = array();
		foreach ( (array) glob( $folder . '/*' ) as $file ) {
			if ( is_string( $file ) && ! in_array( basename( $file ), array( '.htaccess', 'index.php' ), true ) ) {
				$files[] = basename( $file );
			}
		}
		sort( $files );

		return $files;
	}

	/**
	 * Activity meta of `media.fetched_from_url`, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function fetch_entries(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT meta FROM %i WHERE action = %s ORDER BY id', $wpdb->prefix . 'eorb_activity', RemoteMediaFetcher::ACTIVITY ) );

		return array_map( static fn( $meta ): array => (array) json_decode( (string) $meta, true ), (array) $rows );
	}

	/**
	 * Sign in a user with a role.
	 *
	 * @param string $role Role.
	 */
	private function sign_in( string $role ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );

		return $id;
	}

	public function test_preview_then_add_to_library(): void {
		$user = $this->sign_in( 'editor' );
		$png  = self::png( 1200, 675 );

		$this->answers['https://press.northwind.example/media/lumen-rollout.png?sig=secret-token'] = self::reply( 200, $png, array( 'content-type' => 'image/png' ) );

		$before   = self::temp_files();
		$response = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/media/lumen-rollout.png?sig=secret-token' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();

		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{32}$/', $data['token'] );
		$this->assertSame( 'image/png', $data['mime'] );
		$this->assertSame( 1200, $data['width'] );
		$this->assertSame( 675, $data['height'] );
		$this->assertSame( strlen( $png ), $data['bytes'] );
		$this->assertSame( 'lumen-rollout.png', $data['filename'] );
		$this->assertSame( 'press.northwind.example', $data['host'] );
		$this->assertSame( 'https://press.northwind.example/media/lumen-rollout.png', $data['final_url'], 'No query string.' );
		$this->assertNotNull( $data['expires_at'] );
		$this->assertStringStartsWith( 'data:image/jpeg;base64,', (string) $data['preview_data_url'] );
		$preview = getimagesizefromstring( (string) base64_decode( substr( (string) $data['preview_data_url'], 23 ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reading the preview.
		$this->assertSame( 600, max( (int) $preview[0], (int) $preview[1] ), 'A 600-pixel preview.' );

		// One request, ours (user agent), no redirects followed by WordPress, pinned to the checked address.
		$this->assertCount( 1, $this->requests );
		$args = $this->requests[0]['args'];
		$this->assertSame( ExternalRequests::USER_AGENT, $args['user-agent'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertSame( 10, $args['timeout'] );
		$this->assertTrue( $args['sslverify'] );
		$this->assertTrue( $args['reject_unsafe_urls'], 'wp_safe_remote_get.' );
		$this->assertSame( 'press.northwind.example:443:93.184.216.34', $args['eorb_remote_media']['resolve'] );

		// Nothing in the Library yet; the temporary file is there, with a cleanup job.
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'any',
					'meta_key'    => '_eorb_source_url',
				)
			)
		); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key -- test read.
		$this->assertContains( $data['token'] . '.png', self::temp_files() );
		$jobs = Plugin::instance()->container()->get( JobScheduler::class );
		if ( $jobs->is_ready() ) {
			$this->assertNotEmpty( $jobs->pending( RemoteMediaFetcher::CLEANUP_HOOK, array( 'token' => $data['token'] ) ) );
		}

		// Someone else can't import it.
		$this->sign_in( 'editor' );
		$other = $this->call(
			'POST',
			'/media/from-url/import',
			array(
				'token' => $data['token'],
				'alt'   => 'x',
			)
		);
		$this->assertSame( 404, $other->get_status() );
		$this->assertSame( 'eorb_token_expired', $other->get_data()['code'] );
		wp_set_current_user( $user );

		$no_alt = $this->call( 'POST', '/media/from-url/import', array( 'token' => $data['token'] ) );
		$this->assertSame( 400, $no_alt->get_status() );
		$this->assertSame( 'eorb_featured_alt_required', $no_alt->get_data()['code'] );

		$import = $this->call(
			'POST',
			'/media/from-url/import',
			array(
				'token'   => $data['token'],
				'alt'     => 'The Lumen rollout dashboard',
				'caption' => 'Lumen, 2026',
			)
		);
		$this->assertSame( 201, $import->get_status(), (string) wp_json_encode( $import->get_data() ) );
		$added = $import->get_data();
		$id    = (int) $added['attachment_id'];
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( 'image/png', $added['mime'] );
		$this->assertSame( 1200, $added['width'] );
		$this->assertSame( 'The Lumen rollout dashboard', $added['alt'] );
		$this->assertSame( 'The Lumen rollout dashboard', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'https://press.northwind.example/media/lumen-rollout.png', get_post_meta( $id, '_eorb_source_url', true ) );
		$this->assertSame( 'Lumen, 2026', get_post_field( 'post_excerpt', $id ) );
		$this->assertSame( $user, (int) get_post_field( 'post_author', $id ) );
		$this->assertSame( $before, self::temp_files(), 'The temporary file is gone.' );

		$again = $this->call(
			'POST',
			'/media/from-url/import',
			array(
				'token' => $data['token'],
				'alt'   => 'Again',
			)
		);
		$this->assertSame( 404, $again->get_status() );

		$entries = self::fetch_entries();
		$last    = end( $entries );
		$this->assertSame( 'press.northwind.example', $last['host'] );
		$this->assertSame( 'ok', $last['result'] );
		$this->assertStringNotContainsString( 'secret-token', (string) wp_json_encode( $entries ) );
		$this->assertStringNotContainsString( '/media/lumen-rollout', (string) wp_json_encode( $entries ), 'Only the host is logged.' );

		wp_delete_attachment( $id, true );
	}

	public function test_private_addresses_are_blocked_without_a_request(): void {
		$this->sign_in( 'editor' );
		$before = self::temp_files();

		foreach ( array( 'http://10.0.0.5/a.png', 'http://127.0.0.1/a.png', 'http://localhost/a.png', 'http://169.254.169.254/latest/meta-data/', 'http://[::1]/a.png', 'http://[fd00::1]/a.png', 'http://2130706433/a.png', 'http://0177.0.0.1/a.png', 'https://intranet.northwind.example/a.png' ) as $url ) {
			$response = $this->call( 'POST', '/media/from-url/preview', array( 'url' => $url ) );
			$this->assertSame( 403, $response->get_status(), $url );
			$this->assertSame( 'eorb_url_blocked', $response->get_data()['code'], $url );
			$this->assertSame( 'This address points to a private network, so it can\'t be used.', $response->get_data()['message'] );
		}

		$this->assertSame( array(), $this->requests, 'No request was made.' );
		$this->assertSame( $before, self::temp_files(), 'No temporary file.' );
		$entries = self::fetch_entries();
		$this->assertSame( 'eorb_url_blocked', end( $entries )['result'] );
	}

	/**
	 * Security QA (R290): local-use NAT64 (`64:ff9b:1::/48`, RFC 8215) and IPv4-translated
	 * (SIIT, `::ffff:0:a.b.c.d`) forms reach IPv4 hosts, so they are refused like the others.
	 */
	public function test_local_nat64_and_siit_forms_are_blocked(): void {
		$this->sign_in( 'editor' );
		$this->dns['nat64.northwind.example'] = array( array( '64:ff9b:1::a9fe:a9fe' ) );

		foreach ( array( 'http://[64:ff9b:1::7f00:1]/a.png', 'http://[::ffff:0:127.0.0.1]/a.png', 'http://[::ffff:0:a00:1]/a.png', 'https://nat64.northwind.example/a.png' ) as $url ) {
			$response = $this->call( 'POST', '/media/from-url/preview', array( 'url' => $url ) );
			$this->assertSame( 403, $response->get_status(), $url );
			$this->assertSame( 'eorb_url_blocked', $response->get_data()['code'], $url );
		}

		$this->assertSame( array(), $this->requests, 'No request was made.' );
	}

	/**
	 * Security QA (R290): the pin only exists on the cURL transport, so when WordPress would
	 * pick another one (cURL refused through `use_curl_transport`, so Streams) nothing is fetched.
	 */
	public function test_nothing_is_fetched_when_curl_is_not_the_transport(): void {
		$this->sign_in( 'editor' );
		$this->answers['https://press.northwind.example/a.png'] = self::reply( 200, self::png( 40, 30 ) );
		add_filter( 'use_curl_transport', '__return_false' );

		try {
			$response = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/a.png' ) );
		} finally {
			remove_filter( 'use_curl_transport', '__return_false' );
		}

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'eorb_remote_failed', $response->get_data()['code'] );
		$this->assertSame( array(), $this->requests, 'No unpinned request was made.' );

		$ok = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/a.png' ) );
		$this->assertSame( 200, $ok->get_status(), 'With cURL first the same address works.' );
	}

	public function test_a_redirect_to_a_private_address_is_blocked_and_redirects_are_capped(): void {
		$this->sign_in( 'editor' );

		$this->answers['https://press.northwind.example/a.png'] = self::reply( 302, '', array( 'location' => 'http://192.168.0.10/x.png' ) );
		$blocked = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/a.png' ) );
		$this->assertSame( 403, $blocked->get_status() );
		$this->assertSame( 'eorb_url_blocked', $blocked->get_data()['code'] );
		$this->assertCount( 1, $this->requests, 'The private address was never requested.' );

		$this->requests = array();
		for ( $hop = 1; $hop <= 4; $hop++ ) {
			$this->answers[ 'https://cdn.northwind.example/r' . $hop ] = self::reply( 301, '', array( 'location' => '/r' . ( $hop + 1 ) ) );
		}
		$this->answers['https://cdn.northwind.example/r5'] = self::reply( 200, self::png( 20, 20 ) );

		$capped = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://cdn.northwind.example/r1' ) );
		$this->assertSame( 502, $capped->get_status() );
		$this->assertSame( 'eorb_remote_failed', $capped->get_data()['code'] );
		$this->assertSame( 'That address redirects too many times.', $capped->get_data()['message'] );
		$this->assertSame( array( 'https://cdn.northwind.example/r1', 'https://cdn.northwind.example/r2', 'https://cdn.northwind.example/r3', 'https://cdn.northwind.example/r4' ), array_column( $this->requests, 'url' ), 'Three redirects followed, each checked.' );

		// Three redirects are fine.
		$this->requests = array();
		$ok             = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://cdn.northwind.example/r2' ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( 'https://cdn.northwind.example/r5', $ok->get_data()['final_url'] );
	}

	public function test_dns_rebinding_cannot_change_the_address(): void {
		$this->sign_in( 'editor' );
		$this->dns['press.northwind.example']                   = array( array( '93.184.216.34' ), array( '127.0.0.1' ) );
		$this->answers['https://press.northwind.example/a.png'] = self::reply( 200, self::png( 40, 30 ) );

		$response = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/a.png' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $this->lookups['press.northwind.example'], 'Resolved once, then pinned.' );
		$this->assertSame( 'press.northwind.example:443:93.184.216.34', $this->requests[0]['args']['eorb_remote_media']['resolve'] );

		// The cURL callback that applies the pin (with the protocol and size limits) ran on the handle
		// during the request, and is unhooked after it.
		$fetcher = Plugin::instance()->container()->get( RemoteMediaFetcher::class );
		$this->assertSame( array( true ), $this->pinned_in_flight );
		$this->assertFalse( has_action( 'http_api_curl', array( $fetcher, 'pin_connection' ) ), 'The callback is only hooked during our request.' );
	}

	public function test_too_large_files_are_refused_whatever_the_header_says(): void {
		$this->sign_in( 'editor' );
		add_filter( 'upload_size_limit', static fn() => 100000 );
		$before = self::temp_files();

		$this->answers['https://press.northwind.example/lying.png']  = self::reply( 200, str_repeat( 'a', 140000 ), array( 'content-length' => '900' ) );
		$this->answers['https://press.northwind.example/honest.png'] = self::reply( 200, str_repeat( 'a', 120000 ), array( 'content-length' => '120000' ) );

		foreach ( array( 'lying', 'honest' ) as $name ) {
			$response = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/' . $name . '.png' ) );
			$this->assertSame( 413, $response->get_status(), $name );
			$this->assertSame( 'eorb_remote_too_large', $response->get_data()['code'] );
			$this->assertStringStartsWith( 'This image is bigger than', $response->get_data()['message'] );
		}
		$this->assertSame( 100001, $this->requests[0]['args']['limit_response_size'], 'The download stops one byte past the limit.' );
		$this->assertSame( $before, self::temp_files(), 'Temporary files deleted.' );

		// A filter can lower the limits, never raise them.
		add_filter(
			'eorb_remote_media_args',
			static fn( $args ) => array(
				'timeout'             => 99,
				'limit_response_size' => 500,
				'redirects'           => 9,
			) + (array) $args
		);
		$limits = Plugin::instance()->container()->get( RemoteMediaFetcher::class )->limits( 'https://press.northwind.example/a.png' );
		$this->assertSame(
			array(
				'timeout'             => 10,
				'limit_response_size' => 500,
				'redirects'           => 3,
			),
			$limits
		);
	}

	public function test_the_type_is_read_from_the_bytes(): void {
		$this->sign_in( 'editor' );
		$before = self::temp_files();

		$this->answers['https://press.northwind.example/photo.jpg'] = self::reply( 200, '<!doctype html><html><body>Not an image</body></html>', array( 'content-type' => 'image/jpeg' ) );
		$this->answers['https://press.northwind.example/scan.tif']  = self::reply( 200, "II*\x00\x08\x00\x00\x00" . str_repeat( "\x00", 64 ), array( 'content-type' => 'image/tiff' ) );
		$this->answers['https://press.northwind.example/logo.svg']  = self::reply( 200, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>', array( 'content-type' => 'image/svg+xml' ) );
		$this->answers['https://press.northwind.example/a.png']     = self::reply( 200, '' );

		foreach ( array( 'photo.jpg', 'scan.tif', 'logo.svg', 'a.png' ) as $file ) {
			$response = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/' . $file ) );
			$this->assertSame( 415, $response->get_status(), $file );
			$this->assertSame( 'eorb_remote_type_not_allowed', $response->get_data()['code'] );
			$this->assertSame( 'This link isn\'t an image you can add here. Use JPEG, PNG, WebP or AVIF.', $response->get_data()['message'] );
		}
		$this->assertSame( $before, self::temp_files(), 'Temporary files deleted.' );

		// A PNG served as text with a .jpg name is still a PNG.
		$this->answers['https://press.northwind.example/really.jpg'] = self::reply( 200, self::png( 30, 20 ), array( 'content-type' => 'text/plain' ) );
		$png = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/really.jpg' ) );
		$this->assertSame( 200, $png->get_status() );
		$this->assertSame( 'image/png', $png->get_data()['mime'] );
		$this->assertSame( 'really.png', $png->get_data()['filename'] );
		( new RemoteMediaStore() )->forget( $png->get_data()['token'] );
	}

	public function test_bad_addresses_and_timeouts(): void {
		$this->sign_in( 'editor' );

		foreach ( array( 'file:///etc/passwd', 'ftp://x/a.png', 'gopher://x', 'https://user:pass@press.northwind.example/a.png', 'https://press.northwind.example:8443/a.png', 'not a url', 'https://' . str_repeat( 'a', 2050 ) . '.example/' ) as $url ) {
			$response = $this->call( 'POST', '/media/from-url/preview', array( 'url' => $url ) );
			$this->assertSame( 400, $response->get_status(), $url );
			$this->assertSame( 'eorb_url_invalid', $response->get_data()['code'], $url );
		}
		$missing = $this->call( 'POST', '/media/from-url/preview', array() );
		$this->assertSame( 400, $missing->get_status() );
		$this->assertSame( array(), $this->requests );

		$this->answers['https://press.northwind.example/silent.png'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received' );
		$timeout = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/silent.png' ) );
		$this->assertSame( 504, $timeout->get_status() );
		$this->assertSame( 'eorb_remote_timeout', $timeout->get_data()['code'] );
		$this->assertSame( 'The site didn\'t answer in time.', $timeout->get_data()['message'] );

		$this->answers['https://press.northwind.example/gone.png'] = self::reply( 404, 'Not found' );
		$gone = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/gone.png' ) );
		$this->assertSame( 502, $gone->get_status() );
		$this->assertSame( 'eorb_remote_failed', $gone->get_data()['code'] );
	}

	public function test_cleanup_permissions_rate_limit_and_the_switch(): void {
		// Not imported within 15 minutes: the job deletes the file and the transient.
		$user = $this->sign_in( 'editor' );
		$this->answers['https://press.northwind.example/a.png'] = self::reply( 200, self::png( 40, 30 ) );
		$token = (string) $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/a.png' ) )->get_data()['token'];
		$this->assertNotFalse( get_transient( RemoteMediaStore::TRANSIENT_PREFIX . $token ) );
		$this->assertNotFalse( has_action( RemoteMediaFetcher::CLEANUP_HOOK ) );

		do_action( 'eorb_remote_media_cleanup', array( 'token' => $token ) );
		$this->assertFalse( get_transient( RemoteMediaStore::TRANSIENT_PREFIX . $token ) );
		$this->assertNotContains( $token . '.png', self::temp_files() );
		$expired = $this->call(
			'POST',
			'/media/from-url/import',
			array(
				'token' => $token,
				'alt'   => 'x',
			)
		);
		$this->assertSame( 404, $expired->get_status() );
		$this->assertSame( 'eorb_token_expired', $expired->get_data()['code'] );
		do_action( 'eorb_remote_media_cleanup', array( 'token' => $token ) );

		// The daily sweep deletes leftovers older than an hour, never the deny files.
		$store  = new RemoteMediaStore();
		$folder = $store->folder();
		file_put_contents( $folder . '/oldleftover.part', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test file.
		touch( $folder . '/oldleftover.part', time() - 2 * HOUR_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- test file age.
		Plugin::instance()->container()->get( RemoteMediaFetcher::class )->sweep();
		$this->assertFileDoesNotExist( $folder . '/oldleftover.part' );
		$this->assertFileExists( $folder . '/.htaccess' );
		$this->assertFileExists( $folder . '/index.php' );
		$this->assertNotFalse( has_action( 'eorb_cleanup' ) );

		// No upload_files (a contributor) or signed out.
		$this->sign_in( 'contributor' );
		$this->assertSame( 403, $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/a.png' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/media/from-url/import', array( 'token' => $token ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/a.png' ) )->get_status() );

		// 20 fetches per user per 10 minutes; the 21st is refused before anything is checked.
		wp_set_current_user( $user );
		$this->requests = array();
		for ( $i = 2; $i <= 20; $i++ ) {
			$this->assertSame( 403, $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'http://10.0.0.5/a.png' ) )->get_status() );
		}
		$limited = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/a.png' ) );
		$this->assertSame( 429, $limited->get_status() );
		$this->assertSame( 'eorb_rate_limited', $limited->get_data()['code'] );
		$this->assertSame( array(), $this->requests );
		$this->sign_in( 'editor' );
		$this->assertSame( 200, $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/a.png' ) )->get_status(), 'Another user has their own limit.' );
		$this->requests = array();

		// EORB_DISABLE_EXTERNAL_REQUESTS turns the route off.
		$this->disabled = true;
		$this->fresh_services();
		$this->sign_in( 'editor' );
		$off = $this->call( 'POST', '/media/from-url/preview', array( 'url' => 'https://press.northwind.example/a.png' ) );
		$this->assertSame( 403, $off->get_status() );
		$this->assertSame( 'eorb_external_requests_disabled', $off->get_data()['code'] );
		$this->assertSame( 'Adding images from a link is turned off on this site.', $off->get_data()['message'] );
		$this->assertSame( array(), $this->requests );
	}
}
