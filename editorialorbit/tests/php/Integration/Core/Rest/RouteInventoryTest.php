<?php
/**
 * Every editorialorbit/v1 route checks permissions.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Rest;

use WP_REST_Request;

/**
 * TC-CORE-SEC-01 over the routes registered so far.
 *
 * @covers TC-CORE-SEC-01
 * @group security
 */
final class RouteInventoryTest extends RestTestCase {

	/**
	 * Routes any signed-in user may call.
	 */
	private const LOGGED_IN_ONLY = '#^/editorialorbit/v1/(me/preferences|notifications|me/two-step|me/sign-in-methods)#';

	public function test_no_route_is_public(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$this->assertNotEmpty( $routes );

		foreach ( $routes as $route => $handlers ) {
			if ( '/editorialorbit/v1' === $route ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				$this->assertArrayHasKey( 'permission_callback', $handler, $route );
				$this->assertNotNull( $handler['permission_callback'], $route );
				$this->assertNotSame( '__return_true', $handler['permission_callback'], $route );
			}
		}
	}

	/**
	 * The Plan list's bulk routes are registered (M1-T29), so the checks below cover them.
	 */
	public function test_plan_bulk_routes_are_listed(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );

		foreach ( array( '/editorialorbit/v1/tasks/bulk', '/editorialorbit/v1/tasks/bulk/undo' ) as $route ) {
			$this->assertArrayHasKey( $route, $routes );
			$this->assertArrayHasKey( 'POST', $routes[ $route ][0]['methods'] );
		}
	}

	/**
	 * The comments routes (M1-T38; resolve and reopen, M1-T81) and the mention picker are registered, so the checks below cover them.
	 */
	public function test_comment_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/tasks/(?P<id>\d+)/comments' => array( 'GET', 'POST' ),
			'/editorialorbit/v1/comments/(?P<id>\d+)' => array( 'PATCH', 'DELETE' ),
			'/editorialorbit/v1/comments/(?P<id>\d+)/resolve' => array( 'POST' ),
			'/editorialorbit/v1/comments/(?P<id>\d+)/reopen' => array( 'POST' ),
			'/editorialorbit/v1/users'                => array( 'GET' ),
		);

		foreach ( $expected as $route => $methods ) {
			$this->assertArrayHasKey( $route, $routes );
			$listed = array();
			foreach ( $routes[ $route ] as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}

	/**
	 * The Related links and Files routes are registered (M1-T74, M1-T75), so the checks
	 * above cover them.
	 */
	public function test_link_and_attachment_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/tasks/(?P<id>\d+)/links' => array( 'GET', 'POST' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/links/(?P<link_id>\d+)' => array( 'DELETE' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/attachments' => array( 'GET', 'POST' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/attachments/(?P<attachment_row_id>\d+)' => array( 'DELETE' ),
		);

		foreach ( $expected as $route => $methods ) {
			$this->assertArrayHasKey( $route, $routes );
			$listed = array();
			foreach ( $routes[ $route ] as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}

	/**
	 * The editor content routes, with the soft edit lock (M1-T78, M1-T80), detach and
	 * re-attach (M1-T90) and the block editor's read for moved posts (M1-T35), are registered,
	 * so the checks below cover them.
	 */
	public function test_content_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/tasks/(?P<id>\d+)/content' => array( 'GET', 'PUT' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/content/sync' => array( 'POST' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/content/lock' => array( 'POST', 'DELETE' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/content/suggestions/decisions' => array( 'POST' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/detach'  => array( 'POST' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/reattach' => array( 'POST' ),
			'/editorialorbit/v1/editor/(?P<post_id>\d+)'   => array( 'GET' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/featured-image' => array( 'PUT', 'DELETE' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/content/render' => array( 'POST' ),
			'/editorialorbit/v1/editor/shortcodes'         => array( 'GET' ),
			'/editorialorbit/v1/editor/blocks'             => array( 'GET' ),
		);

		foreach ( $expected as $route => $methods ) {
			$this->assertArrayHasKey( $route, $routes );
			$listed = array();
			foreach ( $routes[ $route ] as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}

	/**
	 * Add an image from a link (M1-T134) and the image edit (M1-T135) are registered, so the
	 * checks below cover them.
	 */
	public function test_media_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/media/from-url/preview'  => array( 'POST' ),
			'/editorialorbit/v1/media/from-url/import'   => array( 'POST' ),
			'/editorialorbit/v1/images/(?P<id>\d+)/edit' => array( 'POST' ),
		);

		foreach ( $expected as $route => $methods ) {
			$this->assertArrayHasKey( $route, $routes );
			$listed = array();
			foreach ( $routes[ $route ] as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}

	/**
	 * The task brief routes (M1-T47) are registered while Briefs is on, so the checks below
	 * cover them.
	 */
	public function test_brief_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/tasks/(?P<id>\d+)/brief' => array( 'GET', 'PUT', 'DELETE' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/brief/seen' => array( 'POST' ),
			'/editorialorbit/v1/tasks/(?P<id>\d+)/brief/start-drafting' => array( 'POST' ), // M1-T49.
			'/editorialorbit/v1/brief-templates'         => array( 'GET', 'PUT' ), // M1-T48.
		);

		foreach ( $expected as $route => $methods ) {
			$this->assertArrayHasKey( $route, $routes );
			$listed = array();
			foreach ( $routes[ $route ] as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}

	/**
	 * The saved view routes (M1-T52) are registered, so the checks below
	 * cover them too.
	 */
	public function test_saved_view_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/saved-views'             => array( 'GET', 'POST' ),
			'/editorialorbit/v1/saved-views/(?P<id>\d+)' => array( 'PATCH', 'DELETE' ),
			'/editorialorbit/v1/saved-views/(?P<id>\d+)/duplicate' => array( 'POST' ),
			'/editorialorbit/v1/saved-views/(?P<id>\d+)/pin' => array( 'PUT', 'DELETE' ),
		);

		foreach ( $expected as $route => $methods ) {
			$this->assertArrayHasKey( $route, $routes );
			$listed = array();
			foreach ( $routes[ $route ] as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}

	/**
	 * The reference route (M1-T69) is registered, so the checks below cover it.
	 */
	public function test_refs_route_is_listed(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$route  = '/editorialorbit/v1/refs/(?P<ref>[A-Za-z0-9-]+)';

		$this->assertArrayHasKey( $route, $routes );
		$this->assertArrayHasKey( 'GET', $routes[ $route ][0]['methods'] );
	}

	/**
	 * The run's step actions (M1-T32, M1-T43, M1-T37, M1-T96, M1-T97) are registered, so the
	 * checks below cover them. Send back, skip and switch come with the multi-step engine.
	 */
	public function test_run_step_action_routes_are_listed(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );

		foreach ( array( 'submit', 'withdraw', 'approve', 'undo-approve', 'request-changes', 'complete', 'send-back', 'skip', 'reassign', 'reopen', 'switch' ) as $action ) {
			$route = '/editorialorbit/v1/tasks/(?P<id>\d+)/run/' . $action;
			$this->assertArrayHasKey( $route, $routes );
			$this->assertCount( 1, $routes[ $route ], "One handler for $route" );
			$this->assertArrayHasKey( 'POST', $routes[ $route ][0]['methods'] );
		}
	}

	/**
	 * The reviewer rows route (M1-T114, EO-WF-036) is registered, so the
	 * checks below cover it too.
	 */
	public function test_reviews_route_is_listed(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$route  = '/editorialorbit/v1/tasks/(?P<id>\d+)/reviews';
		$this->assertArrayHasKey( $route, $routes );
		$this->assertCount( 1, $routes[ $route ] );
		$this->assertArrayHasKey( 'GET', $routes[ $route ][0]['methods'] );
		$this->assertNotNull( $routes[ $route ][0]['permission_callback'] );
	}

	/**
	 * The rule schema route (M1-T116, EO-WF-037) is registered, so the
	 * checks below cover it too.
	 */
	public function test_rule_schema_route_is_listed(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$route  = '/editorialorbit/v1/workflows/rule-schema';
		$this->assertArrayHasKey( $route, $routes );
		$this->assertCount( 1, $routes[ $route ] );
		$this->assertArrayHasKey( 'GET', $routes[ $route ][0]['methods'] );
		$this->assertNotNull( $routes[ $route ][0]['permission_callback'] );
	}

	/**
	 * Publish without approval (M1-T39, R19) is registered, so the checks below cover it.
	 */
	public function test_gate_override_route_is_listed(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$route  = '/editorialorbit/v1/tasks/(?P<id>\d+)/gate/override';

		$this->assertArrayHasKey( $route, $routes );
		$this->assertCount( 1, $routes[ $route ] );
		$this->assertArrayHasKey( 'POST', $routes[ $route ][0]['methods'] );
	}

	/**
	 * The checklist re-check (M1-T45, EO-WF-015) is registered, so the checks below cover it.
	 */
	public function test_checklist_route_is_listed(): void {
		$routes = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$route  = '/editorialorbit/v1/editor/(?P<post_id>\d+)/checklist';

		$this->assertArrayHasKey( $route, $routes );
		$this->assertCount( 1, $routes[ $route ] );
		$this->assertArrayHasKey( 'POST', $routes[ $route ][0]['methods'] );
	}

	/**
	 * The campaign routes (M1-T50, M1-T100, M1-T105, M1-T107) are registered, so the checks below
	 * cover them too.
	 */
	public function test_campaign_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/campaigns'             => array( 'GET', 'POST' ),
			'/editorialorbit/v1/campaigns/(?P<id>\d+)' => array( 'GET', 'PATCH', 'DELETE' ),
			'/editorialorbit/v1/campaigns/(?P<id>\d+)/move' => array( 'POST' ),
			'/editorialorbit/v1/campaigns/(?P<id>\d+)/comments' => array( 'GET', 'POST' ),
			'/editorialorbit/v1/campaigns/(?P<id>\d+)/attachments' => array( 'GET', 'POST' ),
			'/editorialorbit/v1/campaigns/(?P<id>\d+)/attachments/(?P<attachment_row_id>\d+)' => array( 'DELETE' ),
			'/editorialorbit/v1/campaigns/(?P<id>\d+)/watch' => array( 'PUT', 'DELETE' ),
			'/editorialorbit/v1/campaigns/(?P<id>\d+)/brief' => array( 'GET', 'PUT' ),
		);

		foreach ( $expected as $route => $methods ) {
			$this->assertArrayHasKey( $route, $routes );
			$listed = array();
			foreach ( $routes[ $route ] as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}

	/**
	 * The template routes (M1-T109, M1-T110) are registered, so the checks below
	 * cover them too.
	 */
	public function test_template_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/templates'             => array( 'GET', 'POST' ),
			'/editorialorbit/v1/templates/(?P<id>\d+)' => array( 'GET', 'PATCH', 'DELETE' ),
			'/editorialorbit/v1/templates/(?P<id>\d+)/duplicate' => array( 'POST' ),
			'/editorialorbit/v1/templates/(?P<id>\d+)/restore' => array( 'POST' ), // M1-T110: Undo after Delete.
		);

		foreach ( $expected as $route => $methods ) {
			$listed = array();
			foreach ( $routes[ $route ] ?? array() as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
				$this->assertArrayHasKey( 'permission_callback', $handler, $route );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}

	/**
	 * The custom field routes (M1-T21) are registered, so the checks below
	 * cover them too.
	 */
	public function test_custom_field_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/fields'             => array( 'GET', 'POST' ),
			'/editorialorbit/v1/fields/(?P<id>\d+)' => array( 'PATCH', 'DELETE' ),
		);

		foreach ( $expected as $route => $methods ) {
			$listed = array();
			foreach ( $routes[ $route ] ?? array() as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
				$this->assertArrayHasKey( 'permission_callback', $handler, $route );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}

	public function test_signed_out_gets_401_and_subscriber_401_or_403(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		foreach ( rest_get_server()->get_routes( 'editorialorbit/v1' ) as $route => $handlers ) {
			// An unpaired site answers the connector health check unsigned with a minimal report (ConnectorController::health_permission()).
			if ( in_array( $route, array( '/editorialorbit/v1', '/editorialorbit/v1/connector/health' ), true ) ) {
				continue;
			}
			// Each placeholder gets a sample its pattern accepts (IDs, UUIDs, keys), so the route matches.
			$path = (string) preg_replace_callback(
				'#\(\?P<[^>]+>([^)]+)\)#',
				static function ( array $matches ): string {
					// A list of words (`redirection|rank_math`) takes its first word.
					if ( 1 === preg_match( '#^[a-z_-]+(\|[a-z_-]+)+$#', $matches[1] ) ) {
						return explode( '|', $matches[1] )[0];
					}
					$samples = array( '1', '00000000-0000-4000-8000-000000000001', 'a', 'a:b' );
					// Fixed-length tokens (job IDs, keys): a run of `a` of each common length.
					foreach ( array( 8, 12, 16, 20, 24, 32, 40, 64 ) as $length ) {
						$samples[] = str_repeat( 'a', $length );
					}
					foreach ( $samples as $sample ) {
						if ( 1 === preg_match( '#^(?:' . $matches[1] . ')$#', $sample ) ) {
							return $sample;
						}
					}
					return '1';
				},
				$route
			);

			foreach ( $handlers as $handler ) {
				foreach ( array_keys( $handler['methods'] ) as $method ) {
					wp_set_current_user( 0 );
					$status = rest_get_server()->dispatch( new WP_REST_Request( $method, $path ) )->get_status();
					$this->assertSame( 401, $status, "signed out: $method $route" );

					wp_set_current_user( $subscriber );
					$response = rest_get_server()->dispatch( new WP_REST_Request( $method, $path ) );
					$status   = $response->get_status();
					if ( 1 === preg_match( self::LOGGED_IN_ONLY, $route ) ) {
						// Two-step set-up asks a signed-in person for their password again (R502).
						$reauth = 403 === $status && 'eorb_reauth_required' === ( $response->get_data()['code'] ?? '' );
						$this->assertTrue( $reauth || ! in_array( $status, array( 401, 403 ), true ), "subscriber: $method $route" );
					} else {
						$this->assertContains( $status, array( 401, 403 ), "subscriber: $method $route" );
					}
				}
			}
		}
	}

	/**
	 * The onboarding wizard's routes (M1-T55) are registered, so the checks above cover them.
	 */
	public function test_onboarding_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/onboarding'          => 'GET',
			'/editorialorbit/v1/onboarding/steps/(?P<key>[a-z0-9_]+)' => 'POST',
			'/editorialorbit/v1/onboarding/complete' => 'POST',
			'/editorialorbit/v1/onboarding/reset'    => 'POST',
			'/editorialorbit/v1/onboarding/invites'  => 'POST',
		);

		foreach ( $expected as $route => $method ) {
			$this->assertArrayHasKey( $route, $routes );
			$this->assertArrayHasKey( $method, $routes[ $route ][0]['methods'], "$method $route" );
		}
	}

	/**
	 * The related posts and updated date routes (M9-T06, R915) are registered, so the checks
	 * above cover them.
	 *
	 * @covers TC-CORE-023h
	 * @covers TC-CORE-024e
	 */
	public function test_related_posts_and_updated_date_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/posts/(?P<id>\d+)/related' => array( 'GET', 'PUT' ),
			'/editorialorbit/v1/related-posts/search'      => array( 'GET' ),
			'/editorialorbit/v1/posts/(?P<id>\d+)/updated-date' => array( 'POST', 'DELETE' ),
		);

		foreach ( $expected as $route => $methods ) {
			$this->assertArrayHasKey( $route, $routes );
			$listed = array();
			foreach ( $routes[ $route ] as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}

	/**
	 * The custom feed routes (M4-T30, M4-T34) are registered, so the checks above cover them.
	 */
	public function test_feed_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/feeds'                   => array( 'GET', 'POST' ),
			'/editorialorbit/v1/feeds/(?P<id>\d+)'       => array( 'GET', 'PATCH', 'DELETE' ),
			'/editorialorbit/v1/feeds/(?P<id>\d+)/regenerate-token' => array( 'POST' ),
			'/editorialorbit/v1/feeds/(?P<id>\d+)/items' => array( 'GET' ),
		);

		foreach ( $expected as $route => $methods ) {
			$this->assertArrayHasKey( $route, $routes );
			$listed = array();
			foreach ( $routes[ $route ] as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}

	public function test_invalid_cookie_nonce_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$GLOBALS['wp_rest_auth_cookie'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		$_REQUEST['_wpnonce']           = 'not-a-nonce';

		$result = rest_cookie_check_errors( null );

		unset( $_REQUEST['_wpnonce'], $GLOBALS['wp_rest_auth_cookie'] );
		$this->assertWPError( $result );
		$this->assertSame( 'rest_cookie_invalid_nonce', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	/**
	 * The redirects routes (M9-T04, EO-CORE-022) are registered, so the checks above cover them.
	 *
	 * @covers TC-CORE-022m
	 */
	public function test_redirect_routes_are_listed(): void {
		$routes   = rest_get_server()->get_routes( 'editorialorbit/v1' );
		$expected = array(
			'/editorialorbit/v1/redirects'             => array( 'GET', 'POST' ),
			'/editorialorbit/v1/redirects/(?P<id>\d+)' => array( 'GET', 'PATCH', 'DELETE' ),
			'/editorialorbit/v1/redirects/bulk'        => array( 'POST' ),
			'/editorialorbit/v1/redirects/export'      => array( 'GET' ),
			'/editorialorbit/v1/redirects/import'      => array( 'POST' ),
			'/editorialorbit/v1/redirects/import/(?P<source>redirection|rank_math)' => array( 'POST' ),
			'/editorialorbit/v1/redirects/overview'    => array( 'GET' ),
			'/editorialorbit/v1/redirects/settings'    => array( 'PUT' ),
		);

		foreach ( $expected as $route => $methods ) {
			$this->assertArrayHasKey( $route, $routes );
			$listed = array();
			foreach ( $routes[ $route ] as $handler ) {
				$listed = array_merge( $listed, array_keys( $handler['methods'] ) );
			}
			foreach ( $methods as $method ) {
				$this->assertContains( $method, $listed, "$method $route" );
			}
		}
	}
}
