<?php
/**
 * SCIM PatchOp on a resource.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Sso\Scim;

use EditorialOrbit\Modules\Sso\Scim\Patch\PatchApplier;
use EditorialOrbit\Modules\Sso\Scim\ScimError;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-SSO-011, EO-SSO-012.
 */
final class PatchApplierTest extends TestCase {

	/**
	 * A User resource.
	 *
	 * @return array<string, mixed>
	 */
	private static function user(): array {
		return array(
			'userName' => 'daniel@lumen.com',
			'name'     => array(
				'givenName'  => 'Daniel',
				'familyName' => 'Okafor',
			),
			'emails'   => array(
				array(
					'value' => 'daniel@lumen.com',
					'type'  => 'work',
				),
			),
			'active'   => true,
		);
	}

	/**
	 * Operations.
	 *
	 * @param array<int, array<string, mixed>> $ops Operations.
	 * @return array<string, mixed>
	 */
	private static function body( array $ops ): array {
		return array(
			'schemas'    => array( PatchApplier::SCHEMA ),
			'Operations' => $ops,
		);
	}

	/**
	 * Entra: capitalised Replace, sub-attribute and value-path filter paths, URN paths.
	 *
	 * @covers TC-SSO-011c
	 */
	public function test_entra_operations(): void {
		$out = PatchApplier::apply(
			self::user(),
			self::body(
				array(
					array(
						'op'    => 'Replace',
						'path'  => 'name.familyName',
						'value' => 'Okafor-Smith',
					),
					array(
						'op'    => 'Replace',
						'path'  => 'emails[type eq "work"].value',
						'value' => 'd@lumen.com',
					),
					array(
						'op'    => 'Add',
						'path'  => 'urn:ietf:params:scim:schemas:extension:enterprise:2.0:User:department',
						'value' => 'Editorial',
					),
				)
			)
		);

		$this->assertSame( 'Okafor-Smith', $out['name']['familyName'] );
		$this->assertSame( 'd@lumen.com', $out['emails'][0]['value'] );
		$this->assertSame( 'Editorial', $out['urn:ietf:params:scim:schemas:extension:enterprise:2.0:User']['department'] );
	}

	/**
	 * Okta: replace without a path; a missing filtered entry is created.
	 *
	 * @covers TC-SSO-011d
	 */
	public function test_pathless_and_create_on_replace(): void {
		$out = PatchApplier::apply(
			self::user(),
			self::body(
				array(
					array(
						'op'    => 'replace',
						'value' => array(
							'active'         => false,
							'name.givenName' => 'Dan',
						),
					),
					array(
						'op'    => 'replace',
						'path'  => 'emails[type eq "home"].value',
						'value' => 'home@example.com',
					),
				)
			)
		);

		$this->assertFalse( $out['active'] );
		$this->assertSame( 'Dan', $out['name']['givenName'] );
		$this->assertSame(
			array(
				'type'  => 'home',
				'value' => 'home@example.com',
			),
			$out['emails'][1]
		);
	}

	/**
	 * Group members: add a list, remove by filter, remove by value list.
	 *
	 * @covers TC-SSO-012b
	 */
	public function test_members(): void {
		$group = array(
			'displayName' => 'Approvers',
			'members'     => array( array( 'value' => 'a' ), array( 'value' => 'b' ) ),
		);

		$out = PatchApplier::apply(
			$group,
			self::body(
				array(
					array(
						'op'    => 'add',
						'path'  => 'members',
						'value' => array( array( 'value' => 'c' ) ),
					),
					array(
						'op'   => 'remove',
						'path' => 'members[value eq "a"]',
					),
					array(
						'op'    => 'Remove',
						'path'  => 'members',
						'value' => array( array( 'value' => 'B' ) ),
					),
					array(
						'op'    => 'replace',
						'path'  => 'displayName',
						'value' => 'Reviewers',
					),
				)
			)
		);

		$this->assertSame( array( array( 'value' => 'c' ) ), $out['members'] );
		$this->assertSame( 'Reviewers', $out['displayName'] );
	}

	/**
	 * Broken bodies.
	 *
	 * @covers TC-SSO-011c
	 */
	public function test_errors(): void {
		foreach ( array(
			array( 'noOps' => true ),
			self::body( array( array( 'op' => 'move' ) ) ),
			self::body( array( array( 'op' => 'remove' ) ) ),
			self::body(
				array(
					array(
						'op'    => 'replace',
						'value' => 'x',
					),
				)
			),
			self::body(
				array(
					array(
						'op'    => 'replace',
						'path'  => 'emails[type ne "x"].value',
						'value' => 'x',
					),
				)
			),
		) as $body ) {
			try {
				PatchApplier::apply( self::user(), $body );
				$this->fail( 'Expected a SCIM error.' );
			} catch ( ScimError $error ) {
				$this->assertSame( 400, $error->status() );
			}
		}
	}
}
