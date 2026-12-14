<?php
/**
 * How requests match redirects on the front end (EO-CORE-022).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Redirects;

use EditorialOrbit\Core\Redirects\RedirectMatcher;
use EditorialOrbit\Core\Redirects\RedirectsRepository;
use EditorialOrbit\Core\Redirects\RedirectsSchema;
use EditorialOrbit\Core\Redirects\RedirectsSettings;

/**
 * Exact paths, the two switches, the four status codes, hits, and where it never runs.
 */
final class MatchingTest extends RedirectsTestCase {

	/**
	 * Exact query by default; "ignore the query string" passes it on; slashes and case.
	 *
	 * @covers TC-CORE-022g
	 */
	public function test_query_and_slash_switches(): void {
		$this->service()->create(
			array(
				'source'       => '/Campaign?ref=print',
				'target_url'   => '/print-offer/',
				'ignore_slash' => true,
			),
			1
		);
		$this->service()->create(
			array(
				'source'       => '/sale/',
				'target_url'   => '/offers/',
				'ignore_query' => true,
				'ignore_slash' => false,
			),
			1
		);

		$this->assertSame( array( 301, $this->url( '/print-offer/' ) ), $this->follow( '/campaign/?ref=print' ) );
		$this->assertNull( $this->follow( '/campaign/' ), 'The query is part of the source.' );
		$this->assertNull( $this->follow( '/campaign?ref=web' ) );

		$this->assertSame( array( 301, $this->url( '/offers/?utm_source=mail' ) ), $this->follow( '/sale/?utm_source=mail' ) );
		$this->assertNull( $this->follow( '/sale' ), 'Slashes matter when the switch is off.' );
	}

	/**
	 * The most exact redirect wins when two could match.
	 *
	 * @covers TC-CORE-022g
	 */
	public function test_most_exact_match_wins(): void {
		$this->service()->create(
			array(
				'source'       => '/news',
				'target_url'   => '/blog/',
				'ignore_query' => true,
			),
			1
		);
		$this->service()->create(
			array(
				'source'     => '/news?page=2',
				'target_url' => '/blog/page/2/',
			),
			1
		);

		$this->assertSame( array( 301, $this->url( '/blog/page/2/' ) ), $this->follow( '/news/?page=2' ) );
		$this->assertSame( array( 301, $this->url( '/blog/?page=3' ) ), $this->follow( '/news?page=3' ) );
	}

	/**
	 * 302 and 307 keep their codes; 410 has no location; a switched-off redirect is skipped.
	 *
	 * @covers TC-CORE-022g
	 */
	public function test_status_codes_and_switch(): void {
		$this->service()->create(
			array(
				'source'      => '/for-now/',
				'target_url'  => '/here/',
				'status_code' => 302,
			),
			1
		);
		$this->service()->create(
			array(
				'source'      => '/form/',
				'target_url'  => '/new-form/',
				'status_code' => 307,
			),
			1
		);
		$this->service()->create(
			array(
				'source'      => '/retired/',
				'status_code' => 410,
			),
			1
		);
		$off = $this->service()->create(
			array(
				'source'     => '/off/',
				'target_url' => '/on/',
				'enabled'    => false,
			),
			1
		);

		$this->assertSame( array( 302, $this->url( '/here/' ) ), $this->follow( '/for-now/' ) );
		$this->assertSame( array( 307, $this->url( '/new-form/' ) ), $this->follow( '/form/' ) );
		$this->assertSame( array( 410, null ), $this->follow( '/retired/' ) );
		$this->assertNull( $this->follow( '/off/' ) );

		$this->service()->set_enabled( array( $off['id'] ), true );
		$this->assertSame( array( 301, $this->url( '/on/' ) ), $this->follow( '/off/' ), 'Switching on drops the cached lookup.' );
	}

	/**
	 * Following a redirect counts a hit and the time.
	 *
	 * @covers TC-CORE-022i
	 */
	public function test_hits_are_counted(): void {
		$row = $this->service()->create(
			array(
				'source'     => '/count-me/',
				'target_url' => '/counted/',
			),
			1
		);
		$this->go_to( '/count-me/' );
		$_SERVER['REQUEST_URI']    = '/count-me/';
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$sent = null;
		add_filter(
			'wp_redirect',
			static function ( $location, $status ) use ( &$sent ) {
				$sent = array( $status, $location );
				return false; // Stop before headers and exit.
			},
			10,
			2
		);
		$this->matcher()->handle();

		$this->assertSame( array( 301, $this->url( '/counted/' ) ), $sent );
		$after = $this->service()->repository()->find( $row['id'] );
		$this->assertSame( 1, $after['hits'] );
		$this->assertNotNull( $after['last_hit_at'] );
	}

	/**
	 * Never in wp-admin, REST or for posts; nothing at all when no redirect is on, and no
	 * query in that case.
	 *
	 * @covers TC-CORE-022o
	 */
	public function test_never_runs_where_it_must_not(): void {
		$this->assertNull( $this->follow( '/anything/' ) );
		$this->assertFalse( RedirectsRepository::any_enabled() );

		global $wpdb;
		$before = $wpdb->num_queries;
		$this->matcher()->match( '/anything/' );
		$this->assertSame( $before, $wpdb->num_queries, 'No query while no redirect is on.' );

		$this->service()->create(
			array(
				'source'     => '/somewhere/',
				'target_url' => '/else/',
			),
			1
		);
		$this->assertNull( $this->follow( '/wp-admin/' ) );
		$this->assertNull( $this->follow( '/wp-json/wp/v2/posts' ) );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertFalse( RedirectMatcher::should_run() );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		set_current_screen( 'dashboard' );
		$this->assertFalse( RedirectMatcher::should_run() );
		set_current_screen( 'front' );
		unset( $GLOBALS['current_screen'] );
	}

	/**
	 * A migration run (a new site of a network, an upgrade) brings the table up to date, so
	 * a site never waits for an administrator's visit to have it.
	 *
	 * @covers TC-CORE-022o
	 */
	public function test_a_migration_run_installs_the_table(): void {
		delete_option( RedirectsSchema::VERSION_OPTION );
		$this->assertFalse( RedirectsSchema::is_current() );

		do_action( 'eorb_db_migrated', 3, 4 );

		$this->assertTrue( RedirectsSchema::is_current() );
		$this->assertTrue( ( new RedirectsSchema() )->exists() );
	}

	/**
	 * Another host is followed only while it is on the allowed list.
	 *
	 * @covers TC-CORE-022h
	 */
	public function test_other_hosts_only_when_allowed(): void {
		update_option( RedirectsSettings::OPTION, array( 'allowed_hosts' => array( 'shop.example.com' ) ) );
		$this->service()->create(
			array(
				'source'     => '/shop/',
				'target_url' => 'https://shop.example.com/new',
			),
			1
		);
		$this->assertSame( array( 301, 'https://shop.example.com/new' ), $this->follow( '/shop/' ) );

		update_option( RedirectsSettings::OPTION, array( 'allowed_hosts' => array() ) );
		$this->assertNull( $this->follow( '/shop/' ), 'A host taken off the list is no longer followed.' );
	}
}
