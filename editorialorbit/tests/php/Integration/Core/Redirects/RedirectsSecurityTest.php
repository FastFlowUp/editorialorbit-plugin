<?php
/**
 * M9 security review: redirects can't send people off the site, smuggle headers or reach
 * WordPress's own addresses (EO-CORE-022).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Redirects;

use EditorialOrbit\Core\Redirects\OtherPlugins;
use EditorialOrbit\Core\Redirects\RedirectsCsv;
use EditorialOrbit\Core\Rest\RestError;

/**
 * Open redirects, header injection, reserved sources, formula cells and imports.
 *
 * @group security
 * @covers TC-CORE-022f
 * @covers TC-CORE-022h
 * @covers TC-CORE-022k
 * @covers TC-CORE-022n
 */
final class RedirectsSecurityTest extends RedirectsTestCase {

	/**
	 * Targets that would leave the site, run script or break the header line are refused;
	 * look-alikes that parsers read as this site stay on this site.
	 */
	public function test_targets_never_leave_the_site_or_break_the_header(): void {
		$refused = array(
			'//evil.example/x',
			'https://evil.example/',
			'https://' . wp_parse_url( home_url(), PHP_URL_HOST ) . '@evil.example/',
			'https://' . wp_parse_url( home_url(), PHP_URL_HOST ) . '.evil.example/',
			'javascript:alert(1)',
			'JaVaScRiPt:alert(1)',
			'data:text/html,<script>alert(1)</script>',
			'http:evil.example',
			"/a\r\nSet-Cookie: eorb=1",
			"/a\nLocation: https://evil.example/",
			"/a\x00b",
			"/a\tb",
			'https://evil.example\\@' . wp_parse_url( home_url(), PHP_URL_HOST ) . ':1/',
		);
		foreach ( $refused as $index => $target ) {
			try {
				$this->service()->prepare(
					array(
						'source'     => '/sec-' . $index . '/',
						'target_url' => $target,
					),
					null
				);
				$this->fail( 'Accepted ' . wp_json_encode( $target ) );
			} catch ( RestError $error ) {
				$this->assertSame( 'rest_invalid_param', $error->error_code(), (string) wp_json_encode( $target ) );
			}
		}

		// Backslash and encoded-slash look-alikes stay on this site's host.
		foreach ( array( '/\\evil.example', '/%2F%2Fevil.example' ) as $index => $target ) {
			$this->service()->create(
				array(
					'source'     => '/look-alike-' . $index . '/',
					'target_url' => $target,
				),
				get_current_user_id()
			);
			$followed = $this->follow( '/look-alike-' . $index . '/' );
			$this->assertNotNull( $followed, $target );
			$this->assertSame( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( (string) $followed[1], PHP_URL_HOST ), $target );
			$this->assertStringStartsWith( untrailingslashit( home_url() ) . '/', (string) $followed[1], $target );
		}
	}

	/**
	 * Sources with line breaks are refused; WordPress's own addresses can't be a source, in any
	 * spelling.
	 */
	public function test_sources_never_cover_wordpress_addresses(): void {
		foreach ( array( '/wp-admin/', '/WP-Admin/options.php', '/%77p-admin/', '//wp-admin/', '/wp-login.php', '/wp-json/wp/v2/users', '/xmlrpc.php', "/old\r\nX: y" ) as $source ) {
			$response = $this->call(
				'POST',
				'/redirects',
				array(
					'source'     => $source,
					'target_url' => '/somewhere/',
				)
			);
			$this->assertSame( 400, $response->get_status(), $source );
		}
		$this->assertSame( array(), $this->rows() );
	}

	/**
	 * Exported cells that start like a formula (also a tab or a carriage return) get an apostrophe.
	 */
	public function test_export_defuses_formulas(): void {
		foreach ( array( '=HYPERLINK("https://evil.example")', '+1+1', '-2', '@SUM(A1)' ) as $index => $note ) {
			$this->service()->create(
				array(
					'source'     => '/formula-' . $index . '/',
					'target_url' => '/target/',
					'note'       => $note,
				),
				get_current_user_id()
			);
		}
		$csv = RedirectsCsv::export( $this->service() );
		foreach ( array( "'=HYPERLINK", "'+1+1", "'-2", "'@SUM" ) as $expected ) {
			$this->assertStringContainsString( $expected, $csv );
		}
	}

	/**
	 * Rank Math's serialized sources never build an object.
	 */
	public function test_rank_math_sources_build_no_object(): void {
		$rows = OtherPlugins::from_rank_math(
			array(
				'id'          => 3,
				'sources'     => serialize( array( array( 'pattern' => 'from-rank-math', 'comparison' => 'exact' ), new \ArrayObject( array( 'pattern' => 'object' ) ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- the fixture.
				'url_to'      => '/to/',
				'header_code' => 301,
			)
		);
		$this->assertSame( '/from-rank-math', $rows[0]['input']['source'] );
		foreach ( $rows as $row ) {
			$this->assertIsString( $row['input']['source'] );
		}

		$this->assertSame(
			array(),
			OtherPlugins::from_rank_math(
				array(
					'id'      => 4,
					'sources' => 'O:8:"stdClass":0:{}',
					'url_to'  => '/to/',
				)
			)
		);
	}

	/**
	 * Editors manage redirects but never the hosts they may send people to.
	 */
	public function test_editors_cannot_allow_other_hosts(): void {
		wp_set_current_user( $this->people['editor'] );
		$response = $this->call( 'PUT', '/redirects/settings', array( 'allowed_hosts' => array( 'evil.example' ) ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'eorb_redirects_hosts_admin_only', $response->get_data()['code'] );
		$this->assertFalse( $this->service()->settings()->host_allowed( 'evil.example' ) );

		wp_set_current_user( $this->people['author'] );
		$this->assertSame( 403, $this->call( 'GET', '/redirects' )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/redirects' )->get_status() );
	}
}
