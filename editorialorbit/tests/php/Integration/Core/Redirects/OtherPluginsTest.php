<?php
/**
 * Other redirect plugins: the notice and the imports (EO-CORE-022).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Redirects;

/**
 * The Redirection and Rank Math tables are made here with the columns those plugins use.
 */
final class OtherPluginsTest extends RedirectsTestCase {

	/**
	 * Set up their tables (temporary, inside the test).
	 */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- fixtures for another plugin's tables.
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}redirection_items (id int(11) unsigned NOT NULL AUTO_INCREMENT, url mediumtext NOT NULL, match_url varchar(2000) NULL, match_data text NULL, regex int(11) unsigned NOT NULL DEFAULT 0, position int(11) unsigned NOT NULL DEFAULT 0, last_count int(10) unsigned NOT NULL DEFAULT 0, last_access datetime NULL, group_id int(11) NOT NULL DEFAULT 0, status varchar(10) NOT NULL DEFAULT 'enabled', action_type varchar(20) NOT NULL, action_code int(11) unsigned NOT NULL, action_data mediumtext NULL, match_type varchar(20) NOT NULL, title text NULL, PRIMARY KEY (id))" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}rank_math_redirections (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, sources text NOT NULL, url_to text NOT NULL, header_code smallint(4) unsigned NOT NULL, hits bigint(20) unsigned NOT NULL DEFAULT 0, status varchar(25) NOT NULL DEFAULT 'active', created datetime NULL, updated datetime NULL, last_accessed datetime NULL, PRIMARY KEY (id))" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:enable
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}redirection_items" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixture.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}rank_math_redirections" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixture.
		parent::tear_down();
	}

	/**
	 * The overview names both; plain redirects come across, the rest are listed with a reason.
	 *
	 * @covers TC-CORE-022n
	 */
	public function test_import_from_redirection_and_rank_math(): void {
		global $wpdb;
		$items = $wpdb->prefix . 'redirection_items';
		$rows  = array(
			array( '/from-redirection/', '/to-redirection/', 0, 'url', 301, 'url', 'enabled', '{"source":{"flag_query":"ignore","flag_trailing":true}}' ),
			array( '/temp/', '/later/', 0, 'url', 307, 'url', 'disabled', '' ),
			array( '/gone-page/', '', 0, 'error', 410, 'url', 'enabled', '' ),
			array( '^/pattern/(.*)', '/x/$1', 1, 'url', 301, 'url', 'enabled', '' ),
			array( '/secret/', '/login/', 0, 'url', 301, 'login', 'enabled', '' ),
		);
		foreach ( $rows as $row ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixture.
				$items,
				array(
					'url'         => $row[0],
					'action_data' => $row[1],
					'regex'       => $row[2],
					'action_type' => $row[3],
					'action_code' => $row[4],
					'match_type'  => $row[5],
					'status'      => $row[6],
					'match_data'  => $row[7],
					'title'       => 'From Redirection',
				)
			);
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixture.
			$wpdb->prefix . 'rank_math_redirections',
			array(
				'sources'     => maybe_serialize(
					array(
						array(
							'pattern'    => 'rank-old',
							'comparison' => 'exact',
						),
						array(
							'pattern'    => 'rank-',
							'comparison' => 'start',
						),
					)
				),
				'url_to'      => '/rank-new/',
				'header_code' => 302,
				'status'      => 'active',
			)
		);

		$others = $this->call( 'GET', '/redirects/overview' )->get_data()['other_plugins'];
		$this->assertSame( array( 'redirection', 'rank_math' ), array_column( $others, 'key' ) );
		$this->assertSame( array( 5, 1 ), array_column( $others, 'count' ) );

		$dry = $this->call( 'POST', '/redirects/import/redirection', array( 'dry_run' => true ) )->get_data();
		$this->assertSame( 3, $dry['added'] );
		$this->assertSame( 2, $dry['skipped'] );
		$this->assertSame( array(), $this->rows() );

		$this->call( 'POST', '/redirects/import/redirection', array( 'dry_run' => false ) );
		$this->call( 'POST', '/redirects/import/rank_math', array( 'dry_run' => false ) );

		$this->assertSame( array( 301, $this->url( '/to-redirection/?a=1' ) ), $this->follow( '/from-redirection?a=1' ) );
		$this->assertNull( $this->follow( '/temp/' ), 'Switched off there, switched off here.' );
		$this->assertSame( 307, $this->service()->match_row( '/temp/', false )['status_code'] );
		$this->assertSame( array( 410, null ), $this->follow( '/gone-page/' ) );
		$this->assertSame( array( 302, $this->url( '/rank-new/' ) ), $this->follow( '/rank-old/' ) );
		$this->assertSame( 'redirection', $this->service()->match_row( '/gone-page/' )['origin'] );
		$this->assertCount( 4, $this->rows() );

		$again = $this->call( 'POST', '/redirects/import/redirection', array( 'dry_run' => false ) )->get_data();
		$this->assertSame( 0, $again['added'], 'Importing again updates, never doubles.' );
		$this->assertSame( 3, $again['updated'] );
	}
}
