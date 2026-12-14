<?php
/**
 * "Pause all publishing" (M2-T43, EO-HUB-016, R45c).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Modules\Workflows\Gate\GateResult;
use EditorialOrbit\Modules\Sites\Jobs\SiteJobs;
use EditorialOrbit\Modules\Sites\Targets\PublishTarget;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use WP_Post;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON.

/**
 * Scope (R45c): only what EditorialOrbit sends. Pushes to other sites wait in
 * `eorb_settings_sites.waiting`; on this site the approval check refuses publishing and
 * scheduling of managed posts (`publishing_paused`), and a managed post whose scheduled time
 * comes while paused stays scheduled (its WordPress cron run is held and remembered in
 * `waiting_posts`). Detached and unmanaged posts publish as usual.
 *
 * Resuming re-queues waiting pushes in order; a push or post whose time has passed is listed in
 * `overdue` and waits until someone confirms it, task by task (`resume_overdue`).
 */
class Pause {

	public const REASON = 'publishing_paused';

	/**
	 * Build the switch.
	 *
	 * @param SitesSettings           $settings Settings.
	 * @param PublishTargetRepository $targets  Targets.
	 * @param TaskRepository          $tasks    Tasks.
	 * @param ContentRepository|null  $contents Editor content (managed or detached).
	 * @param ActivityLogger|null     $activity Activity log.
	 * @param JobScheduler|null       $jobs     Jobs.
	 * @param Notifier|null           $notifier Notifications.
	 */
	public function __construct(
		private SitesSettings $settings,
		private PublishTargetRepository $targets,
		private TaskRepository $tasks,
		private ?ContentRepository $contents = null,
		private ?ActivityLogger $activity = null,
		private ?JobScheduler $jobs = null,
		private ?Notifier $notifier = null
	) {
	}

	/**
	 * `GET /sites/pause`: the banner's data.
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		$paused = $this->settings->paused();
		$user   = $paused['by'] > 0 ? get_userdata( $paused['by'] ) : false;

		return array(
			'paused'    => $paused['on'],
			'paused_by' => $paused['on'] && false !== $user ? array(
				'id'   => $user->ID,
				'name' => $user->display_name,
			) : null,
			'paused_at' => $paused['on'] && null !== $paused['at'] ? (string) Dates::to_iso( $paused['at'] ) : null,
			'reason'    => $paused['on'] ? $paused['reason'] : '',
			'scope'     => 'eorb_managed',
			'waiting'   => count( $this->settings->waiting() ) + count( $this->waiting_posts() ),
		);
	}

	/**
	 * `PUT /sites/pause`.
	 *
	 * @param bool   $paused         On or off.
	 * @param int    $user_id        Who.
	 * @param string $reason         Why (shown in the banner).
	 * @param array  $resume_overdue Tasks whose late pushes may go now.
	 * @phpstan-param list<int> $resume_overdue
	 * @return array<string, mixed> state() plus `{queued, overdue}`.
	 * @throws RestError `400`.
	 */
	public function set( bool $paused, int $user_id, string $reason, array $resume_overdue ): array {
		$current = $this->settings->paused();
		$queued  = 0;
		$overdue = array();

		if ( $paused && ! $current['on'] ) {
			$this->settings->update(
				array(
					'paused' => array(
						'on'     => true,
						'by'     => $user_id,
						'at'     => gmdate( 'Y-m-d H:i:s' ),
						'reason' => mb_substr( sanitize_text_field( $reason ), 0, 200 ),
					),
				)
			);
			$this->changed( true, $user_id, $reason );
		} elseif ( ! $paused && $current['on'] ) {
			$this->settings->update( array( 'paused' => array( 'on' => false ) ) );
			$result  = $this->resume( $resume_overdue );
			$queued  = $result['queued'];
			$overdue = $result['overdue'];
			$this->changed( false, $user_id, '' );
		} elseif ( ! $paused && array() !== $resume_overdue ) {
			$result  = $this->resume( $resume_overdue );
			$queued  = $result['queued'];
			$overdue = $result['overdue'];
		}

		return $this->state() + array(
			'queued'  => $queued,
			'overdue' => $overdue,
		);
	}

