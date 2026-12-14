<?php
/**
 * `eorb_agent_calls_prune` and `eorb_agent_tokens_prune` (jobs.md "Agents", EO-AGT-009, 012).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Jobs;

use EditorialOrbit\Modules\Agents\AgentClient;
use EditorialOrbit\Modules\Agents\CallLog;
use EditorialOrbit\Modules\Agents\OAuth\ClientRepository;
use EditorialOrbit\Modules\Agents\OAuth\TokenRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Daily, group `editorialorbit-agents`: calls older than 30 days go (03:30); expired codes and
 * tokens, registrations nobody allowed within a day, and OAuth agents unused for 90 days (their
 * tokens deleted, status `expired`) at 03:40. Application passwords follow WordPress's own rules.
 */
final class AgentJobs {

	public const MODULE       = 'agents';
	public const CALLS_PRUNE  = 'eorb_agent_calls_prune';
	public const TOKENS_PRUNE = 'eorb_agent_tokens_prune';
	public const IDLE_DAYS    = 90;

	/**
	 * Build the jobs.
	 *
	 * @param CallLog          $calls   Call log.
	 * @param TokenRepository  $tokens  Tokens.
	 * @param ClientRepository $clients Connections.
	 */
	public function __construct( private CallLog $calls, private TokenRepository $tokens, private ClientRepository $clients ) {
	}

	/**
	 * `eorb_agent_calls_prune`.
	 *
	 * @param int|null $now Clock (tests).
	 */
	public function prune_calls( ?int $now = null ): int {
		return $this->calls->prune( $now );
	}

	/**
	 * `eorb_agent_tokens_prune`.
	 *
	 * @param int|null $now Clock (tests).
	 * @return array{tokens: int, registrations: int, expired: int}
	 */
	public function prune_tokens( ?int $now = null ): array {
		$now     = $now ?? time();
		$tokens  = $this->tokens->delete_expired( gmdate( 'Y-m-d H:i:s', $now ) );
		$regs    = $this->clients->delete_unused_registrations( gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ) );
		$expired = 0;
		foreach ( $this->clients->idle_oauth( gmdate( 'Y-m-d H:i:s', $now - self::IDLE_DAYS * DAY_IN_SECONDS ) ) as $client ) {
			$this->tokens->delete_for_client( $client->id );
			$this->clients->update( $client->id, array( 'status' => AgentClient::STATUS_EXPIRED ) );
			++$expired;
		}

		return array(
			'tokens'        => $tokens,
			'registrations' => $regs,
			'expired'       => $expired,
		);
	}
}
