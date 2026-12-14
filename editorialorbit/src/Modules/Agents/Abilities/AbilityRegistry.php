<?php
/**
 * The one list of abilities and the one path that runs them, for MCP and the WordPress
 * Abilities API alike (agents.md §1–§2, EO-AGT-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Agents\AgentClient;
use EditorialOrbit\Modules\Agents\AgentContext;
use EditorialOrbit\Modules\Agents\CallLog;
use EditorialOrbit\Modules\Agents\OAuth\ClientRepository;
use EditorialOrbit\Modules\Agents\Permissions\AgentPermissions;
use EditorialOrbit\Modules\Agents\RateLimiter;
use EditorialOrbit\Vendor\Opis\JsonSchema\Errors\ErrorFormatter;
use EditorialOrbit\Vendor\Opis\JsonSchema\Validator;
use Throwable;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON to agents, never as HTML.

/**
 * `run()` is the only way an ability executes: kill switch → site switch and agent subset →
 * capability → rate limit → input schema → the ability (activity marked "by agent") → call log.
 */
class AbilityRegistry {

	/**
	 * Abilities by name.
	 *
	 * @var array<string, Ability>|null
	 */
	private ?array $abilities = null;

	/**
	 * Build the registry.
	 *
	 * @param Closure             $factory     The built-in abilities.
	 * @param AgentPermissions    $permissions Checks.
	 * @param RateLimiter         $limiter     Limits.
	 * @param CallLog             $calls       Call log.
	 * @param AgentContext        $context     Current agent.
	 * @param ClientRepository    $clients     Connections ("last used").
	 * @param ActivityLogger|null $activity    Activity log.
	 * @param Notifier|null       $notifier    Notifications.
	 */
	public function __construct(
		private Closure $factory,
		private AgentPermissions $permissions,
		private RateLimiter $limiter,
		private CallLog $calls,
		private AgentContext $context,
		private ClientRepository $clients,
		private ?ActivityLogger $activity = null,
		private ?Notifier $notifier = null
	) {
	}

	/**
	 * Every ability, after `eorb_agent_abilities`.
	 *
	 * @return array<string, Ability>
	 */
	public function all(): array {
		if ( null === $this->abilities ) {
			/**
			 * Filters the abilities before they are listed or registered (add, remove or change).
			 *
			 * @param array<string, Ability> $abilities Name => ability.
			 */
			$filtered        = apply_filters( 'eorb_agent_abilities', ( $this->factory )() );
			$this->abilities = array();
			foreach ( (array) $filtered as $ability ) {
				if ( $ability instanceof Ability ) {
					$this->abilities[ $ability->name() ] = $ability;
				}
			}
		}

		return $this->abilities;
	}

	/**
	 * One ability by name.
	 *
	 * @param string $name Ability name.
	 */
	public function get( string $name ): ?Ability {
		return $this->all()[ $name ] ?? null;
	}

	/**
	 * The ability behind an MCP tool name.
	 *
	 * @param string $tool Tool name.
	 */
	public function by_tool( string $tool ): ?Ability {
		foreach ( $this->all() as $ability ) {
			if ( $ability->tool() === $tool ) {
				return $ability;
			}
		}

		return null;
	}

	/**
	 * Abilities the agent may use now, for `tools/list`, in a stable order.
	 *
	 * @param AgentClient|null $client          Connection.
	 * @param WP_User          $user            Person.
	 * @param string[]|null    $token_abilities Token abilities.
	 * @return list<Ability>
	 */
	public function listed( ?AgentClient $client, WP_User $user, ?array $token_abilities = null ): array {
		return array_values( array_filter( $this->all(), fn( Ability $a ): bool => $this->permissions->listed( $a, $client, $user, $token_abilities ) ) );
	}

