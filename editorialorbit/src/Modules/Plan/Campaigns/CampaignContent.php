<?php
/**
 * The campaign Content tab (EO-PLAN-031, M1-T106): `GET /campaigns/{id}?include[]=content`.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Url;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * `content = {articles[], assets[]}`:
 * - one article per task the user can view (Stage 1 has one primary article per task, R42):
 *   title, status, words (`eorb_contents.word_count`), its post and where it is published
 *   (`published[{site, name, url}]`, this site only until the Sites module, M2), a thumbnail
 *   (the featured image) and `write_url`, the task page's Write tab;
 * - every file attached to or linked from those tasks and from the campaigns themselves, once
 *   per Media Library item, with where it comes from (`from {type, id, ref, title}`) and
 *   `details_url` (Library asset details, `upload.php?item={id}`, for people who can upload).
 *
 * The tasks are the same as the Tasks tab's: the campaign's own and, unless
 * `include_sub_campaigns=false`, those of every sub-campaign, primary or linked, each once.
 */
class CampaignContent {

	/**
	 * Build the service.
	 *
	 * @param CampaignRepository        $campaigns Campaign storage.
	 * @param CampaignContentRepository $content   Articles and files.
	 * @param TaskRepository            $tasks     Task storage.
	 * @param StatusRegistry            $statuses  Status names.
	 */
	public function __construct(
		private CampaignRepository $campaigns,
		private CampaignContentRepository $content,
		private TaskRepository $tasks,
		private StatusRegistry $statuses
	) {}

	/**
	 * The Content tab of a campaign.
	 *
	 * @param Campaign $campaign The campaign.
	 * @param bool     $subs     Include sub-campaigns.
	 * @return array{articles: list<array<string, mixed>>, assets: list<array<string, mixed>>}
	 */
	public function for_campaign( Campaign $campaign, bool $subs ): array {
		$ids = array( $campaign->id );
		if ( $subs ) {
			$ids = array_merge( $ids, $this->campaigns->descendant_ids( $campaign ) );
		}
		$ids = array_values( array_filter( $ids, static fn( int $id ): bool => $id === $campaign->id || current_user_can( 'eorb_manage_campaigns' ) || current_user_can( MetaCaps::VIEW_CAMPAIGN, $id ) ) );

		$campaign_by_id = array();
		foreach ( $this->campaigns->get_many( $ids ) as $item ) {
			$campaign_by_id[ $item->id ] = $item;
		}

		// Which campaign each task is listed under: its primary one when that is in scope.
		$task_campaign = array();
		foreach ( $this->campaigns->task_rows( $ids ) as $row ) {
			if ( ! isset( $task_campaign[ $row['task_id'] ] ) || $row['campaign_id'] === $campaign->id ) {
				$task_campaign[ $row['task_id'] ] = $row['campaign_id'];
			}
		}

		$edit_all = current_user_can( 'eorb_edit_all_tasks' );
		$visible  = array();
		foreach ( $this->tasks->get_many( array_keys( $task_campaign ) ) as $task ) {
			if ( $task instanceof Task && ( $edit_all || current_user_can( MetaCaps::VIEW_TASK, $task->id ) ) ) {
				$visible[ $task->id ] = $task;
			}
		}

		$rows     = $this->content->articles( array_keys( $visible ) );
		$site     = (string) get_bloginfo( 'name' );
		$articles = array();
		foreach ( $visible as $task ) {
			$home       = null !== $task->campaign_id && isset( $campaign_by_id[ $task->campaign_id ] ) ? $task->campaign_id : ( $task_campaign[ $task->id ] ?? $campaign->id );
			$articles[] = $this->article( $task, $rows[ $task->id ] ?? null, $campaign_by_id[ $home ] ?? $campaign, $site );
		}

		return array(
			'articles' => $articles,
			'assets'   => $this->assets( $visible, $campaign_by_id ),
		);
	}

