<?php
/**
 * The server side of the password strength rule.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\SignIn;

use EditorialOrbit\Modules\SignIn\Password\PasswordStrength;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-AUTH-004, EO-AUTH-005.
 */
final class PasswordStrengthTest extends TestCase {

	/**
	 * Common passwords, the person's own words, runs and sequences are Weak.
	 *
	 * @covers TC-AUTH-004
	 */
	public function test_weak_passwords_are_refused(): void {
		foreach ( array( 'password1', 'Password!', 'qwerty123', 'aaaaaaaaaa', '12345678', 'abcdefgh', 'letmein', '' ) as $weak ) {
			$this->assertFalse( PasswordStrength::is_strong_enough( $weak ), $weak );
		}

		$this->assertFalse( PasswordStrength::is_strong_enough( 'lumen2026!', array( 'lumen' ) ) );
		$this->assertFalse( PasswordStrength::is_strong_enough( 'maya1234', array( 'maya', 'lumen' ) ) );
	}

	/**
	 * Unrelated words and generated passwords pass (the page's zxcvbn calls these Strong or more).
	 *
	 * @covers TC-AUTH-004
	 */
	public function test_strong_passwords_pass(): void {
		foreach ( array( 'correct horse battery staple', 'violet-harbour-kettle-92', 'kT9#vQ2!xLm4@pZs', 'Plum lantern orbit 7' ) as $strong ) {
			$this->assertTrue( PasswordStrength::is_strong_enough( $strong ), $strong );
			$this->assertGreaterThanOrEqual( PasswordStrength::MIN_SCORE, PasswordStrength::score( $strong ) );
		}
	}

	/**
	 * Scores stay on zxcvbn's 0–4 scale.
	 */
	public function test_scale(): void {
		$this->assertSame( 0, PasswordStrength::score( '' ) );
		$this->assertSame( 0, PasswordStrength::score( 'password' ) );
		$this->assertSame( 4, PasswordStrength::score( str_repeat( 'kT9#vQ2!', 4 ) ) );
	}
}
