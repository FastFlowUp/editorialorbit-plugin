<?php
/**
 * Main-site side of the Sites security review (M2-T48, docs/05-qa/sites-security-review.md).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sites;

use EditorialOrbit\Modules\Sites\Pairing\PairingService;

/**
 * Add site refuses other schemes; a target is only reachable through its own task; people
 * without `eorb_manage_integrations` see the picker shape only.
 *
 * @group security
 */
final class SecurityReviewTest extends SitesTestCase {

	/**
	 * Another scheme is refused instead of being read as a host name.
	 *
	 * @covers TC-HUB-008n
	 */
	public function test_add_site_refuses_other_schemes(): void {
		foreach ( array( 'file:///etc/passwd', 'gopher://localhost:70', 'ftp://blog.lumen.test', 'javascript:alert(1)' ) as $url ) {
			$this->assertNull( PairingService::clean_url( $url ), $url );
		}
		$this->assertSame( 'https://blog.lumen.test', PairingService::clean_url( 'blog.lumen.test/' ) );
		$this->assertSame( 'https://blog.lumen.test:8443', PairingService::clean_url( 'blog.lumen.test:8443' ) );

		$this->sign_in( 'administrator' );
		$added = $this->call(
			'POST',
			'/sites',
			array(
				'url'         => 'file:///etc/passwd',
				'name'        => 'x',
				'environment' => 'production',
			)
		);
		$this->assertSame( 400, $added->get_status() );
	}

	/**
	 * A target ID reached through another task's URL answers 404 for every action, for an
	 * Editor as well; the target is unchanged.
	 *
	 * @covers TC-HUB-008o
	 */
	public function test_targets_are_reachable_only_through_their_own_task(): void {
		[ , $site_id ] = $this->paired_site();
		$this->sign_in( 'administrator' );
		$owner = $this->task_with_post( 'draft', 'Owner task' );
		$saved = $this->call( 'PUT', "/tasks/{$owner}/targets", array( 'targets' => array( array( 'site_id' => $site_id ) ) ) );
		$this->assertSame( 200, $saved->get_status() );
		$target = (int) $saved->get_data()[0]['id'];

		$this->sign_in( 'editor' );
		$other = $this->task_with_post( 'draft', 'Editor task' );
		$this->assertSame( 404, $this->call( 'DELETE', "/tasks/{$other}/targets/{$target}", array( 'remote' => 'keep' ) )->get_status() );
		foreach ( array( 'sync', 'preview', 'preview-link', 'resume-sync' ) as $action ) {
			$this->assertSame( 404, $this->call( 'POST', "/tasks/{$other}/targets/{$target}/{$action}" )->get_status(), $action );
		}
		$this->assertSame( 404, $this->call( 'POST', "/tasks/{$other}/targets/{$target}/resolve", array( 'winner' => 'master' ) )->get_status() );

		$this->sign_in( 'administrator' );
		$this->assertSame( 'draft', $this->call( 'GET', "/tasks/{$owner}/targets" )->get_data()[0]['status'] );
	}

	/**
	 * An Author sees the picker shape only: no health, acts-as user, keys or emails.
	 *
	 * @covers TC-HUB-008o
	 */
	public function test_authors_see_only_the_picker(): void {
		[ , $site_id ] = $this->paired_site();
		$this->sign_in( 'author' );
		$list = $this->call( 'GET', '/sites' );
		$this->assertSame( 200, $list->get_status() );
		foreach ( $list->get_data() as $site ) {
			$this->assertSame( array( 'id', 'name', 'icon_url', 'environment' ), array_keys( $site ) );
		}
		$this->assertSame( 403, $this->call( 'GET', "/sites/{$site_id}" )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', "/sites/{$site_id}/pairing-code" )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/integration-errors' )->get_status() );
	}
}
