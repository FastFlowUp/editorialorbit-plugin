<?php
/**
 * Allowed-HTML lists.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Security;

use EditorialOrbit\Core\Security\Kses;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * The lists match docs/03-architecture/security.md §3 exactly.
 */
final class KsesTest extends TestCase {

	public function test_comment_list_matches_security_md(): void {
		$list = Kses::comment();

		$this->assertSame(
			array( 'a', 'strong', 'em', 'code', 'ul', 'ol', 'li', 'p', 'br', 'blockquote' ),
			array_keys( $list )
		);
		$this->assertSame( array( 'href' => true ), $list['a'] );
		$this->assertArrayNotHasKey( 'img', $list );
		$this->assertArrayNotHasKey( 'script', $list );
	}

	public function test_footer_list_matches_security_md(): void {
		$list = Kses::footer();

		$this->assertSame( array( 'a', 'strong', 'em', 'br' ), array_keys( $list ) );
		$this->assertSame( array( 'href', 'target', 'rel' ), array_keys( $list['a'] ) );
	}
}
