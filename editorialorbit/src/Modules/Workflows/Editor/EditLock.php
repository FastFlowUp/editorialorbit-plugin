<?php
/**
 * The soft edit lock of a task's content (M1-T80, EO-WF-024 AC4; data-model.md `editing_*`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use Closure;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;

defined( 'ABSPATH' ) || exit;

/**
 * One person edits a task's text at a time; everyone else who opens the Write tab reads along.
 *
 * - The Write tab sends a heartbeat (`POST /tasks/{id}/content/lock`) every 30 s while it is
 *   open and editable. The first heartbeat takes the lock when nobody holds it, or when the
 *   holder's last heartbeat is older than 60 s (a closed tab or a lost connection).
 * - Anyone else gets the holder back and their canvas stays read-only ("Ana is editing");
 *   their heartbeats take the lock as soon as it is free. "Take over" (`take_over: true`)
 *   takes it from the holder at once; the holder's next heartbeat finds that out.
 * - Leaving the tab releases it (`DELETE /tasks/{id}/content/lock`).
 * - The lock is soft: saves don't check it. A save from a stale version still answers
 *   `409 eorb_conflict` (expected_version), so nothing is overwritten silently.
 * - Who else has the tab open is kept for 60 s per heartbeat in a transient, so the holder
 *   also sees who is reading along (`others`).
 */
final class EditLock {

	/**
	 * Seconds between heartbeats (rest-api.md: every 30 s).
	 */
	public const HEARTBEAT_SECONDS = 30;

	/**
	 * Seconds a heartbeat counts (data-model.md `editing_*`: expires after 60 s).
	 */
	public const EXPIRES_SECONDS = 60;

	/**
	 * Transient that keeps who has a task's Write tab open (`{user_id: unix time}`).
	 */
	private const VIEWERS_TRANSIENT = 'eorb_edit_viewers_';

	/**
	 * Content storage.
	 *
	 * @var ContentRepository
	 */
	private ContentRepository $contents;

	/**
	 * Content rules (creates a task's empty content when it has none).
	 *
	 * @var ContentService
	 */
	private ContentService $service;

	/**
	 * Returns the Unix time.
	 *
	 * @var Closure
	 * @phpstan-var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Build the lock.
	 *
	 * @param ContentRepository $contents Content storage.
	 * @param ContentService    $service  Content rules.
	 * @param Closure|null      $clock    Returns the Unix time (tests).
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( ContentRepository $contents, ContentService $service, ?Closure $clock = null ) {
		$this->contents = $contents;
		$this->service  = $service;
		$this->clock    = $clock ?? static fn(): int => time();
	}

	/**
	 * Replace the clock (tests).
	 *
	 * @param Closure $clock Returns the Unix time.
	 * @phpstan-param Closure(): int $clock
	 */
	public function set_clock( Closure $clock ): void {
		$this->clock = $clock;
	}

	/**
	 * A heartbeat: take or keep the lock when it is free (or with `$take_over`), and say who
	 * holds it and who else has the tab open.
	 *
	 * @param Task $task      Task.
	 * @param int  $user_id   User sending the heartbeat.
	 * @param bool $take_over Take the lock from whoever holds it.
	 * @return array{content: Content, holder: int|null, others: list<int>}
	 * @throws RestError `409 eorb_detached` (the post is edited in WordPress).
	 */
	public function heartbeat( Task $task, int $user_id, bool $take_over = false ): array {
		$content = $this->service->for_task( $task );
		if ( $content->is_detached() ) {
			self::fail_detached();
		}

		$now = ( $this->clock )();
		$this->contents->claim_lock( $content->id, $user_id, self::date( $now ), self::date( $now - self::EXPIRES_SECONDS ), $take_over );
		$content = $this->contents->find( $content->id ) ?? $content;
		$viewers = $this->remember( $task->id, $user_id, $now );
		$holder  = $this->holder( $content );

		$others = array();
		foreach ( array_keys( $viewers ) as $viewer ) {
			if ( $viewer !== $user_id ) {
				$others[] = $viewer;
			}
		}
		if ( null !== $holder && $holder !== $user_id && ! in_array( $holder, $others, true ) ) {
			array_unshift( $others, $holder );
		}

		return array(
			'content' => $content,
			'holder'  => $holder,
			'others'  => $others,
		);
	}

	/**
	 * Leaving the Write tab: clear the lock if this user holds it, and forget them as a viewer.
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id User.
	 * @return bool Whether the lock was released.
	 */
	public function release( Task $task, int $user_id ): bool {
		$viewers = $this->viewers( $task->id, ( $this->clock )() );
		unset( $viewers[ $user_id ] );
		$this->store_viewers( $task->id, $viewers );

		$content = $this->service->find( $task->id );

		return null !== $content && $this->contents->release_lock( $content->id, $user_id );
	}

	/**
	 * Who holds the lock now (a heartbeat in the last 60 s), or null.
	 *
	 * @param Content $content Content.
	 */
	public function holder( Content $content ): ?int {
		if ( null === $content->editing_user_id || $content->editing_user_id <= 0 || null === $content->editing_at ) {
			return null;
		}
		$at = strtotime( $content->editing_at . ' UTC' );
		if ( false === $at || ( $this->clock )() - $at > self::EXPIRES_SECONDS ) {
			return null;
		}

		return $content->editing_user_id;
	}

	/**
	 * Record a heartbeat of a viewer and return everyone seen in the last 60 s.
	 *
	 * @param int $task_id Task.
	 * @param int $user_id User.
	 * @param int $now     Unix time.
	 * @return array<int, int> User ID => last heartbeat.
	 */
	private function remember( int $task_id, int $user_id, int $now ): array {
		$viewers             = $this->viewers( $task_id, $now );
		$viewers[ $user_id ] = $now;
		$this->store_viewers( $task_id, $viewers );

		return $viewers;
	}

	/**
	 * Viewers seen in the last 60 s.
	 *
	 * @param int $task_id Task.
	 * @param int $now     Unix time.
	 * @return array<int, int> User ID => last heartbeat.
	 */
	private function viewers( int $task_id, int $now ): array {
		$stored  = get_transient( self::VIEWERS_TRANSIENT . $task_id );
		$viewers = array();
		if ( is_array( $stored ) ) {
			foreach ( $stored as $user => $at ) {
				if ( (int) $user > 0 && $now - (int) $at <= self::EXPIRES_SECONDS ) {
					$viewers[ (int) $user ] = (int) $at;
				}
			}
		}

		return $viewers;
	}

	/**
	 * Keep the viewers (or drop the transient when nobody is left).
	 *
	 * @param int             $task_id Task.
	 * @param array<int, int> $viewers User ID => last heartbeat.
	 */
	private function store_viewers( int $task_id, array $viewers ): void {
		if ( array() === $viewers ) {
			delete_transient( self::VIEWERS_TRANSIENT . $task_id );
			return;
		}
		set_transient( self::VIEWERS_TRANSIENT . $task_id, $viewers, 2 * self::EXPIRES_SECONDS );
	}

	/**
	 * `409 eorb_detached`: the post is edited in WordPress, so nobody edits it here.
	 *
	 * @throws RestError Always.
	 */
	private static function fail_detached(): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them.
		throw new RestError( 'eorb_detached', __( 'This post is edited in WordPress now. Edit it in EditorialOrbit again to change it here.', 'editorialorbit' ), 409 );
	}

	/**
	 * A Unix time as a UTC database date.
	 *
	 * @param int $time Unix time.
	 */
	private static function date( int $time ): string {
		return gmdate( 'Y-m-d H:i:s', $time );
	}
}
