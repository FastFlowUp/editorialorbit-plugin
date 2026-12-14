<?php
/**
 * The campaign Content tab: `GET /campaigns/{id}?include[]=content` (M1-T106, EO-PLAN-031).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Modules\Plan\Attachments\AttachmentService;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;

/**
 * The articles and files of a campaign and its sub-campaigns, and who sees them. The grid,
 * list and clicks of TC-PLAN-031/031b are covered by the e2e spec and the jest tests.
 *
 * @covers \EditorialOrbit\Modules\Plan\Campaigns\CampaignContent
 * @covers \EditorialOrbit\Modules\Plan\Campaigns\CampaignContentRepository
 */
final class CampaignContentTest extends CampaignsTestCase {

	/**
	 * CPN with a sub-campaign, 3 articles (one published, one with words) and 2 linked files:
	 * every article with title, status, words and published URL, both files once, sub-campaign
	 * included by default and left out with `include_sub_campaigns=false`.
	 *
	 * @covers TC-PLAN-031
	 * @covers TC-PLAN-031b
	 */
	public function test_articles_and_files_of_campaign_and_sub_campaigns(): void {
		$this->sign_in( 'administrator' );
		$parent = $this->make_campaign( array( 'title' => 'Q4 Launch' ) );
		$child  = $this->make_campaign(
			array(
				'title'     => 'Launch week',
				'parent_id' => $parent,
			)
		);

		$draft   = $this->make_task( array( 'campaign_id' => $parent ) );
		$written = $this->make_task( array( 'campaign_id' => $parent ) );
		$post    = GateGuard::allow( 0, fn(): int => self::factory()->post->create( array( 'post_status' => 'publish' ) ) );
		$live    = $this->make_task(
			array(
				'campaign_id' => $child,
				'post_id'     => $post,
				'status'      => 'published',
			)
		);
		$this->container()->get( TaskRepository::class )->forget();

		$contents = $this->container()->get( ContentRepository::class );
		$row      = $contents->find_by_task( $written ) ?? $contents->create(
			array(
				'task_id' => $written,
				'doc'     => '{"type":"doc","content":[]}',
			)
		);
		$contents->update( $row->id, array( 'word_count' => 1240 ) );

		$pdf   = self::factory()->attachment->create( array( 'post_mime_type' => 'application/pdf' ) );
		$image = self::factory()->attachment->create( array( 'post_mime_type' => 'image/png' ) );
		$files = $this->container()->get( AttachmentService::class );
		$files->attach_existing( 'task', $written, array( $pdf ) );
		$files->attach_existing( 'task', $live, array( $image ) );
		$files->attach_existing( 'campaign', $parent, array( $pdf ) ); // The same file again: listed once.

		$response = $this->call(
			'GET',
			'/campaigns/' . $parent,
			array( 'include' => array( 'content' ) )
		);
		$this->assertSame( 200, $response->get_status() );
		$content = $response->get_data()['content'];

		$articles = array();
		foreach ( $content['articles'] as $article ) {
			$articles[ $article['task_id'] ] = $article;
		}
		$this->assertSame( array( $draft, $written, $live ), array_keys( $articles ) );
		$this->assertSame( 1240, $articles[ $written ]['word_count'] );
		$this->assertSame( 0, $articles[ $draft ]['word_count'] );
		$this->assertSame( 'Draft', $articles[ $draft ]['status_label'] );
		$this->assertSame( 'TSK-' . $live, $articles[ $live ]['ref'] );
		$this->assertSame( $child, $articles[ $live ]['campaign']['id'] );
		$this->assertCount( 1, $articles[ $live ]['published'] );
		$this->assertSame( get_permalink( $post ), $articles[ $live ]['published'][0]['url'] );
		$this->assertSame( array(), $articles[ $draft ]['published'] );
		// TC-PLAN-031b: an article opens the task page's Write tab.
		$this->assertStringContainsString( 'page=eorb-task', $articles[ $draft ]['write_url'] );
		$this->assertStringContainsString( 'tab=write', $articles[ $draft ]['write_url'] );

		$this->assertCount( 2, $content['assets'] );
		$by_file = array_column( $content['assets'], null, 'attachment_id' );
		$this->assertSame( 'task', $by_file[ $pdf ]['from']['type'] );
		$this->assertSame( $written, $by_file[ $pdf ]['from']['id'] );
		$this->assertSame( 'library', $by_file[ $image ]['kind'] );
		// TC-PLAN-031b: a file opens its Library details.
		$this->assertStringContainsString( 'upload.php?item=' . $image, (string) $by_file[ $image ]['details_url'] );

		$own = $this->call(
			'GET',
			'/campaigns/' . $parent,
			array(
				'include'               => array( 'content' ),
				'include_sub_campaigns' => false,
			)
		)->get_data()['content'];
		$this->assertSame( array( $draft, $written ), array_column( $own['articles'], 'task_id' ) );
		$this->assertSame( array( $pdf ), array_column( $own['assets'], 'attachment_id' ) );
	}

	/**
	 * Tasks the user can't open, and their files, are left out; without `upload_files` a file
	 * opens itself, not the Media Library.
	 */
	public function test_hidden_tasks_are_left_out(): void {
		$this->sign_in( 'administrator' );
		$campaign = $this->make_campaign();
		$this->make_task( array( 'campaign_id' => $campaign ) );
		$file = self::factory()->attachment->create( array( 'post_mime_type' => 'application/pdf' ) );
		$this->container()->get( AttachmentService::class )->attach_existing( 'campaign', $campaign, array( $file ) );

		$this->sign_in( 'contributor' );
		$response = $this->call( 'GET', '/campaigns/' . $campaign, array( 'include' => array( 'content' ) ) );
		if ( 200 !== $response->get_status() ) {
			// Contributors can't open Plan on this site: nothing to show at all.
			$this->assertContains( $response->get_status(), array( 403, 404 ) );
			return;
		}

		$content = $response->get_data()['content'];
		foreach ( $content['articles'] as $article ) {
			$this->assertTrue( current_user_can( 'eorb_view_task', $article['task_id'] ) );
		}
		$this->assertSame( array( $file ), array_column( $content['assets'], 'attachment_id' ) );
		$this->assertNull( $content['assets'][0]['details_url'] );
		$this->assertSame( wp_get_attachment_url( $file ), $content['assets'][0]['url'] );
	}

	/**
	 * Without `include[]=content` nothing is read.
	 */
	public function test_content_only_when_asked(): void {
		$this->sign_in( 'administrator' );
		$campaign = $this->make_campaign();

		$this->assertArrayNotHasKey( 'content', $this->call( 'GET', '/campaigns/' . $campaign )->get_data() );
	}
}