	/**
	 * One article.
	 *
	 * @param Task                      $task     The task.
	 * @param array<string, mixed>|null $row      Its editor content, if any.
	 * @param Campaign                  $campaign The campaign it is listed under.
	 * @param string                    $site     This site's name.
	 * @return array<string, mixed>
	 */
	private function article( Task $task, ?array $row, Campaign $campaign, string $site ): array {
		$post_id = $task->post_id ?? ( null === $row || ! is_int( $row['post_id'] ?? null ) ? null : $row['post_id'] );
		$post    = null === $post_id ? null : get_post( $post_id );
		$post    = $post instanceof WP_Post ? $post : null;

		$published = array();
		if ( null !== $post && 'publish' === $post->post_status ) {
			$url = get_permalink( $post );
			if ( is_string( $url ) && '' !== $url ) {
				$published[] = array(
					'site' => 'this',
					'name' => $site,
					'url'  => $url,
				);
			}
		}

		$image = null === $row || ! is_int( $row['featured_image_id'] ?? null ) ? 0 : $row['featured_image_id'];
		if ( 0 === $image && null !== $post ) {
			$image = (int) get_post_thumbnail_id( $post );
		}
		$thumb = $image > 0 ? wp_get_attachment_image_url( $image, 'medium' ) : false;

		return array(
			'task_id'      => $task->id,
			'ref'          => $task->ref(),
			'title'        => $task->display_title(),
			'status'       => $task->status,
			'status_label' => $this->statuses->label( $task->status, $task->is_sent_back ),
			'is_sent_back' => $task->is_sent_back,
			'campaign'     => array(
				'id'    => $campaign->id,
				'ref'   => $campaign->ref(),
				'title' => $campaign->title,
			),
			'word_count'   => null === $row ? 0 : (int) $row['word_count'],
			'post_id'      => $post?->ID,
			'published'    => $published,
			'thumb'        => is_string( $thumb ) ? $thumb : '',
			'updated_at'   => Dates::to_iso( null === $row ? $task->updated_at : (string) $row['updated_at'] ),
			'write_url'    => Url::task( $task->id, 'write' ),
		);
	}

	/**
	 * The files of the tasks and campaigns, once per Media Library item.
	 *
	 * @param array<int, Task>     $tasks     Visible tasks by ID.
	 * @param array<int, Campaign> $campaigns Campaigns in scope by ID.
	 * @return list<array<string, mixed>>
	 */
	private function assets( array $tasks, array $campaigns ): array {
		$rows = array_merge(
			$this->content->files( 'task', array_keys( $tasks ) ),
			$this->content->files( 'campaign', array_keys( $campaigns ) )
		);

		$details = current_user_can( 'upload_files' );
		$seen    = array();
		$out     = array();
		foreach ( $rows as $row ) {
			$id = $row['attachment_id'];
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
				continue;
			}
			$seen[ $id ] = true;

			if ( 'task' === $row['object_type'] ) {
				$task = $tasks[ $row['object_id'] ] ?? null;
				$from = null === $task ? null : array(
					'type'  => 'task',
					'id'    => $task->id,
					'ref'   => $task->ref(),
					'title' => $task->display_title(),
				);
			} else {
				$owner = $campaigns[ $row['object_id'] ] ?? null;
				$from  = null === $owner ? null : array(
					'type'  => 'campaign',
					'id'    => $owner->id,
					'ref'   => $owner->ref(),
					'title' => $owner->title,
				);
			}

			$thumb = wp_attachment_is_image( $id ) ? wp_get_attachment_image_url( $id, 'medium' ) : wp_mime_type_icon( $id );
			$out[] = array(
				'id'            => $row['id'],
				'attachment_id' => $id,
				'kind'          => $row['kind'],
				'title'         => get_the_title( $post ),
				'mime'          => (string) $post->post_mime_type,
				'is_image'      => wp_attachment_is_image( $id ),
				'thumb'         => is_string( $thumb ) ? $thumb : '',
				'url'           => (string) wp_get_attachment_url( $id ),
				'details_url'   => $details ? add_query_arg( 'item', $id, admin_url( 'upload.php' ) ) : null,
				'from'          => $from,
				'created_at'    => Dates::to_iso( $row['created_at'] ),
			);
		}

		return $out;
	}
}