	/**
	 * Run an ability for the current user.
	 *
	 * @param string $name    Ability name.
	 * @param mixed  $args    Arguments.
	 * @param string $channel `mcp` or `abilities`.
	 * @return array{ok: bool, result: AbilityResult|null, error: AbilityError|null}
	 * @throws InvalidArguments When the arguments don't match the input schema.
	 * @throws AgentsRefused When agent access is off or a limit is reached.
	 */
	public function run( string $name, $args, string $channel ): array {
		$started = microtime( true );
		$client  = $this->context->client();
		$user    = wp_get_current_user();
		$ability = $this->get( $name );
		$log     = function ( string $result, ?string $code, ?int $task_id = null ) use ( $client, $user, $name, $channel, $started ): void {
			$this->calls->record( $client, (int) $user->ID, $name, $channel, $result, $code, (int) round( ( microtime( true ) - $started ) * 1000 ), $task_id, $this->context->session_id() );
			if ( null !== $client ) {
				$this->clients->touch( $client->id );
			}
		};

		if ( null === $ability ) {
			$log( 'refused', 'eorb_agent_ability_off' );
			return array(
				'ok'     => false,
				'result' => null,
				/* translators: %s: tool name. */
				'error'  => new AbilityError( 'eorb_agent_ability_off', sprintf( __( 'This site doesn\'t let agents use %s.', 'editorialorbit' ), $name ) ),
			);
		}

		$refusal = $this->permissions->refusal( $ability, $client, $user, $this->context->token_abilities() );
		if ( null !== $refusal && 'eorb_agents_off' === $refusal['code'] ) {
			$log( 'refused', 'eorb_agents_off' );
			throw new AgentsRefused( 'eorb_agents_off', $refusal['message'], 403 );
		}

		$limit = $this->limiter->hit( null === $client ? 0 : $client->id, 'write' === $ability->kind(), $name );
		$this->context->set_rate( $limit );
		if ( ! $limit['allowed'] ) {
			$log( 'rate_limited', 'eorb_agent_rate_limited' );
			if ( null !== $client && $this->limiter->note_limited( $client->id ) ) {
				$this->notify_limited( $client, $user );
			}
			$message = 'creates_per_hour' === $limit['limit']
				? __( 'This agent created a lot of tasks in the last hour. Try again later.', 'editorialorbit' )
				: __( 'This agent is calling too often. Try again later.', 'editorialorbit' );
			throw new AgentsRefused(
				'eorb_agent_rate_limited',
				$message,
				429,
				array(
					'limit'       => (string) $limit['limit'],
					'retry_after' => $limit['retry_after'],
				)
			);
		}

		if ( null !== $refusal ) {
			$log( 'refused', $refusal['code'] );
			$this->log_refused( $ability, $refusal['code'] );
			return array(
				'ok'     => false,
				'result' => null,
				'error'  => new AbilityError( $refusal['code'], $refusal['message'] ),
			);
		}

		try {
			$clean = $this->validate( $ability, $args );
		} catch ( InvalidArguments $invalid ) {
			$log( 'refused', 'rest_invalid_param' );
			throw $invalid;
		}

		try {
			$result = $this->context->acting( static fn(): AbilityResult => $ability->execute( $clean ) );
		} catch ( InvalidArguments $invalid ) {
			$log( 'refused', 'rest_invalid_param' );
			throw $invalid;
		} catch ( AbilityError $error ) {
			$log( $error->result, $error->error_code, self::task_hint( $clean ) );
			if ( 'write' === $ability->kind() ) {
				$this->log_refused( $ability, $error->error_code );
			}
			return array(
				'ok'     => false,
				'result' => null,
				'error'  => $error,
			);
		} catch ( Throwable $failure ) {
			$reference = 'AGT-' . strtoupper( substr( md5( uniqid( '', true ) ), 0, 8 ) );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the agent gets only the reference.
			error_log( sprintf( 'EditorialOrbit agent call %s (%s) failed: %s', $reference, $name, $failure->getMessage() ) );
			$log( 'error', 'eorb_internal_error' );
			throw new AgentsRefused( 'eorb_internal_error', $reference, 500 );
		}

		$log( 'ok', null, $result->task_id );

		return array(
			'ok'     => true,
			'result' => $result,
			'error'  => null,
		);
	}

	/**
	 * Validate arguments against the input schema; defaults filled in.
	 *
	 * @param Ability $ability Ability.
	 * @param mixed   $args    Arguments.
	 * @return array<string, mixed>
	 * @throws InvalidArguments Naming the first failing field.
	 */
	public function validate( Ability $ability, $args ): array {
		if ( null === $args || array() === $args ) {
			$args = new \stdClass();
		}
		$data = json_decode( (string) wp_json_encode( $args ) );
		if ( ! is_object( $data ) ) {
			throw new InvalidArguments( 'arguments', 'Send the arguments as an object.' );
		}

		$validator = new Validator();
		$validator->setMaxErrors( 1 );
		$result = $validator->validate( $data, (string) wp_json_encode( $ability->input_schema() ) );
		if ( ! $result->isValid() ) {
			$error = $result->error();
			while ( null !== $error && array() !== $error->subErrors() ) {
				$error = $error->subErrors()[0];
			}
			$path  = null === $error ? array() : $error->data()->fullPath();
			$field = array() === $path ? 'arguments' : implode( '.', array_map( 'strval', $path ) );
			if ( null !== $error && 'required' === $error->keyword() ) {
				$missing = $error->args()['missing'] ?? array();
				$field   = is_array( $missing ) && array() !== $missing ? (string) reset( $missing ) : $field;
			} elseif ( null !== $error && 'additionalProperties' === $error->keyword() ) {
				$extra = $error->args()['properties'] ?? array();
				$field = is_array( $extra ) && array() !== $extra ? (string) reset( $extra ) : $field;
			}
			$message = null === $error ? 'Invalid arguments.' : ( new ErrorFormatter() )->formatErrorMessage( $error );
			throw new InvalidArguments( $field, $field . ': ' . $message );
		}

		$clean = json_decode( (string) wp_json_encode( $args ), true );
		$clean = is_array( $clean ) ? $clean : array();
		foreach ( (array) ( $ability->input_schema()['properties'] ?? array() ) as $key => $spec ) {
			if ( ! array_key_exists( $key, $clean ) && is_array( $spec ) && array_key_exists( 'default', $spec ) ) {
				$clean[ $key ] = $spec['default'];
			}
		}

		return $clean;
	}

