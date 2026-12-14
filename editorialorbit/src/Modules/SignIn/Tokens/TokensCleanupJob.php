<?php
/**
 * Job `eorb_auth_tokens_cleanup` (auth.md §13).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Daily: deletes `eorb_auth_tokens` rows 7 days after they expired, in batches.
 */
final class TokensCleanupJob {

	/**
	 * Action Scheduler hook.
	 */
	public const HOOK = 'eorb_auth_tokens_cleanup';

	/**
	 * Daily run time (site time).
	 */
	public const TIME = '03:20';

	/**
	 * How long an expired row is kept (seconds).
	 */
	public const KEEP = 7 * DAY_IN_SECONDS;

	/**
	 * Rows per batch.
	 */
	private const BATCH = 500;

	/**
	 * Batches per run at most.
	 */
	private const MAX_BATCHES = 20;

	/**
	 * Tokens.
	 *
	 * @var TokenRepository
	 */
	private TokenRepository $tokens;

	/**
	 * Build the job.
	 *
	 * @param TokenRepository $tokens Tokens.
	 */
	public function __construct( TokenRepository $tokens ) {
		$this->tokens = $tokens;
	}

	/**
	 * Run.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return int Rows deleted.
	 */
	public function run( ?int $now = null ): int {
		$before  = gmdate( 'Y-m-d H:i:s', ( $now ?? time() ) - self::KEEP );
		$deleted = 0;

		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			$batch    = $this->tokens->delete_expired_before( $before, self::BATCH );
			$deleted += $batch;
			if ( $batch < self::BATCH ) {
				break;
			}
		}

		return $deleted;
	}
}
