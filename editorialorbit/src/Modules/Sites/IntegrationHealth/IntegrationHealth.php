<?php
/**
 * One queue of publishing and connection problems (EO-HUB-015, SCR-HUB-04).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\IntegrationHealth;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Codes come from connector-protocol.md §11. Each occurrence fires `eorb_integration_error`
 * before it is grouped; repeats on the same site and target add to one row. Informational codes
 * (`drift_detected`, `environment_blocked`) are kept too, so the queue tells the whole story.
 */
class IntegrationHealth {

	/**
	 * Codes and whether they are informational.
	 */
	public const CODES = array(
		'site_unreachable'        => false,
		'site_unpaired'           => false,
		'site_url_changed'        => false,
		'connector_outdated'      => false,
		'push_rejected'           => false,
		'slug_conflict'           => false,
		'media_failed'            => false,
		'seo_write_failed'        => false,
		'mapping_broken'          => false,
		'webhook_invalid'         => false,
		'drift_detected'          => true,
		'preview_failed'          => false,
		'environment_blocked'     => true,
		'repair_approval_pending' => false,
		'site_in_safe_mode'       => false,
	);

	/**
	 * Storage.
	 *
	 * @var IntegrationErrorRepository
	 */
	private IntegrationErrorRepository $errors;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger|null
	 */
	private ?ActivityLogger $activity;

	/**
	 * Build the service.
	 *
	 * @param IntegrationErrorRepository $errors   Storage.
	 * @param ActivityLogger|null        $activity Activity log.
	 */
	public function __construct( IntegrationErrorRepository $errors, ?ActivityLogger $activity = null ) {
		$this->errors   = $errors;
		$this->activity = $activity;
	}

	/**
	 * Record a problem.
	 *
	 * @param string               $code    Code (§11).
	 * @param array<string, mixed> $context {site_id?, task_id?, target_id?, message, detail?}.
	 * @return int Row ID.
	 */
	public function record( string $code, array $context ): int {
		/**
		 * Fires for every occurrence, before it is grouped into `eorb_integration_errors`.
		 *
		 * @param string               $code    Code.
		 * @param array<string, mixed> $context Site, task, target, message and detail.
		 */
		do_action( 'eorb_integration_error', $code, $context );

		$site_id   = isset( $context['site_id'] ) ? (int) $context['site_id'] : null;
		$task_id   = isset( $context['task_id'] ) ? (int) $context['task_id'] : null;
		$target_id = isset( $context['target_id'] ) ? (int) $context['target_id'] : null;
		$detail    = is_array( $context['detail'] ?? null ) ? $context['detail'] : array();

		return $this->errors->record(
			$code,
			null === $site_id || $site_id <= 0 ? null : $site_id,
			null === $task_id || $task_id <= 0 ? null : $task_id,
			null === $target_id || $target_id <= 0 ? null : $target_id,
			mb_substr( (string) ( $context['message'] ?? $code ), 0, 1000 ),
			$detail
		);
	}

	/**
	 * Clear problems that the next working request proves gone (SCR-HUB-04: "Problems clear
	 * themselves when the next update works").
	 *
	 * @param array    $codes     Codes.
	 * @phpstan-param list<string> $codes
	 * @param int      $site_id   Site.
	 * @param int|null $target_id Target, or every target of the site.
	 */
	public function clear( array $codes, int $site_id, ?int $target_id = null ): void {
		$this->errors->resolve_open( $codes, $site_id, $target_id );
	}

	/**
	 * Clear a site's own open rows (no target), e.g. a refused structure sync, once the site
	 * takes a push or connects again (R744). Rows about one target stay.
	 *
	 * @param array $codes   Codes.
	 * @phpstan-param list<string> $codes
	 * @param int   $site_id Site.
	 */
	public function clear_site_level( array $codes, int $site_id ): void {
		$this->errors->resolve_open( $codes, $site_id, null, true );
	}

	/**
	 * Mark resolved by a person ("Mark resolved", with an optional note).
	 *
	 * @param int         $id      Row.
	 * @param int         $user_id Who.
	 * @param string|null $note    Note.
	 * @return array{id: int, resolved_at: string|null, resolved_by: int|null}|null Null when the row doesn't exist.
	 */
	public function resolve( int $id, int $user_id, ?string $note ): ?array {
		$row = $this->errors->find( $id );
		if ( null === $row ) {
			return null;
		}
		$this->errors->resolve( $id, $user_id, null === $note || '' === trim( $note ) ? null : mb_substr( $note, 0, 1000 ) );
		$this->activity?->log(
			'integration_error.resolved',
			'integration_error',
			$id,
			array(
				'task_id' => $row['task_id'],
				'meta'    => array(
					'code'    => $row['code'],
					'site_id' => $row['site_id'],
					'note'    => $note,
				),
			)
		);
		$after = $this->errors->find( $id );

		return array(
			'id'          => $id,
			'resolved_at' => null === $after ? null : Dates::to_iso( $after['resolved_at'] ),
			'resolved_by' => null === $after ? null : $after['resolved_by'],
		);
	}

	/**
	 * Open problems in all.
	 */
	public function open_count(): int {
		return $this->errors->count_rows( array( 'status' => 'open' ) );
	}
}