	/**
	 * Callback for `wp_register_ability()` executions (channel `abilities`).
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Input.
	 * @return mixed|WP_Error
	 */
	public function execute_from_wp( string $name, $input = null ) {
		try {
			$run = $this->run( $name, $input, 'abilities' );
		} catch ( InvalidArguments $invalid ) {
			return new WP_Error(
				'rest_invalid_param',
				$invalid->getMessage(),
				array(
					'status' => 400,
					'field'  => $invalid->field,
				)
			);
		} catch ( AgentsRefused $refused ) {
			return new WP_Error( $refused->error_code, $refused->getMessage(), array( 'status' => $refused->status ) + $refused->data );
		}
		if ( ! $run['ok'] || null === $run['result'] ) {
			$error = $run['error'];
			return new WP_Error( null === $error ? 'eorb_forbidden' : $error->error_code, null === $error ? '' : $error->getMessage(), array( 'status' => 403 ) );
		}

		return $run['result']->data;
	}

	/**
	 * Permission callback for `wp_register_ability()`: kill switch, site switch and capability.
	 *
	 * @param string $name Ability name.
	 * @return bool|WP_Error
	 */
	public function permission_from_wp( string $name ) {
		$ability = $this->get( $name );
		if ( null === $ability ) {
			return false;
		}
		$refusal = $this->permissions->refusal( $ability, $this->context->client(), wp_get_current_user(), $this->context->token_abilities() );

		return null === $refusal ? true : new WP_Error( $refusal['code'], $refusal['message'], array( 'status' => 403 ) );
	}

	/**
	 * `agent.refused` for refused writes (hooks.md activity actions).
	 *
	 * @param Ability $ability Ability.
	 * @param string  $code    Refusal code.
	 */
	private function log_refused( Ability $ability, string $code ): void {
		if ( null === $this->activity || 'write' !== $ability->kind() ) {
			return;
		}
		$client = $this->context->client();
		$this->context->acting(
			fn(): int => $this->activity->log(
				'agent.refused',
				'agent',
				null === $client ? 0 : $client->id,
				array(
					'meta' => array(
						'ability' => $ability->name(),
						'code'    => $code,
					),
				)
			)
		);
	}

	/**
	 * One `agent_rate_limited` notification to administrators (EO-AGT-010).
	 *
	 * @param AgentClient $client Connection.
	 * @param WP_User     $user   Person.
	 */
	private function notify_limited( AgentClient $client, WP_User $user ): void {
		if ( null === $this->notifier ) {
			return;
		}
		$this->notifier->notify(
			'agent_rate_limited',
			$this->notifier->users_with_capability( 'eorb_manage_integrations' ),
			array(
				'actor_id'    => 0,
				'object_type' => 'agent',
				'object_id'   => $client->id,
				'capability'  => 'eorb_manage_integrations',
				'link'        => 'admin.php?page=eorb-settings&tab=agents',
				'vars'        => array(
					'agent'   => $client->name,
					'person'  => $user->display_name,
					/* translators: 1: agent, 2: person. */
					'details' => sprintf( __( '%1$s, working for %2$s, reached its limits 10 times in the last hour.', 'editorialorbit' ), $client->name, $user->display_name ),
				),
			)
		);
	}

	/**
	 * The task ID an argument list names, for the call log.
	 *
	 * @param array<string, mixed> $args Arguments.
	 */
	private static function task_hint( array $args ): ?int {
		if ( ! isset( $args['task'] ) ) {
			return null;
		}
		try {
			return RestBridge::task_id( $args['task'] );
		} catch ( AbilityError $error ) {
			return null;
		}
	}
}
