<?php
/**
 * Fixes from the Sites security review (M2-T48, docs/05-qa/sites-security-review.md, R701).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

use EditorialOrbit\ConnectorCore\Tests\Mocks\Master\MockMaster;

/**
 * The connected-site side of the review: forged pairing codes, remote IDs of another main site,
 * the acts-as user's own capabilities, and media downloads that redirect inwards.
 *
 * @group security
 */
final class SitesSecurityReviewTest extends IntegrationTestCase {

	/**
	 * A code signed with another key that copies the paired main site's ID, name and address
	 * doesn't re-pair in place; nothing changes and the real main site still writes.
	 *
	 * @covers TC-HUB-008l
	 */
	public function test_a_code_with_the_paired_main_sites_id_but_another_key_is_refused(): void {
		$this->pair();
		$before = $this->connector->settings->pairing();

		$forger                          = new MockMaster( 'forger', 'https://lumen.test' );
		$forger->identity['master_id']   = $this->master->identity['master_id'];
		$forger->identity['master_name'] = $this->master->identity['master_name'];
		$this->add( 'pre_http_request', $forger->install(), 5 );

		wp_set_current_user( $this->admin );
		$result = $this->connector->pairing->pair( $forger->issue_code( 1 ), $this->bot );
		wp_set_current_user( 0 );

		$this->assertWPError( $result );
		$this->assertSame( 'eorb_pairing_key_mismatch', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] ?? null );
		$this->assertSame( array(), $forger->requests_to( '/editorialorbit/v1/connector/v1/pair/complete' ), 'Nothing was sent to the forger.' );
		$this->assertSame( $before, $this->connector->settings->pairing() );
		$this->assertSame( 201, $this->signed( 'PUT', '/connector/publications/pt_1', array(), $this->payload( array( 'remote_id' => 'pt_1' ) ) )->get_status() );
	}

	/**
	 * A code whose API root isn't on the main site's own host is invalid: it would show one
	 * site's name and send the new key to another.
	 *
	 * @covers TC-HUB-008m
	 */
	public function test_a_code_whose_api_is_on_another_host_is_refused(): void {
		$this->master->identity['api'] = 'https://evil.test/wp-json/';

		wp_set_current_user( $this->admin );
		$result = $this->connector->pairing->pair( $this->master->issue_code( 1 ), $this->bot );
		wp_set_current_user( 0 );

		$this->assertWPError( $result );
		$this->assertSame( 'eorb_pairing_invalid', $result->get_error_code() );
		$this->assertSame( array(), array_filter( $this->http, static fn( array $r ): bool => str_contains( $r['url'], 'evil.test' ) ) );
		$this->assertFalse( $this->connector->settings->is_paired() );
	}

	/**
	 * After a revoke, a new main site's `pt_1` is a new post: it can't overwrite or trash the
	 * post the old main site sent with the same remote ID.
	 *
	 * @covers TC-HUB-002j
	 */
	public function test_a_new_main_site_cannot_touch_the_old_ones_posts(): void {
		$this->pair();
		$first = $this->signed( 'PUT', '/connector/publications/pt_1', array(), $this->payload( array( 'remote_id' => 'pt_1' ) ) );
		$this->assertSame( 201, $first->get_status() );
		$old_post   = (int) $first->get_data()['post_id'];
		$old_status = get_post_status( $old_post );

		$this->connector->pairing->revoke( 'test' );
		$this->assertFalse( $this->connector->settings->is_paired() );

		$this->master = new MockMaster( 'labs', 'https://labs.lumen.test' );
		$this->add( 'pre_http_request', $this->master->install(), 10 );
		$this->pair();

		$this->assertSame( 404, $this->signed( 'DELETE', '/connector/publications/pt_1', array( 'mode' => 'trash' ) )->get_status() );
		$this->assertSame( $old_status, get_post_status( $old_post ) );
		$this->assertNotSame( 'trash', get_post_status( $old_post ) );

		$second = $this->signed(
			'PUT',
			'/connector/publications/pt_1',
			array(),
			$this->payload(
				array(
					'remote_id' => 'pt_1',
					'title'     => 'Overwritten?',
				)
			)
		);
		$this->assertSame( 201, $second->get_status() );
		$this->assertNotSame( $old_post, (int) $second->get_data()['post_id'] );
		$this->assertSame( 'Q4 pricing explainer', get_the_title( $old_post ) );
	}

	/**
	 * The acts-as user's own capabilities apply: an Editor can't create a navigation menu
	 * (`edit_theme_options`), so the main site can't either.
	 *
	 * @covers TC-HUB-002k
	 */
	public function test_post_types_the_acts_as_user_cannot_create_are_refused(): void {
		$this->pair();
		$response = $this->signed(
			'PUT',
			'/connector/publications/pt_9',
			array(),
			$this->payload(
				array(
					'remote_id' => 'pt_9',
					'post_type' => 'wp_navigation',
				)
			)
		);

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'eorb_post_type_not_allowed', $response->get_data()['code'] ?? null );
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type'   => 'wp_navigation',
					'post_status' => 'any',
					'fields'      => 'ids',
				)
			)
		);
	}

	/**
	 * A media address that redirects to the cloud metadata address is refused before the
	 * second hop is requested.
	 *
	 * @covers TC-HUB-002l
	 */
	public function test_a_media_redirect_to_a_link_local_address_is_not_followed(): void {
		$this->pair();
		$this->allow_cdn();
		$this->add(
			'pre_http_request',
			static function ( $pre, $args, $url ) {
				unset( $args );
				if ( 'https://cdn.lumen.test/hop.png' !== $url ) {
					return $pre;
				}
				return array(
					'headers'  => array( 'location' => 'http://169.254.169.254/latest/meta-data/iam/' ),
					'body'     => '',
					'response' => array(
						'code'    => 302,
						'message' => 'Found',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			25 // After fake_cdn (20), which answers every cdn.lumen.test address.
		);

		$response = $this->signed( 'POST', '/connector/media', array(), array( 'url' => 'https://cdn.lumen.test/hop.png' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'eorb_media_url_refused', $response->get_data()['code'] ?? null );
		$this->assertSame( array(), array_filter( $this->http, static fn( array $r ): bool => str_contains( $r['url'], '169.254' ) ) );

		// A redirect to another allowed address is followed.
		$this->add(
			'pre_http_request',
			static function ( $pre, $args, $url ) {
				unset( $args );
				if ( 'https://cdn.lumen.test/moved.png' !== $url ) {
					return $pre;
				}
				return array(
					'headers'  => array( 'location' => '/real.png' ),
					'body'     => '',
					'response' => array(
						'code'    => 301,
						'message' => 'Moved',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			25 // After fake_cdn (20), which answers every cdn.lumen.test address.
		);
		$moved = $this->signed( 'POST', '/connector/media', array(), array( 'url' => 'https://cdn.lumen.test/moved.png' ) );
		$this->assertSame( 201, $moved->get_status(), (string) wp_json_encode( $moved->get_data() ) );
	}
}
