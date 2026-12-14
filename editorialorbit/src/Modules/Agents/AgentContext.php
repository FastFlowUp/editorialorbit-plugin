<?php
/**
 * Who is acting while an agent call runs: the connection and the person (agents.md §6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents;

defined( 'ABSPATH' ) || exit;

/**
 * Set by AgentAuthenticator for the MCP route and by AbilityRegistry around every execution.
 * While an ability runs, every activity entry is marked `source = agent` with the agent's name
 * and connection ID, and "{person} · by agent ({agent})" as its label (EO-AGT-009).
 */
class AgentContext {

	/**
	 * The connection signed in on this request (MCP route only).
	 *
	 * @var AgentClient|null
	 */
	private ?AgentClient $client = null;

	/**
	 * Abilities the token allows (OAuth), null for all the connection allows.
	 *
	 * @var list<string>|null
	 */
	private ?array $token_abilities = null;

	/**
	 * Legacy `Mcp-Session-Id` sent with the request.
	 *
	 * @var string|null
	 */
	private ?string $session_id = null;

	/**
	 * The last rate-limit count, for the `RateLimit-*` headers.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $rate = null;

	/**
	 * Depth of running abilities (an ability may call another path that logs).
	 *
	 * @var int
	 */
	private int $running = 0;

	/**
	 * The agent signed in on this request.
	 *
	 * @param AgentClient   $client    Connection.
	 * @param string[]|null $abilities Token abilities.
	 */
	public function sign_in( AgentClient $client, ?array $abilities = null ): void {
		$this->client          = $client;
		$this->token_abilities = $abilities;
	}

	/**
	 * Forget the signed-in agent (tests, end of request).
	 */
	public function reset(): void {
		$this->client          = null;
		$this->token_abilities = null;
		$this->session_id      = null;
		$this->rate            = null;
		$this->running         = 0;
	}

	/**
	 * The connection, when an agent signed in on this request.
	 */
	public function client(): ?AgentClient {
		return $this->client;
	}

	/**
	 * Abilities the token allows.
	 *
	 * @return list<string>|null
	 */
	public function token_abilities(): ?array {
		return $this->token_abilities;
	}

	/**
	 * Set the legacy session ID.
	 *
	 * @param string|null $id Session ID.
	 */
	public function set_session( ?string $id ): void {
		$this->session_id = $id;
	}

	/**
	 * Remember the rate-limit count of this request.
	 *
	 * @param array<string, mixed> $rate Count from RateLimiter::hit().
	 */
	public function set_rate( array $rate ): void {
		$this->rate = $rate;
	}

	/**
	 * The rate-limit count of this request, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	public function rate(): ?array {
		return $this->rate;
	}

	/**
	 * The legacy session ID.
	 */
	public function session_id(): ?string {
		return $this->session_id;
	}

	/**
	 * Run work as the agent: activity is marked "by agent" while it runs.
	 *
	 * @template T
	 * @param callable(): T $work Work.
	 * @return T
	 */
	public function acting( callable $work ) {
		++$this->running;
		try {
			return $work();
		} finally {
			--$this->running;
		}
	}

	/**
	 * Whether an ability is running now.
	 */
	public function is_acting(): bool {
		return $this->running > 0;
	}

	/**
	 * The agent's name for labels ("WordPress abilities" without a connection).
	 */
	public function agent_name(): string {
		return null === $this->client ? __( 'WordPress abilities', 'editorialorbit' ) : $this->client->name;
	}

	/**
	 * `eorb_detect_source`: `agent` while an ability runs (tasks get `origin = agent`).
	 *
	 * @param mixed $source Source.
	 * @return mixed
	 */
	public function detect_source( $source ) {
		return $this->is_acting() ? 'agent' : $source;
	}

	/**
	 * `eorb_activity_entry`: mark entries written while an ability runs.
	 *
	 * @param mixed $entry Entry.
	 * @return mixed
	 */
	public function activity_entry( $entry ) {
		if ( ! $this->is_acting() || ! is_array( $entry ) ) {
			return $entry;
		}
		$user   = get_userdata( (int) ( $entry['actor_id'] ?? get_current_user_id() ) );
		$person = false === $user ? '' : $user->display_name;
		$name   = $this->agent_name();

		$entry['source'] = 'agent';
		/* translators: 1: person, 2: agent name. */
		$entry['actor_label']    = sprintf( __( '%1$s · by agent (%2$s)', 'editorialorbit' ), $person, $name );
		$meta                    = is_array( $entry['meta'] ?? null ) ? $entry['meta'] : array();
		$meta['agent_client_id'] = null === $this->client ? 0 : $this->client->id;
		$meta['agent_name']      = $name;
		$entry['meta']           = $meta;

		return $entry;
	}
}
