<?php
/**
 * The SCIM filter subset.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Sso\Scim;

use EditorialOrbit\Modules\Sso\Scim\Filter\FilterParser;
use EditorialOrbit\Modules\Sso\Scim\ScimError;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-SSO-011, EO-SSO-012.
 */
final class FilterParserTest extends TestCase {

	private const ALLOWED = array( 'userName', 'externalId', 'emails.value', 'active', 'displayName' );

	/**
	 * `eq` terms joined by `and`, any case, with escapes and literals.
	 *
	 * @covers TC-SSO-011b
	 */
	public function test_parses_eq_and(): void {
		$this->assertSame(
			array( array( 'username', 'maya@lumen.com' ), array( 'active', true ) ),
			FilterParser::parse( 'userName EQ "maya@lumen.com" AND active eq true', self::ALLOWED )
		);
		$this->assertSame( array( array( 'displayname', 'Say "hi"' ) ), FilterParser::parse( 'displayName eq "Say \"hi\""', self::ALLOWED ) );
		$this->assertSame( array( array( 'emails.value', 'a@b.c' ) ), FilterParser::parse( 'emails.value eq "a@b.c"', self::ALLOWED ) );
		$this->assertSame( array( array( 'externalid', null ) ), FilterParser::parse( 'externalId eq null', self::ALLOWED ) );
	}

	/**
	 * Everything outside the subset is `invalidFilter`.
	 *
	 * @covers TC-SSO-011b
	 * @dataProvider unsupported
	 *
	 * @param string $filter Filter.
	 */
	public function test_refuses_unsupported( string $filter ): void {
		try {
			FilterParser::parse( $filter, self::ALLOWED );
			$this->fail( 'Expected invalidFilter for ' . $filter );
		} catch ( ScimError $error ) {
			$this->assertSame( 400, $error->status() );
			$this->assertSame( 'invalidFilter', $error->scim_type() );
		}
	}

	/**
	 * Unsupported filters.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function unsupported(): array {
		return array(
			'unknown attribute' => array( 'title eq "x"' ),
			'other operator'    => array( 'userName sw "m"' ),
			'or'                => array( 'userName eq "a" or userName eq "b"' ),
			'brackets'          => array( '(userName eq "a")' ),
			'open string'       => array( 'userName eq "a' ),
			'dangling and'      => array( 'userName eq "a" and' ),
			'bare word value'   => array( 'userName eq maya' ),
			'empty'             => array( '   ' ),
		);
	}
}
