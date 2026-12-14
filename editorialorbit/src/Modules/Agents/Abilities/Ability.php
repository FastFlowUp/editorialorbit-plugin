<?php
/**
 * One EditorialOrbit ability (agents.md §2): name, schemas, annotations, checks and the work.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Abilities call the same REST routes (and so the same services and capability checks) as the
 * screens, through RestBridge. Names are `editorialorbit/<name>`; MCP tools `eorb_<name>`.
 */
abstract class Ability {

	/**
	 * Build the ability.
	 *
	 * @param RestBridge $rest The REST routes.
	 */
	public function __construct( protected RestBridge $rest ) {
	}

	/**
	 * Ability name (`list-tasks`).
	 */
	abstract public function name(): string;

	/**
	 * Short title for MCP (`Find tasks`).
	 */
	abstract public function title(): string;

	/**
	 * What it does, for the agent's model.
	 */
	abstract public function description(): string;

	/**
	 * `read` or `write`.
	 */
	abstract public function kind(): string;

	/**
	 * Words for "This site doesn't let agents {do this}." (`approve tasks`).
	 */
	abstract public function refusal_phrase(): string;

	/**
	 * Input properties (JSON Schema 2020-12), `additionalProperties: false` is added.
	 *
	 * @return array<string, mixed>
	 */
	abstract protected function input_properties(): array;

	/**
	 * Required input properties.
	 *
	 * @return list<string>
	 */
	protected function required(): array {
		return array();
	}

	/**
	 * Output schema.
	 *
	 * @return array<string, mixed>
	 */
	abstract public function output_schema(): array;

	/**
	 * Whether the person has the capabilities the matching route needs (tools/list hides the tool
	 * otherwise). Object checks (one task) happen in the route.
	 *
	 * @param WP_User $user Person.
	 */
	abstract public function available_to( WP_User $user ): bool;

	/**
	 * Do the work as the current user.
	 *
	 * @param array<string, mixed> $args Validated arguments.
	 * @throws AbilityError On a refusal or failure.
	 */
	abstract public function execute( array $args ): AbilityResult;

	/**
	 * MCP tool name.
	 */
	public function tool(): string {
		return 'eorb_' . str_replace( '-', '_', $this->name() );
	}

	/**
	 * Abilities API name.
	 */
	public function wp_name(): string {
		return 'editorialorbit/' . $this->name();
	}

	/**
	 * Input schema.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		$schema = array(
			'type'                 => 'object',
			'properties'           => (object) $this->input_properties(),
			'additionalProperties' => false,
		);
		if ( array() !== $this->required() ) {
			$schema['required'] = $this->required();
		}

		return $schema;
	}

	/**
	 * MCP annotations.
	 *
	 * @return array<string, bool>
	 */
	public function annotations(): array {
		return 'read' === $this->kind()
			? array( 'readOnlyHint' => true )
			: array(
				'readOnlyHint'    => false,
				'destructiveHint' => false,
			);
	}

	/**
	 * Whether the ability reaches outside the site (only `run-checks` with `include_ai`).
	 */
	public function open_world(): bool {
		return false;
	}

	// Shared schema pieces (agents.md §2.1).

	/**
	 * `taskRef`.
	 *
	 * @return array<string, mixed>
	 */
	protected static function task_ref(): array {
		return array(
			'description' => 'Task ID (482) or reference ("TSK-482").',
			'type'        => array( 'integer', 'string' ),
			'oneOf'       => array(
				array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				array(
					'type'    => 'string',
					'pattern' => '^TSK-[0-9]+$',
				),
			),
		);
	}

	/**
	 * `taskSummary`.
	 *
	 * @return array<string, mixed>
	 */
	public static function task_summary_schema(): array {
		$nullable_string = array( 'type' => array( 'string', 'null' ) );

		return array(
			'type'       => 'object',
			'required'   => array( 'id', 'ref', 'title', 'status', 'url' ),
			'properties' => array(
				'id'           => array( 'type' => 'integer' ),
				'ref'          => array( 'type' => 'string' ),
				'title'        => array( 'type' => 'string' ),
				'status'       => array(
					'type' => 'string',
					'enum' => RestBridge::STATUSES,
				),
				'current_step' => $nullable_string,
				'assignee'     => $nullable_string,
				'due_at'       => $nullable_string,
				'campaign'     => $nullable_string,
				'labels'       => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'url'          => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * `checkResult`.
	 *
	 * @return array<string, mixed>
	 */
	public static function check_result_schema(): array {
		return array(
			'type'       => 'object',
			'required'   => array( 'check', 'passed' ),
			'properties' => array(
				'check'      => array(
					'type' => 'string',
					'enum' => array( 'approval_check', 'seo', 'readability', 'blocked_terms', 'disclosures', 'ai_search_readiness', 'brand_voice' ),
				),
				'passed'     => array( 'type' => 'boolean' ),
				'score'      => array( 'type' => array( 'integer', 'null' ) ),
				'items'      => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'     => array( 'type' => 'string' ),
							'rating' => array(
								'type' => 'string',
								'enum' => array( 'pass', 'improve', 'fail' ),
							),
							'advice' => array( 'type' => 'string' ),
							'quote'  => array( 'type' => 'string' ),
						),
					),
				),
				'checked_at' => array( 'type' => array( 'string', 'null' ) ),
			),
		);
	}

	/**
	 * An object schema.
	 *
	 * @param array<string, mixed> $properties Properties.
	 * @param string[]             $required   Required.
	 * @return array<string, mixed>
	 */
	protected static function object( array $properties, array $required ): array {
		return array(
			'type'       => 'object',
			'required'   => $required,
			'properties' => $properties,
		);
	}
}
