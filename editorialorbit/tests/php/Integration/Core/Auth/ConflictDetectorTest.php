<?php
/**
 * Stepping aside for other sign-in plugins (lockout, two-step, styling) and logging changes.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the tests fire WordPress's own sign-in hooks.

namespace EditorialOrbit\Tests\Integration\Core\Auth;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;
use EditorialOrbit\Core\Auth\Limits\Lockout;
use EditorialOrbit\Core\Auth\Limits\RateLimiter;
use EditorialOrbit\Core\Auth\AuthServiceProvider;
use WP_Error;

/**
 * EO-AUTH-020.
 */
final class ConflictDetectorTest extends AuthTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( ConflictDetector::OPTION );
	}

	/**
	 * A detector that sees the given active plugins.
	 *
	 * @param array<int, string> $plugins Active plugin files.
	 */
	private function detector( array $plugins ): ConflictDetector {
		return new ConflictDetector( $this->container()->get( AuthEvents::class ), static fn(): array => $plugins );
	}

	/**
	 * With Limit Login Attempts Reloaded active, EditorialOrbit sets no lock; other rate
	 * limits (sign-in links, invites) still count.
	 *
	 * @covers TC-AUTH-020c
	 */
	public function test_lockout_deferred_to_another_plugin(): void {
		$container = new Container();
		$container->instance( ActivityLogger::class, $this->container()->get( ActivityLogger::class ) );

		$provider = new AuthServiceProvider();
		$provider->register( $container );
		$container->instance(
			ConflictDetector::class,
			new ConflictDetector(
				$container->get( AuthEvents::class ),
				static fn(): array => array( 'limit-login-attempts-reloaded/limit-login-attempts-reloaded.php' )
			)
		);

		for ( $i = 1; $i <= 6; $i++ ) {
			$provider->lockout_failed( 'author1', new WP_Error( 'incorrect_password', 'x' ) );
		}

		$lockout = $container->get( Lockout::class );
		$this->assertNull( $lockout->current_lock() );
		$this->assertSame( array(), $lockout->locked_now() );
		$this->assertNull( $provider->lockout_check( null, 'author1', 'x' ) );
		$this->assertSame( 'Limit Login Attempts Reloaded limits sign-in attempts.', $container->get( ConflictDetector::class )->notices()['lockout'] );

		$limiter = $container->get( RateLimiter::class );
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->assertTrue( $limiter->attempt( 'sign_in_link_email', 'maya@lumen.test' ) );
		}
		$this->assertFalse( $limiter->attempt( 'sign_in_link_email', 'maya@lumen.test' ) );
	}

	/**
	 * Wordfence or Two Factor take two-step verification; the notice names them.
	 *
	 * @covers TC-AUTH-020
	 */
	public function test_two_step_deferred(): void {
		$detector = $this->detector( array( 'two-factor/two-factor.php' ) );

		$this->assertTrue( $detector->handles_two_step() );
		$this->assertSame( 'Two-step verification is handled by Two Factor.', $detector->notices()['two_step'] );
		$this->assertFalse( $detector->handles_lockout() );
	}

	/**
	 * A conflict is logged once when it appears and once when it ends; Site Health lists it.
	 *
	 * @covers TC-AUTH-020f
	 */
	public function test_changes_logged_once(): void {
		$this->detector( array( 'wordfence/wordfence.php' ) )->record_changes();
		$this->detector( array( 'wordfence/wordfence.php' ) )->record_changes();

		$detected = $this->auth_rows( 'auth.conflict_detected' );
		$areas    = array_map( static fn( $row ) => json_decode( $row->meta, true )['area'], $detected );
		sort( $areas );
		$this->assertSame( array( 'lockout', 'two_step' ), $areas );

		$health = $this->detector( array( 'wordfence/wordfence.php' ) )->site_health( array() );
		$this->assertSame( 'Wordfence', $health['editorialorbit']['fields']['sign_in_two_step']['value'] );

		$after = $this->detector( array() );
		$after->record_changes();
		$this->detector( array() )->record_changes();

		$this->assertCount( 2, $this->auth_rows( 'auth.conflict_cleared' ) );
		$this->assertCount( 2, $this->auth_rows( 'auth.conflict_detected' ) );
		$this->assertSame( 'none', $after->site_health( array() )['editorialorbit']['fields']['sign_in_two_step']['debug'] );
	}

	/**
	 * Other plugins can add a check through `eorb_auth_known_conflicts`.
	 */
	public function test_known_conflicts_filter(): void {
		$add = static function ( array $checks ): array {
			$checks[] = array(
				'name'    => 'Acme Login',
				'area'    => 'styles',
				'plugins' => array( 'acme-login/acme-login.php' ),
			);
			return $checks;
		};
		add_filter( 'eorb_auth_known_conflicts', $add );

		$this->assertSame( 'Acme Login', $this->detector( array( 'acme-login/acme-login.php' ) )->handled_by( 'styles' ) );

		remove_filter( 'eorb_auth_known_conflicts', $add );
	}
}