	/**
	 * Send what waited, in order; hold what is late until confirmed (`eorb_publish_resume`).
	 *
	 * @param array $confirmed Task IDs confirmed for late pushes.
	 * @phpstan-param list<int> $confirmed
	 * @return array{queued: int, overdue: list<array{task_id: int, target_id: int|null, title: string}>}
	 */
	public function resume( array $confirmed = array() ): array {
		if ( $this->settings->is_paused() ) {
			return array(
				'queued'  => 0,
				'overdue' => array(),
			);
		}

		$queued  = 0;
		$overdue = array();
		$keep    = array();
		foreach ( $this->settings->waiting() as $target_id ) {
			$target = $this->targets->find( $target_id );
			if ( null === $target || PublishTarget::REMOVED === $target->status ) {
				continue;
			}
			$late = $this->is_late( $target );
			if ( $late && ! in_array( $target->task_id, $confirmed, true ) ) {
				$keep[]    = $target_id;
				$task      = $this->tasks->get( $target->task_id );
				$overdue[] = array(
					'task_id'   => $target->task_id,
					'target_id' => $target->id,
					'title'     => null === $task ? '' : $task->display_title(),
				);
				continue;
			}
			if ( null !== $this->jobs ) {
				SiteJobs::push( $this->jobs, $target->id, 'upsert' );
				++$queued;
			}
		}
		$this->settings->set_waiting( $keep );

		$keep_posts = array();
		foreach ( $this->waiting_posts() as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof WP_Post || 'future' !== $post->post_status ) {
				continue;
			}
			$time = (int) strtotime( $post->post_date_gmt . ' UTC' );
			$task = $this->tasks->find_by_post( $post_id );
			if ( $time <= time() && ( null === $task || ! in_array( $task->id, $confirmed, true ) ) ) {
				$keep_posts[] = $post_id;
				$overdue[]    = array(
					'task_id'   => null === $task ? 0 : $task->id,
					'target_id' => null,
					'title'     => null === $task ? get_the_title( $post ) : $task->display_title(),
				);
				continue;
			}
			if ( $time <= time() ) {
				check_and_publish_future_post( $post );
			} else {
				wp_clear_scheduled_hook( 'publish_future_post', array( $post_id ) );
				wp_schedule_single_event( $time, 'publish_future_post', array( $post_id ) );
			}
			++$queued;
		}
		$this->settings->update( array( 'waiting_posts' => $keep_posts ) );

