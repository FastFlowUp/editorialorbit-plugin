<?php
/**
 * Old Settings URLs keep working (M1-T112).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Admin;

use EditorialOrbit\Core\Admin\LegacyRedirects;
use WP_UnitTestCase;

/**
 * EO-SET-017 (old roles URL), R51d; EO-CORE-006 (retired menu pages, R43, R44, R48).
 */
final class LegacyRedirectsTest extends WP_UnitTestCase {

	/**
	 * `&tab=general&section=roles` goes to Users & roles; General itself stays put.
	 *
	 * @covers TC-SET-017d
	 */
	public function test_old_roles_section_redirects_to_users(): void {
		$this->assertSame(
			admin_url( 'admin.php?page=eorb-settings&tab=users' ),
			LegacyRedirects::target(
				array(
					'page'    => 'eorb-settings',
					'tab'     => 'general',
					'section' => 'roles',
				)
			)
		);

		$this->assertNull(
			LegacyRedirects::target(
				array(
					'page' => 'eorb-settings',
					'tab'  => 'general',
				)
			)
		);
		$this->assertNull(
			LegacyRedirects::target(
				array(
					'page' => 'eorb-settings',
					'tab'  => 'users',
				)
			)
		);
	}

	/**
	 * The retired menu pages go where their screens live now (R43, R44, R48, overview §7).
	 * `eorb-editor&post=N` is resolved to the post's task by the Plan task page first
	 * (TaskPageTest, TC-PLAN-033e); without a task it lands on Home with the notice.
	 *
	 * @covers TC-CORE-006f
	 */
	public function test_old_slugs_redirect(): void {
		$expected = array(
			'eorb-sites'     => 'admin.php?page=eorb-settings&tab=sites',
			'eorb-templates' => 'admin.php?page=eorb-settings&tab=templates',
			'eorb-activity'  => 'admin.php?page=eorb-settings&tab=activity',
			'eorb-import'    => 'admin.php?page=eorb-settings&tab=import',
			'eorb-calendar'  => 'admin.php?page=eorb-plan&view=calendar',
			'eorb-board'     => 'admin.php?page=eorb-plan&view=board',
			'eorb-list'      => 'admin.php?page=eorb-plan&view=list',
			'eorb-timeline'  => 'admin.php?page=eorb-plan&view=timeline',
			'eorb-my-tasks'  => 'admin.php?page=eorb-home',
		);
		foreach ( $expected as $old => $url ) {
			$this->assertSame( admin_url( $url ), LegacyRedirects::target( array( 'page' => $old ) ), $old );
		}

		$this->assertSame(
			admin_url( 'admin.php?page=eorb-task&id=7&tab=write' ),
			LegacyRedirects::target(
				array(
					'page' => 'eorb-editor',
					'task' => '7',
				)
			)
		);
		$this->assertSame(
			admin_url( 'admin.php?page=eorb-home&notice=not-managed' ),
			LegacyRedirects::target(
				array(
					'page' => 'eorb-editor',
					'post' => '12',
				)
			)
		);
		$this->assertNull( LegacyRedirects::target( array( 'page' => 'eorb-plan' ) ) );
	}

	/**
	 * The redirect is a 302 (it runs on `admin_init` and when WordPress refuses an unknown page).
	 *
	 * @covers TC-CORE-006f
	 */
	public function test_redirect_is_302(): void {
		$_GET = array( 'page' => 'eorb-calendar' );
		$seen = null;
		add_filter(
			'wp_redirect',
			static function ( $location, $status ) use ( &$seen ) {
				$seen = array( $location, $status );
				throw new \RuntimeException( 'redirected' );
			},
			10,
			2
		);

		try {
			( new LegacyRedirects() )->maybe_redirect();
		} catch ( \RuntimeException $stopped ) {
			unset( $stopped );
		} finally {
			$_GET = array();
		}

		$this->assertSame( array( admin_url( 'admin.php?page=eorb-plan&view=calendar' ), 302 ), $seen );
	}

	/**
	 * WordPress 7.2 answers an unregistered slug with `404` on `wp_admin_page_not_found`,
	 * before `admin_page_access_denied`: the redirect listens to both.
	 *
	 * @covers TC-CORE-006f
	 * @covers TC-PLAN-001l
	 */
	public function test_redirect_runs_before_either_refusal(): void {
		$redirects = new LegacyRedirects();
		$redirects->register();

		$this->assertSame( 1, has_action( 'wp_admin_page_not_found', array( $redirects, 'maybe_redirect' ) ) );
		$this->assertSame( 1, has_action( 'admin_page_access_denied', array( $redirects, 'maybe_redirect' ) ) );
		$this->assertSame( 1, has_action( 'admin_init', array( $redirects, 'maybe_redirect' ) ) );

		remove_action( 'wp_admin_page_not_found', array( $redirects, 'maybe_redirect' ), 1 );
		remove_action( 'admin_page_access_denied', array( $redirects, 'maybe_redirect' ), 1 );
		remove_action( 'admin_init', array( $redirects, 'maybe_redirect' ), 1 );
	}

	/**
	 * An old Plan slug keeps the Plan filters, which are nested in the URL
	 * (`f[status]=draft`, R43); other arrays are dropped and strings are sanitised.
	 *
	 * @covers TC-PLAN-001l
	 */
	public function test_old_plan_slugs_keep_nested_filters(): void {
		$query = LegacyRedirects::query(
			array(
				'page'   => 'eorb-calendar',
				'search' => 'launch<b>',
				'f'      => array(
					'status'   => 'draft',
					'assignee' => array( '4' ),
				),
				'tab'    => array( 'x' ),
			)
		);

		$this->assertSame(
			array(
				'page'   => 'eorb-calendar',
				'search' => 'launch',
				'f'      => array( 'status' => 'draft' ),
			),
			$query
		);

		$target = (string) LegacyRedirects::target( $query );
		wp_parse_str( (string) wp_parse_url( $target, PHP_URL_QUERY ), $args );
		$this->assertSame( 'eorb-plan', $args['page'] );
		$this->assertSame( 'calendar', $args['view'] );
		$this->assertSame( 'launch', $args['search'] );
		$this->assertSame( array( 'status' => 'draft' ), $args['f'] );
	}

	/**
	 * Only known argument and filter names travel on: a made-up one, at either level, is dropped.
	 *
	 * @covers TC-PLAN-001l
	 */
	public function test_unknown_names_are_dropped(): void {
		$query = LegacyRedirects::query(
			array(
				'page'        => 'eorb-list',
				'"><script>'  => 'x',
				'redirect_to' => 'https://evil.example',
				'f'           => array(
					'status'              => 'draft',
					'label:audience'      => 'smb',
					'field:target_market' => 'EMEA',
					'x"][onload'          => '1',
					'label:"<b>'          => '1',
				),
			)
		);

		$this->assertSame( array( 'page', 'f' ), array_keys( $query ) );
		$this->assertSame( array( 'status', 'label:audience', 'field:target_market' ), array_keys( $query['f'] ) );
	}
}
