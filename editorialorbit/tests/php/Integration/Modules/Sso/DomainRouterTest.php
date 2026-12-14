<?php
/**
 * Sign in with SSO by work email: the button, the one-connection case and the no-match copy
 * (EO-AUTH-021, SCR-AUTH-01).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Modules\Sso\Login\DomainRouter;

/**
 * DomainRouter on a real site.
 */
final class DomainRouterTest extends SsoTestCase {

	/**
	 * The button that opens the work email step.
	 */
	private function button_html(): string {
		ob_start();
		$this->container()->get( DomainRouter::class )->button();

		return (string) ob_get_clean();
	}

	/**
	 * With one active connection the page has its own button and no email step.
	 *
	 * @covers TC-AUTH-021c
	 */
	public function test_wpt_e2ea_one_connection_has_no_email_step(): void {
		$this->connection(
			array(
				'slug'          => 'wpt-e2ea-one',
				'email_domains' => array( 'lumen.com' ),
			)
		);
		$this->assertSame( '', $this->button_html() );

		$this->connection(
			array(
				'slug'          => 'wpt-e2ea-two',
				'name'          => 'Lumen UK',
				'email_domains' => array( 'lumen.co.uk' ),
			)
		);
		$this->assertStringContainsString( 'Sign in with SSO', $this->button_html() );
	}

	/**
	 * No match names only the domain typed.
	 *
	 * @covers TC-AUTH-021b
	 */
	public function test_wpt_e2ea_no_match_names_the_domain(): void {
		$this->assertSame(
			'We couldn\'t find single sign-on for other.com. Sign in another way.',
			DomainRouter::no_match_message( 'pat@Other.com' )
		);
		$this->assertSame(
			'We couldn\'t find single sign-on for this email address. Sign in another way.',
			DomainRouter::no_match_message( '' )
		);
	}
}
