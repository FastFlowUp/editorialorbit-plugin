<?php
/**
 * How redirect sources are compared.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Redirects;

use EditorialOrbit\Core\Redirects\SourcePath;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Unit level of the matching rules (EO-CORE-022).
 *
 * @covers TC-CORE-022g
 */
final class SourcePathTest extends TestCase {

	public function test_split_drops_scheme_host_and_fragment(): void {
		$this->assertSame( array( '/old-post/', 'a=1' ), SourcePath::split( 'https://example.org/old-post/?a=1#top' ) );
		$this->assertSame( array( '/old-post', '' ), SourcePath::split( 'old-post' ) );
		$this->assertSame( array( '/a/b', '' ), SourcePath::split( '//cdn.example.org/a//b' ) );
	}

	public function test_case_and_encoding_do_not_matter(): void {
		$this->assertSame( SourcePath::key( '/Old-Post/', false, true ), SourcePath::key( '/old-post', false, true ) );
		$this->assertSame( SourcePath::key( '/caf%C3%A9/', false, true ), SourcePath::key( '/CAFÉ', false, true ) );
	}

	public function test_trailing_slash_only_matters_when_asked(): void {
		$this->assertSame( SourcePath::key( '/a/', false, true ), SourcePath::key( '/a', false, true ) );
		$this->assertNotSame( SourcePath::key( '/a/', false, false ), SourcePath::key( '/a', false, false ) );
		$this->assertSame( '/', SourcePath::strip_slash( '/' ) );
	}

	public function test_query_is_exact_unless_ignored(): void {
		$this->assertSame( SourcePath::key( '/a?b=2&a=1', false, true ), SourcePath::key( '/a?a=1&b=2', false, true ) );
		$this->assertNotSame( SourcePath::key( '/a?a=1', false, true ), SourcePath::key( '/a', false, true ) );
		$this->assertSame( SourcePath::key( '/a?utm_source=x', true, true ), SourcePath::key( '/a', true, true ) );
	}

	public function test_candidates_cover_the_four_switch_settings(): void {
		$candidates = SourcePath::candidates( '/Old/?x=1' );

		$this->assertSame( '/old/?x=1', $candidates[0][0] );
		$this->assertSame( '/old?x=1', $candidates[0][1] );
		$this->assertSame( '/old/', $candidates[1][0] );
		$this->assertSame( '/old', $candidates[1][1] );
	}

	/**
	 * TC-CORE-022f (unit part): WordPress's own addresses can't be sources.
	 *
	 * @covers TC-CORE-022f
	 */
	public function test_wordpress_addresses_are_blocked(): void {
		foreach ( array( '/wp-admin/', '/wp-admin/edit.php', '/wp-login.php', '/wp-login.php?action=lostpassword', '/wp-json/wp/v2/posts', '/xmlrpc.php', '/WP-ADMIN' ) as $path ) {
			$this->assertTrue( SourcePath::is_blocked( $path ), $path );
		}
		$this->assertTrue( SourcePath::is_blocked( '/blog/wp-admin/', '/blog/' ) );
		$this->assertTrue( SourcePath::is_blocked( '/api/v1', '/', 'api' ) );
		foreach ( array( '/wp-administrator-guide/', '/old-post/', '/wp-jsonish' ) as $path ) {
			$this->assertFalse( SourcePath::is_blocked( $path ), $path );
		}
	}

	public function test_clean_keeps_case_and_query(): void {
		$this->assertSame( '/Old-Post/?ref=Mail', SourcePath::clean( 'https://example.org/Old-Post/?ref=Mail#x' ) );
	}
}
