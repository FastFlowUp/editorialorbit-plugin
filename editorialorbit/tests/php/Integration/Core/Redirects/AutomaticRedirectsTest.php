<?php
/**
 * Automatic redirects, chains, loops and missing targets (EO-CORE-022).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Redirects;

use EditorialOrbit\Core\Redirects\RedirectsSettings;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;

/**
 * A published post's old address keeps working.
 */
final class AutomaticRedirectsTest extends RedirectsTestCase {

	/**
	 * A slug change on a published post adds a 301 from the old address to the post.
	 *
	 * @covers TC-CORE-022a
	 */
	public function test_slug_change_adds_a_301(): void {
		$post = $this->published( 'spring-launch' );

		wp_update_post(
			array(
				'ID'        => $post,
				'post_name' => 'spring-launch-2027',
			)
		);

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '/spring-launch/', $rows[0]['source_path'] );
		$this->assertSame( 'auto', $rows[0]['origin'] );
		$this->assertSame( 'post', $rows[0]['target_type'] );
		$this->assertSame( $post, $rows[0]['target_post_id'] );
		$this->assertSame( 301, $rows[0]['status_code'] );

		$this->assertSame( array( 301, $this->url( '/spring-launch-2027/' ) ), $this->follow( '/spring-launch/' ) );
		$this->assertSame( array( 301, $this->url( '/spring-launch-2027/' ) ), $this->follow( '/spring-launch' ) );
		$this->assertSame( array( 301, $this->url( '/spring-launch-2027/?utm_source=mail' ) ), $this->follow( '/spring-launch/?utm_source=mail' ), 'Tracking parameters come along.' );
		$this->assertNull( $this->follow( '/spring-launch-2027/' ) );
	}

	/**
	 * Drafts and changes that keep the address add nothing; the switch turns it off.
	 *
	 * @covers TC-CORE-022a
	 */
	public function test_only_published_address_changes_count(): void {
		$draft = self::factory()->post->create(
			array(
				'post_name'   => 'draft-one',
				'post_status' => 'draft',
			)
		);
		wp_update_post(
			array(
				'ID'        => $draft,
				'post_name' => 'draft-two',
			)
		);
		$post = $this->published( 'stays' );
		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'New title, same address',
			)
		);
		$this->assertSame( array(), $this->rows() );

		update_option( RedirectsSettings::OPTION, array( 'auto_redirects' => false ) );
		wp_update_post(
			array(
				'ID'        => $post,
				'post_name' => 'moved',
			)
		);
		$this->assertSame( array(), $this->rows() );
	}

	/**
	 * A page moved under another parent redirects, and so do its published children.
	 *
	 * @covers TC-CORE-022b
	 */
	public function test_parent_change_moves_children_too(): void {
		$about   = $this->published( 'about', array( 'post_type' => 'page' ) );
		$company = $this->published( 'company', array( 'post_type' => 'page' ) );
		$team    = $this->published(
			'team',
			array(
				'post_type'   => 'page',
				'post_parent' => $about,
			)
		);
		$leaders = $this->published(
			'leaders',
			array(
				'post_type'   => 'page',
				'post_parent' => $team,
			)
		);

		wp_update_post(
			array(
				'ID'          => $team,
				'post_parent' => $company,
			)
		);

		$this->assertSame( array( 301, $this->url( '/company/team/' ) ), $this->follow( '/about/team/' ) );
		$this->assertSame( array( 301, $this->url( '/company/team/leaders/' ) ), $this->follow( '/about/team/leaders/' ) );
		$this->assertSame( $leaders, $this->service()->match_row( '/about/team/leaders/' )['target_post_id'] );
	}

	/**
	 * EditorialOrbit's own saves go through `wp_update_post()` too: a slug change made by
	 * publishing an update redirects the same way.
	 *
	 * @covers TC-CORE-022a
	 */
	public function test_slug_change_through_the_rest_api_redirects(): void {
		$post = $this->published( 'from-rest' );
		wp_set_current_user( $this->people['editor'] );

		$request = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $post );
		$request->set_param( 'slug', 'to-rest' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 301, $this->url( '/to-rest/' ) ), $this->follow( '/from-rest/' ) );
	}

	/**
	 * A → B then B → C leaves A → C; an automatic redirect collapses addresses that pointed
	 * at the old address.
	 *
	 * @covers TC-CORE-022c
	 */
	public function test_chains_collapse(): void {
		$a = $this->service()->create(
			array(
				'source'     => '/a/',
				'target_url' => '/b/',
			),
			1
		);
		$this->service()->create(
			array(
				'source'     => '/b/',
				'target_url' => '/c/',
			),
			1
		);
		$this->assertSame( '/c/', $this->service()->repository()->find( $a['id'] )['target_url'], 'Older redirects to B now go to C.' );

		$d = $this->service()->create(
			array(
				'source'     => '/d/',
				'target_url' => '/a/',
			),
			1
		);
		$this->assertSame( '/c/', $d['target_url'], 'A new redirect to A goes to the end of the chain.' );

		$post  = $this->published( 'old-name' );
		$links = $this->service()->create(
			array(
				'source'     => '/promo/',
				'target_url' => '/old-name/',
			),
			1
		);
		wp_update_post(
			array(
				'ID'        => $post,
				'post_name' => 'new-name',
			)
		);
		$after = $this->service()->repository()->find( $links['id'] );
		$this->assertSame( 'post', $after['target_type'] );
		$this->assertSame( $post, $after['target_post_id'] );
		$this->assertSame( array( 301, $this->url( '/new-name/' ) ), $this->follow( '/promo/' ) );
	}

	/**
	 * A redirect to itself, or one closing a loop, is refused; changing a slug back removes the
	 * automatic redirect from the address that is live again.
	 *
	 * @covers TC-CORE-022d
	 */
	public function test_loops_are_refused(): void {
		foreach ( array( '/same/', '/SAME' ) as $target ) {
			try {
				$this->service()->create(
					array(
						'source'     => '/same/',
						'target_url' => $target,
					),
					1
				);
				$this->fail( 'A redirect to itself was saved.' );
			} catch ( RestError $error ) {
				$this->assertSame( 'eorb_redirect_loop', $error->error_code() );
				$this->assertSame( 409, $error->status() );
			}
		}

		$this->service()->create(
			array(
				'source'     => '/x/',
				'target_url' => '/y/',
			),
			1
		);
		try {
			$this->service()->create(
				array(
					'source'     => '/y/',
					'target_url' => '/x/',
				),
				1
			);
			$this->fail( 'A loop was saved.' );
		} catch ( RestError $error ) {
			$this->assertSame( 'eorb_redirect_loop', $error->error_code() );
		}

		$post = $this->published( 'first' );
		wp_update_post(
			array(
				'ID'        => $post,
				'post_name' => 'second',
			)
		);
		wp_update_post(
			array(
				'ID'        => $post,
				'post_name' => 'first',
			)
		);
		$this->assertNull( $this->follow( '/first/' ), 'The live address is not redirected.' );
		$this->assertSame( array( 301, $this->url( '/first/' ) ), $this->follow( '/second/' ) );
		$this->assertSame( array( '/second/' ), array_column( wp_list_filter( $this->rows(), array( 'origin' => 'auto' ) ), 'source_path' ) );
	}

	/**
	 * A target post that stops being published is flagged and not followed; publishing it
	 * again clears the flag.
	 *
	 * @covers TC-CORE-022e
	 */
	public function test_unpublished_target_is_flagged(): void {
		$post = $this->published( 'guide' );
		$row  = $this->service()->create(
			array(
				'source'         => '/old-guide/',
				'target_type'    => 'post',
				'target_post_id' => $post,
			),
			1
		);
		$this->assertSame( array( 301, $this->url( '/guide/' ) ), $this->follow( '/old-guide/' ) );

		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'draft',
			)
		);
		$this->assertTrue( $this->service()->repository()->find( $row['id'] )['target_missing'] );
		$this->assertNull( $this->follow( '/old-guide/' ), 'No redirect to a page that would 404.' );
		$this->assertSame( 1, $this->service()->repository()->counts()['attention'] );

		GateGuard::allow( $post, static fn() => wp_publish_post( $post ) );
		$this->assertFalse( $this->service()->repository()->find( $row['id'] )['target_missing'] );

		wp_trash_post( $post );
		$this->assertTrue( $this->service()->repository()->find( $row['id'] )['target_missing'] );
		wp_delete_post( $post, true );
		$this->assertTrue( $this->service()->repository()->find( $row['id'] )['target_missing'] );
	}
}
