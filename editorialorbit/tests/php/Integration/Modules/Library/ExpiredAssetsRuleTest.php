<?php
/**
 * The "No expired files" checklist rule and expiry on task files (EO-LIB-005, EO-LIB-010).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Library;

use EditorialOrbit\Modules\Library\Rights\NoExpiredAssetsRule;
use EditorialOrbit\Modules\Library\Rights\RightsService;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;

/**
 * Rule evaluation and the expiry badge rule on the server.
 */
final class ExpiredAssetsRuleTest extends LibraryTestCase {

	/**
	 * The rule is registered and fails with the expired file listed.
	 *
	 * @covers TC-LIB-005f
	 * @covers TC-LIB-010b
	 */
	public function test_rule_fails_on_expired_content_images(): void {
		$this->assertSame( NoExpiredAssetsRule::class, apply_filters( 'eorb_checklist_rules', array() )['no_expired_assets'] ?? null );

		$expired = $this->attachment( 'old-hero.png' );
		$fine    = $this->attachment( 'new-hero.png' );
		$this->assets()->upsert( $expired, array( 'expires_on' => current_datetime()->modify( '-1 day' )->format( 'Y-m-d' ) ) );
		$this->assets()->upsert( $fine, array( 'expires_on' => current_datetime()->modify( '+30 days' )->format( 'Y-m-d' ) ) );

		$rule = new NoExpiredAssetsRule();
		$fail = $rule->evaluate( new ChecklistSubject( null, null, '<p><img class="wp-image-' . $expired . '" src="x"></p>', '', '', '', '', $fine ), array() );
		$this->assertSame( ChecklistOutcome::FAIL, $fail->status );
		$this->assertStringContainsString( 'old-hero.png', $fail->detail );

		$doc  = array(
			'type'    => 'doc',
			'content' => array(
				array(
					'type'  => 'image',
					'attrs' => array( 'id' => $fine ),
				),
			),
		);
		$pass = $rule->evaluate( new ChecklistSubject( null, $doc, null ), array() );
		$this->assertSame( ChecklistOutcome::PASS, $pass->status );
	}

	/**
	 * Server badge: +14 amber, +15 none, today amber, yesterday red.
	 *
	 * @covers TC-LIB-010d
	 */
	public function test_badge_boundaries(): void {
		$this->assertSame( 'expiring', RightsService::badge( '2026-12-20', '2026-12-06' )['state'] );
		$this->assertNull( RightsService::badge( '2026-12-21', '2026-12-06' )['state'] );
		$this->assertSame( 'expiring', RightsService::badge( '2026-12-06', '2026-12-06' )['state'] );
		$this->assertSame( 'expired', RightsService::badge( '2026-12-05', '2026-12-06' )['state'] );
	}
}
