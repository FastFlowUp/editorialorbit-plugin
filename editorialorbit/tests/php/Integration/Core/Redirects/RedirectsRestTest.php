<?php
/**
 * The `/redirects` routes (rest-api.md §2c, EO-CORE-022).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Redirects;

use EditorialOrbit\Core\Redirects\RedirectsRepository;
use EditorialOrbit\Core\Settings\SettingsRegistry;

/**
 * Manual redirects: rules, permissions, list, bulk, CSV.
 */
final class RedirectsRestTest extends RedirectsTestCase {

	/**
	 * Add, read, change and delete a redirect; the Activity log records each.
	 *
	 * @covers TC-CORE-022f
	 */
	public function test_crud(): void {
		$post    = $this->published( 'target-post' );
		$created = $this->call(
			'POST',
			'/redirects',
			array(
				'source'         => $this->url( '/Old-Page/' ),
				'target_type'    => 'post',
				'target_post_id' => $post,
				'status_code'    => 302,
				'note'           => 'Spring campaign',
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$data = $created->get_data();
		$this->assertSame( '/Old-Page/', $data['source'] );
		$this->assertSame( $this->url( '/target-post/' ), $data['target']['url'] );
		$this->assertSame( 'Target post', $data['target']['title'] );
		$this->assertSame( 302, $data['status_code'] );
		$this->assertTrue( $data['enabled'] );
		$this->assertSame( 'manual', $data['origin'] );

		$id = $data['id'];
		$this->assertSame( 200, $this->call( 'GET', '/redirects/' . $id )->get_status() );

		$patched = $this->call(
			'PATCH',
			'/redirects/' . $id,
			array(
				'target_url' => '/elsewhere/',
				'enabled'    => false,
			)
		);
		$this->assertSame( 200, $patched->get_status() );
		$this->assertSame( 'url', $patched->get_data()['target']['type'] );
		$this->assertSame( '/elsewhere/', $patched->get_data()['target']['path'] );
		$this->assertFalse( $patched->get_data()['enabled'] );

		$this->assertSame( 200, $this->call( 'DELETE', '/redirects/' . $id )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/redirects/' . $id )->get_status() );

		global $wpdb;
		$actions = $wpdb->get_col( $wpdb->prepare( "SELECT action FROM {$wpdb->prefix}eorb_activity WHERE object_type = %s AND object_id = %d ORDER BY id", 'redirect', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertSame( array( 'redirect.created', 'redirect.updated', 'redirect.deleted' ), $actions );
	}

	/**
	 * Sources that can't redirect, duplicates, unknown types and missing targets.
	 *
	 * @covers TC-CORE-022f
	 */
	public function test_invalid_input_is_refused(): void {
		foreach ( array( '/wp-admin/', '/wp-login.php', '/wp-json/wp/v2/posts', '/', 'https://other.example.com/page/' ) as $source ) {
			$response = $this->call(
				'POST',
				'/redirects',
				array(
					'source'     => $source,
					'target_url' => '/x/',
				)
			);
			$this->assertSame( 400, $response->get_status(), $source );
			$this->assertArrayHasKey( 'source', $response->get_data()['data']['params'], $source );
		}

		$bad_type = $this->call(
			'POST',
			'/redirects',
			array(
				'source'      => '/a/',
				'target_url'  => '/b/',
				'status_code' => 308,
			)
		);
		$this->assertSame( 400, $bad_type->get_status() );

		$no_target = $this->call( 'POST', '/redirects', array( 'source' => '/a/' ) );
		$this->assertSame( 400, $no_target->get_status() );
		$this->assertArrayHasKey( 'target_url', $no_target->get_data()['data']['params'] );

		$draft    = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$to_draft = $this->call(
			'POST',
			'/redirects',
			array(
				'source'         => '/a/',
				'target_type'    => 'post',
				'target_post_id' => $draft,
			)
		);
		$this->assertSame( 400, $to_draft->get_status() );

		$this->assertSame(
			201,
			$this->call(
				'POST',
				'/redirects',
				array(
					'source'     => '/dup/',
					'target_url' => '/one/',
				)
			)->get_status()
		);
		$duplicate = $this->call(
			'POST',
			'/redirects',
			array(
				'source'     => '/DUP',
				'target_url' => '/two/',
			)
		);
		$this->assertSame( 409, $duplicate->get_status() );
		$this->assertSame( 'eorb_redirect_exists', $duplicate->get_data()['code'] );

		$this->assertSame( 201, $this->call( 'POST', '/redirects', array( 'source' => '/gone/', 'status_code' => 410 ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short test input.
	}

	/**
	 * Another host needs the allowed list; only administrators change it.
	 *
	 * @covers TC-CORE-022h
	 */
	public function test_allowed_hosts(): void {
		$refused = $this->call(
			'POST',
			'/redirects',
			array(
				'source'     => '/out/',
				'target_url' => 'https://partner.example.com/page',
			)
		);
		$this->assertSame( 400, $refused->get_status() );

		wp_set_current_user( $this->people['editor'] );
		$editor = $this->call( 'PUT', '/redirects/settings', array( 'allowed_hosts' => array( 'partner.example.com' ) ) );
		$this->assertSame( 403, $editor->get_status() );
		$this->assertSame( 200, $this->call( 'PUT', '/redirects/settings', array( 'auto_redirects' => false ) )->get_status(), 'Editors may switch automatic redirects.' );

		wp_set_current_user( $this->people['administrator'] );
		$bad = $this->call( 'PUT', '/redirects/settings', array( 'allowed_hosts' => array( 'not a host' ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$saved = $this->call( 'PUT', '/redirects/settings', array( 'allowed_hosts' => array( 'https://Partner.Example.com/x', 'partner.example.com' ) ) );
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( array( 'partner.example.com' ), $saved->get_data()['settings']['allowed_hosts'] );
		$this->assertFalse( $saved->get_data()['settings']['auto_redirects'] );

		$this->assertSame(
			201,
			$this->call(
				'POST',
				'/redirects',
				array(
					'source'     => '/out/',
					'target_url' => 'https://partner.example.com/page',
				)
			)->get_status()
		);
	}

	/**
	 * Administrators and Editors manage redirects; Authors and visitors can't; Editors reach
	 * Settings through the Redirects section only.
	 *
	 * @covers TC-CORE-022m
	 */
	public function test_capability(): void {
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'eorb_manage_redirects' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'eorb_manage_redirects' ) );
		$this->assertFalse( get_role( 'author' )->has_cap( 'eorb_manage_redirects' ) );

		wp_set_current_user( $this->people['author'] );
		$this->assertSame( 403, $this->call( 'GET', '/redirects' )->get_status() );
		$this->assertFalse( current_user_can( SettingsRegistry::OPEN_CAPABILITY ) );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/redirects' )->get_status() );

		wp_set_current_user( $this->people['editor'] );
		$this->assertSame( 200, $this->call( 'GET', '/redirects' )->get_status() );
		$this->assertTrue( current_user_can( SettingsRegistry::OPEN_CAPABILITY ) );
		$this->assertFalse( current_user_can( 'eorb_manage_settings' ) );

		$registry = \EditorialOrbit\Plugin::instance()->container()->get( SettingsRegistry::class );
		$this->assertSame( array( 'redirects' ), array_keys( $registry->visible_tabs( $this->people['editor'] ) ) );
		$this->assertArrayHasKey( 'redirects', $registry->visible_tabs( $this->people['administrator'] ) );
		$this->assertSame( 'publishing', $registry->tabs()['redirects']['group'] );

		foreach ( rest_get_server()->get_routes( 'editorialorbit/v1' ) as $route => $handlers ) {
			if ( ! str_starts_with( $route, '/editorialorbit/v1/redirects' ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				$this->assertNotEmpty( $handler['permission_callback'], $route );
			}
		}
	}

	/**
	 * Search, filters, sort, paging headers and the bulk actions.
	 *
	 * @covers TC-CORE-022j
	 */
	public function test_list_and_bulk(): void {
		$ids = array();
		foreach ( array( 'alpha', 'beta', 'gamma' ) as $slug ) {
			$ids[ $slug ] = $this->call(
				'POST',
				'/redirects',
				array(
					'source'      => '/' . $slug . '/',
					'target_url'  => '/new-' . $slug . '/',
					'status_code' => 'gamma' === $slug ? 302 : 301,
					'note'        => 'beta' === $slug ? 'From the print ad' : '',
				)
			)->get_data()['id'];
		}

		$all = $this->call( 'GET', '/redirects', array( 'per_page' => 2 ) );
		$this->assertCount( 2, $all->get_data() );
		$this->assertSame( '3', (string) $all->get_headers()['X-WP-Total'] );
		$this->assertSame( '2', (string) $all->get_headers()['X-WP-TotalPages'] );

		$this->assertSame( array( '/beta/' ), array_column( $this->call( 'GET', '/redirects', array( 'search' => 'print ad' ) )->get_data(), 'source' ) );
		$this->assertSame( array( '/gamma/' ), array_column( $this->call( 'GET', '/redirects', array( 'type' => '302' ) )->get_data(), 'source' ) );
		$this->assertSame( array( '/alpha/', '/beta/', '/gamma/' ), array_column( $this->call( 'GET', '/redirects', array( 'orderby' => 'source', 'order' => 'asc' ) )->get_data(), 'source' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short test input.

		$off = $this->call(
			'POST',
			'/redirects/bulk',
			array(
				'ids'    => array( $ids['alpha'], $ids['beta'] ),
				'action' => 'disable',
			)
		);
		$this->assertSame( 2, $off->get_data()['changed'] );
		$this->assertSame( array( '/gamma/' ), array_column( $this->call( 'GET', '/redirects', array( 'status' => 'enabled' ) )->get_data(), 'source' ) );
		$this->assertCount( 2, $this->call( 'GET', '/redirects', array( 'status' => 'disabled' ) )->get_data() );

		$this->assertSame(
			1,
			$this->call(
				'POST',
				'/redirects/bulk',
				array(
					'ids'    => array( $ids['alpha'] ),
					'action' => 'enable',
				)
			)->get_data()['changed']
		);
		$this->assertSame(
			2,
			$this->call(
				'POST',
				'/redirects/bulk',
				array(
					'ids'    => array( $ids['alpha'], $ids['gamma'] ),
					'action' => 'delete',
				)
			)->get_data()['changed']
		);
		$overview = $this->call( 'GET', '/redirects/overview' )->get_data();
		$this->assertSame( 1, $overview['counts']['all'] );
		$this->assertSame( 0, $overview['counts']['enabled'] );
	}

	/**
	 * A large import refreshes the switched-on state once, not per row, and the state is
	 * right afterwards (the front end reads it before any redirect query).
	 *
	 * @covers TC-CORE-022k
	 */
	public function test_import_refreshes_the_state_once(): void {
		$csv = "source,target,type,enabled\n";
		for ( $i = 1; $i <= 40; $i++ ) {
			$csv .= "/bulk-old-{$i}/,/bulk-new-{$i}/,301," . ( $i <= 30 ? 'yes' : 'no' ) . "\n";
		}

		$updates = 0;
		$count   = static function ( $value, $old_value, $option ) use ( &$updates ) {
			if ( RedirectsRepository::STATE_OPTION === $option ) {
				++$updates;
			}
			return $value;
		};
		add_filter( 'pre_update_option', $count, 10, 3 );
		$report = $this->call(
			'POST',
			'/redirects/import',
			array(
				'csv'     => $csv,
				'dry_run' => false,
			)
		)->get_data();
		remove_filter( 'pre_update_option', $count, 10 );

		$this->assertSame( 40, $report['added'] );
		$this->assertLessThanOrEqual( 1, $updates, 'The state is written once for the whole import.' );
		$this->assertSame( array( 'enabled' => 30 ), get_option( RedirectsRepository::STATE_OPTION ) );
		$this->assertSame( array( 301, $this->url( '/bulk-new-7/' ) ), $this->follow( '/bulk-old-7/' ) );
		$this->assertNull( $this->follow( '/bulk-old-35/' ) );
	}

	/**
	 * Export, then a dry run that changes nothing and lists problems, then the import.
	 *
	 * @covers TC-CORE-022k
	 */
	public function test_csv_export_and_import(): void {
		$post = $this->published( 'csv-target' );
		$this->call(
			'POST',
			'/redirects',
			array(
				'source'         => '/exported/',
				'target_type'    => 'post',
				'target_post_id' => $post,
				'note'           => '=HYPERLINK("x")',
			)
		);
		$export = $this->call( 'GET', '/redirects/export' )->get_data();
		$this->assertMatchesRegularExpression( '/^redirects-\d{4}-\d{2}-\d{2}\.csv$/', $export['file_name'] );
		$lines = array_values( array_filter( explode( "\n", $export['csv'] ) ) );
		$this->assertSame( 'source,target,type,enabled,ignore_query,ignore_slash,note,target_post_id,hits,last_hit_at,origin', $lines[0] );
		$this->assertStringContainsString( '/exported/,' . $this->url( '/csv-target/' ) . ',301,yes,no,yes,', $lines[1] );
		$this->assertStringContainsString( "'=HYPERLINK", $lines[1], 'Formulas are defused.' );

		$csv = "source,target,type,note\n"
			. "/one/,/uno/,301,first\n"
			. "/exported/,/changed/,302,\n"
			. "/wp-admin/,/x/,301,\n"
			. "/two/,https://not-allowed.example.com/,301,\n"
			. "/three/,/tres/,999,\n"
			. "\"/four/\",\"/cuatro/\",,\"a, b\"\n";

		$dry = $this->call(
			'POST',
			'/redirects/import',
			array(
				'csv'     => $csv,
				'dry_run' => true,
			)
		);
		$this->assertSame( 200, $dry->get_status() );
		$report = $dry->get_data();
		$this->assertTrue( $report['dry_run'] );
		$this->assertSame( 2, $report['added'] );
		$this->assertSame( 1, $report['updated'] );
		$this->assertSame( 3, $report['skipped'] );
		$this->assertSame( array( 4, 5, 6 ), array_column( $report['errors'], 'row' ) );
		$this->assertCount( 1, $this->rows(), 'A dry run changes nothing.' );

		$real = $this->call(
			'POST',
			'/redirects/import',
			array(
				'csv'     => $csv,
				'dry_run' => false,
			)
		)->get_data();
		$this->assertSame( 2, $real['added'] );
		$this->assertSame( 1, $real['updated'] );
		$this->assertCount( 3, $this->rows() );
		$this->assertSame( array( 302, $this->url( '/changed/' ) ), $this->follow( '/exported/' ) );
		$this->assertSame( 'a, b', $this->service()->match_row( '/four/' )['note'] );

		$no_source = $this->call(
			'POST',
			'/redirects/import',
			array(
				'csv'     => "from_url,to_url\n/a/,/b/\n",
				'dry_run' => true,
			)
		);
		$this->assertSame( 400, $no_source->get_status() );
		$this->assertSame( 'eorb_csv_invalid', $no_source->get_data()['code'] );
	}
}
