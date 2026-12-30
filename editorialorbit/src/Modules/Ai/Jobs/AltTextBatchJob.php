<?php
/**
 * `eorb_ai_alt_text_batch`: bulk alt text suggestions, 5 images per action (EO-AI-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Jobs;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Ai\Features\AltText;

defined( 'ABSPATH' ) || exit;

/**
 * Each image without alt text and without a pending suggestion gets one, kept in
 * `_eorb_ai_alt_pending` for review (SCR-AI-02); the alt text itself is never written here.
 * A timeout is tried once more; a second failure leaves a `failed` row with Retry. When the
 * monthly cap (or the credits) runs out, the batch stops and the remaining images are left
 * untouched (TC-AI-005h).
 */
final class AltTextBatchJob {

	public const HOOK  = 'eorb_ai_alt_text_batch';
	public const BATCH = 5;

	/**
	 * User meta: the person's latest bulk request, `{total, done}` (SCR-AI-02 "Writing
	 * descriptions: 18 of 30").
	 */
	public const JOB_META = 'eorb_ai_alt_job';

	/**
	 * Build it.
	 *
	 * @param AltText $alt_text Feature.
	 */
	public function __construct( private AltText $alt_text ) {
	}

	/**
	 * Run one batch.
	 *
	 * @param mixed $payload `{ids: int[], user_id: int}`.
	 */
	public function run( $payload ): void {
		$ids     = is_array( $payload ) && is_array( $payload['ids'] ?? null ) ? array_map( 'intval', $payload['ids'] ) : array();
		$user_id = is_array( $payload ) ? (int) ( $payload['user_id'] ?? 0 ) : 0;

		try {
			if ( $user_id > 0 && ! user_can( $user_id, 'eorb_use_ai' ) ) {
				return; // They may no longer use AI: the rest stays untouched.
			}
			foreach ( $ids as $id ) {
				if ( ! $this->wanted( $id ) || ( $user_id > 0 && ! user_can( $user_id, 'edit_post', $id ) ) ) {
					continue;
				}
				$parent = (int) wp_get_post_parent_id( $id );
				$title  = $parent > 0 ? get_the_title( $parent ) : '';
				foreach ( array( 0, 1 ) as $attempt ) {
					try {
						$text = $this->alt_text->suggest( $id, $title, $user_id );
						self::pending( $id, 'pending', $text, $user_id );
						break;
					} catch ( RestError $error ) {
						if ( in_array( $error->error_code(), array( 'eorb_ai_cap_reached', 'eorb_ai_credits_exhausted', 'eorb_model_no_images', 'eorb_ai_not_configured' ), true ) ) {
							return; // Stop the batch; the rest stays untouched.
						}
						if ( 1 === $attempt || 'eorb_ai_failed' !== $error->error_code() ) {
							self::pending( $id, 'failed', '', $user_id, $error->getMessage() );
							break;
						}
					}
				}
			}
		} finally {
			// Every image of the batch is handled (or left after the cap ran out), so the job's
			// count always reaches its total.
			self::advance( $user_id, count( $ids ) );
		}
	}

	/**
	 * Start a person's job count.
	 *
	 * @param int $user_id User.
	 * @param int $total   Images queued.
	 */
	public static function start( int $user_id, int $total ): void {
		if ( $user_id > 0 ) {
			update_user_meta(
				$user_id,
				self::JOB_META,
				array(
					'total' => max( 0, $total ),
					'done'  => 0,
				)
			);
		}
	}

	/**
	 * A person's job: `{total, done}`, zeros when there is none.
	 *
	 * @param int $user_id User.
	 * @return array{total: int, done: int}
	 */
	public static function progress( int $user_id ): array {
		$job = $user_id > 0 ? get_user_meta( $user_id, self::JOB_META, true ) : null;

		return array(
			'total' => is_array( $job ) ? max( 0, (int) ( $job['total'] ?? 0 ) ) : 0,
			'done'  => is_array( $job ) ? max( 0, (int) ( $job['done'] ?? 0 ) ) : 0,
		);
	}

	/**
	 * Count handled images.
	 *
	 * @param int $user_id User.
	 * @param int $count   Images.
	 */
	private static function advance( int $user_id, int $count ): void {
		$job = self::progress( $user_id );
		if ( $job['total'] > 0 ) {
			update_user_meta(
				$user_id,
				self::JOB_META,
				array(
					'total' => $job['total'],
					'done'  => min( $job['total'], $job['done'] + $count ),
				)
			);
		}
	}

	/**
	 * Whether an image still needs a suggestion.
	 *
	 * @param int $id Attachment.
	 */
	private function wanted( int $id ): bool {
		if ( ! wp_attachment_is_image( $id ) ) {
			return false;
		}
		$alt = get_post_meta( $id, '_wp_attachment_image_alt', true );
		if ( is_string( $alt ) && '' !== trim( $alt ) ) {
			return false;
		}
		$pending = get_post_meta( $id, AltText::PENDING_META, true );

		return ! ( is_array( $pending ) && 'pending' === ( $pending['status'] ?? '' ) );
	}

	/**
	 * Store the pending row.
	 *
	 * @param int    $id      Attachment.
	 * @param string $status  `pending` or `failed`.
	 * @param string $text    Suggestion.
	 * @param int    $user_id Who asked.
	 * @param string $error   Error.
	 */
	public static function pending( int $id, string $status, string $text, int $user_id, string $error = '' ): void {
		update_post_meta(
			$id,
			AltText::PENDING_META,
			array(
				'status'     => $status,
				'suggestion' => $text,
				'user_id'    => $user_id,
				'error'      => $error,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}
}