		return array(
			'queued'  => $queued,
			'overdue' => $overdue,
		);
	}

	/**
	 * `eorb_gate_check`: while paused, managed posts on this site can't be published or
	 * scheduled; detached and unmanaged ones can (R45c).
	 *
	 * @param mixed $result The result so far.
	 * @param mixed $post   The post.
	 * @return mixed
	 */
	public function filter_gate_check( $result, $post = null ) {
		if ( ! $result instanceof GateResult || ! $result->applies || ! $this->settings->is_paused() || ! $post instanceof WP_Post || ! $this->is_managed( $post ) ) {
			return $result;
		}

		return $result->with_reason( self::REASON, __( 'Publishing is paused for EditorialOrbit content.', 'editorialorbit' ) );
	}

	/**
	 * `publish_future_post` priority 1: while paused, a managed post's scheduled time is held
	 * (WordPress's run is skipped and remembered) instead of being refused.
	 *
	 * @param mixed $post_id Post.
	 */
	public function hold_future_post( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( ! $this->settings->is_paused() || ! $post instanceof WP_Post || 'future' !== $post->post_status || ! $this->is_managed( $post ) ) {
			return;
		}

		remove_action( 'publish_future_post', 'check_and_publish_future_post', 10 );
		add_action( 'publish_future_post', array( self::class, 'restore_core_action' ), 11 );

		$waiting = $this->waiting_posts();
		if ( ! in_array( $post->ID, $waiting, true ) ) {
			$waiting[] = $post->ID;
			$this->settings->update( array( 'waiting_posts' => $waiting ) );
		}
	}

	/**
	 * Put WordPress's own scheduled-publishing callback back after a held run.
	 */
	public static function restore_core_action(): void {
		remove_action( 'publish_future_post', array( self::class, 'restore_core_action' ), 11 );
		add_action( 'publish_future_post', 'check_and_publish_future_post', 10, 1 );
	}

	/**
	 * Managed posts on this site held while paused.
	 *
	 * @return list<int>
	 */
	public function waiting_posts(): array {
		$stored = $this->settings->all()['waiting_posts'] ?? array();

		return is_array( $stored ) ? array_values( array_unique( array_filter( array_map( 'intval', $stored ) ) ) ) : array();
	}

	/**
	 * Whether a post is EditorialOrbit-managed (it has a task and isn't detached).
	 *
	 * @param WP_Post $post Post.
	 */
	private function is_managed( WP_Post $post ): bool {
		$task = $post->ID > 0 ? $this->tasks->find_by_post( $post->ID ) : null;
		if ( null === $task ) {
			return false;
		}
		$content = null === $this->contents ? null : $this->contents->find_by_task( $task->id );

		return null === $content || ! $content->is_detached();
	}

	/**
	 * Whether a waiting push's time passed (its own, or the scheduled post's on this site).
	 *
	 * @param PublishTarget $target Target.
	 */
	private function is_late( PublishTarget $target ): bool {
		$own = $target->overrides['scheduled_at'] ?? null;
		if ( is_string( $own ) && false !== strtotime( $own ) ) {
			return strtotime( $own ) <= time();
		}
		$task = $this->tasks->get( $target->task_id );
		$post = null === $task || null === $task->post_id ? null : get_post( $task->post_id );
		if ( $post instanceof WP_Post && in_array( $post->post_status, array( 'future', 'publish' ), true ) && '0000-00-00 00:00:00' !== $post->post_date_gmt ) {
			return strtotime( $post->post_date_gmt . ' UTC' ) <= time() && 'future' === $post->post_status;
		}

		return false;
	}

	/**
	 * Log, alert and announce a change.
	 *
	 * @param bool   $paused  New state.
	 * @param int    $user_id Who.
	 * @param string $reason  Why.
	 */
	private function changed( bool $paused, int $user_id, string $reason ): void {
		$this->activity?->log(
			$paused ? 'publishing.paused' : 'publishing.resumed',
			'settings',
			0,
			array(
				'actor_id' => $user_id,
				'meta'     => array( 'reason' => $reason ),
			)
		);

		if ( null !== $this->notifier ) {
			$user = get_userdata( $user_id );
			$name = false === $user ? __( 'Someone', 'editorialorbit' ) : $user->display_name;
			$this->notifier->notify(
				'publishing_paused',
				$this->notifier->users_with_capability( 'eorb_manage_integrations' ),
				array(
					'actor_id'   => $user_id,
					'capability' => 'eorb_manage_integrations',
					'link'       => 'admin.php?page=eorb-settings&tab=sites',
					'vars'       => array(
						'change'  => $paused ? __( 'paused all publishing', 'editorialorbit' ) : __( 'resumed publishing', 'editorialorbit' ),
						'title'   => $paused ? __( 'Publishing is paused', 'editorialorbit' ) : __( 'Publishing resumed', 'editorialorbit' ),
						'details' => $paused
							/* translators: 1: person, 2: reason. */
							? sprintf( __( '%1$s paused publishing for EditorialOrbit content. %2$s', 'editorialorbit' ), $name, $reason )
							/* translators: %s: person. */
							: sprintf( __( '%s resumed publishing. Waiting posts go out in order.', 'editorialorbit' ), $name ),
					),
				)
			);
		}

		/**
		 * Fires when "Pause all publishing" changes (R45c).
		 *
		 * @param bool $paused  Whether publishing is now paused.
		 * @param int  $user_id Who changed it.
		 */
		do_action( 'eorb_publishing_paused', $paused, $user_id );
	}
}
