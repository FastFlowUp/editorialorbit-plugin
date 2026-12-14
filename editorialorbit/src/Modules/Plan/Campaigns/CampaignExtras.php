<?php
/**
 * Following a campaign, and the `watchers` and `attachments` includes of `GET /campaigns/{id}`
 * (EO-PLAN-028, EO-PLAN-036, M1-T105).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Modules\Plan\Attachments\AttachmentService;
use EditorialOrbit\Modules\Plan\Watchers\WatcherRepository;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Campaign watchers live in the free plugin's `eorb_watchers` with `object_type = campaign`.
 * Stopping keeps an `off` row, as for tasks. Following a campaign is not logged in its
 * History (the task log records `task.watched`; the campaign list of actions has no such
 * entry). Fires `eorb_task_watched` with `object_type = campaign`, as documented there.
 */
class CampaignExtras {

	public const OBJECT_TYPE = 'campaign';

	/**
	 * Watcher storage.
	 *
	 * @var WatcherRepository
	 */
	private WatcherRepository $watchers;

	/**
	 * Attachment rules (free plugin).
	 *
	 * @var AttachmentService
	 */
	private AttachmentService $attachments;

	/**
	 * Build the service.
	 *
	 * @param WatcherRepository $watchers    Watcher storage.
	 * @param AttachmentService $attachments Attachment rules.
	 */
	public function __construct( WatcherRepository $watchers, AttachmentService $attachments ) {
		$this->watchers    = $watchers;
		$this->attachments = $attachments;
	}

	/**
	 * Start following (`PUT /campaigns/{id}/watch`).
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $user_id     User.
	 * @return array{watching: bool, watcher_count: int}
	 */
	public function watch( int $campaign_id, int $user_id ): array {
		$source = $this->watchers->source( self::OBJECT_TYPE, $campaign_id, $user_id );
		if ( WatcherRepository::SOURCE_MANUAL !== $source && WatcherRepository::SOURCE_AUTO !== $source ) {
			$this->watchers->set( self::OBJECT_TYPE, $campaign_id, $user_id, WatcherRepository::SOURCE_MANUAL );
			self::announce( $campaign_id, $user_id, true, WatcherRepository::SOURCE_MANUAL );
		}

		return $this->state( $campaign_id, $user_id );
	}

	/**
	 * Stop following (`DELETE /campaigns/{id}/watch`), stored as `off`.
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $user_id     User.
	 * @return array{watching: bool, watcher_count: int}
	 */
	public function unwatch( int $campaign_id, int $user_id ): array {
		$source = $this->watchers->source( self::OBJECT_TYPE, $campaign_id, $user_id );
		if ( WatcherRepository::SOURCE_OFF !== $source ) {
			$this->watchers->set( self::OBJECT_TYPE, $campaign_id, $user_id, WatcherRepository::SOURCE_OFF );
			if ( null !== $source ) {
				self::announce( $campaign_id, $user_id, false, WatcherRepository::SOURCE_OFF );
			}
		}

		return $this->state( $campaign_id, $user_id );
	}

	/**
	 * Whether the user follows the campaign, and how many do.
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $user_id     User.
	 * @return array{watching: bool, watcher_count: int}
	 */
	public function state( int $campaign_id, int $user_id ): array {
		$source = $this->watchers->source( self::OBJECT_TYPE, $campaign_id, $user_id );

		return array(
			'watching'      => WatcherRepository::SOURCE_MANUAL === $source || WatcherRepository::SOURCE_AUTO === $source,
			'watcher_count' => $this->watchers->count( self::OBJECT_TYPE, $campaign_id ),
		);
	}

	/**
	 * The followers who can still view the campaign: `[{id, name, avatar, source}]`.
	 *
	 * @param int $campaign_id Campaign.
	 * @return list<array{id: int, name: string, avatar: string, source: string}>
	 */
	public function watchers( int $campaign_id ): array {
		$list = array();
		foreach ( $this->watchers->watchers( self::OBJECT_TYPE, $campaign_id ) as $user_id => $source ) {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof WP_User || ! user_can( $user, MetaCaps::VIEW_CAMPAIGN, $campaign_id ) ) {
				continue;
			}
			$list[] = array(
				'id'     => $user->ID,
				'name'   => $user->display_name,
				'avatar' => (string) get_avatar_url( $user->ID ),
				'source' => $source,
			);
		}

		return $list;
	}

	/**
	 * The campaign's files (`include[]=attachments`).
	 *
	 * @param int $campaign_id Campaign.
	 * @return list<array<string, mixed>>
	 */
	public function attachments( int $campaign_id ): array {
		return $this->attachments->list( self::OBJECT_TYPE, $campaign_id );
	}

	/**
	 * Fill `include[]=watchers` (`watchers`, `watching`, `watcher_count`) and
	 * `include[]=attachments` of a campaign shape.
	 *
	 * @param array<string, mixed> $data        Campaign shape.
	 * @param int                  $campaign_id Campaign.
	 * @param array                $includes    Requested includes.
	 * @phpstan-param list<string> $includes
	 * @return array<string, mixed>
	 */
	public function add_includes( array $data, int $campaign_id, array $includes ): array {
		if ( in_array( 'watchers', $includes, true ) ) {
			$data['watchers'] = $this->watchers( $campaign_id );
			$data            += $this->state( $campaign_id, get_current_user_id() );
		}
		if ( in_array( 'attachments', $includes, true ) ) {
			$data['attachments'] = $this->attachments( $campaign_id );
		}

		return $data;
	}

	/**
	 * Fire `eorb_task_watched` for a campaign.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param int    $user_id     User.
	 * @param bool   $watching    Whether the user now follows.
	 * @param string $source      `manual` or `off`.
	 */
	private static function announce( int $campaign_id, int $user_id, bool $watching, string $source ): void {
		/** This action is documented in the free plugin's WatchService::announce(). */
		do_action( 'eorb_task_watched', self::OBJECT_TYPE, $campaign_id, $user_id, $watching, $source );
	}
}
