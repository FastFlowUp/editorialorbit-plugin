<?php
/**
 * Register the switched-on abilities with the WordPress Abilities API (WordPress 7.0+,
 * agents.md §10, EO-AGT-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use EditorialOrbit\Modules\Agents\AgentsSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Category `editorialorbit`; names `editorialorbit/<name>`. Execution and permission go through
 * AbilityRegistry (channel `abilities`), so the same checks, limits and call log apply as for
 * MCP. Abilities switched off aren't registered. Nothing here runs below 7.0.
 */
final class WpAbilitiesBridge {

	/**
	 * Build the bridge.
	 *
	 * @param AbilityRegistry $registry Abilities.
	 * @param AgentsSettings  $settings Settings.
	 */
	public function __construct( private AbilityRegistry $registry, private AgentsSettings $settings ) {
	}

	/**
	 * Whether WordPress has the Abilities API.
	 */
	public static function available(): bool {
		return function_exists( 'wp_register_ability' ) && function_exists( 'wp_register_ability_category' );
	}

	/**
	 * `wp_abilities_api_categories_init`.
	 */
	public function register_category(): void {
		if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( 'editorialorbit' ) ) {
			return;
		}
		wp_register_ability_category(
			'editorialorbit',
			array(
				'label'       => __( 'EditorialOrbit', 'editorialorbit' ),
				'description' => __( 'Plan, draft, check and report on editorial tasks.', 'editorialorbit' ),
			)
		);
	}

	/**
	 * `wp_abilities_api_init`: every switched-on ability.
	 */
	public function register_abilities(): void {
		foreach ( $this->registry->all() as $ability ) {
			if ( ! $this->settings->ability_on( $ability->name() ) || ( function_exists( 'wp_has_ability' ) && wp_has_ability( $ability->wp_name() ) ) ) {
				continue;
			}
			$name        = $ability->name();
			$annotations = $ability->annotations();
			/**
			 * The Abilities API name.
			 *
			 * @var lowercase-string&non-falsy-string $wp_name
			 */
			$wp_name = strtolower( $ability->wp_name() );
			wp_register_ability(
				$wp_name,
				array(
					'label'               => $ability->title(),
					'description'         => $ability->description(),
					'category'            => 'editorialorbit',
					'input_schema'        => self::plain( $ability->input_schema() ),
					'output_schema'       => self::plain( $ability->output_schema() ),
					'execute_callback'    => fn( $input = null ) => $this->registry->execute_from_wp( $name, $input ),
					'permission_callback' => fn() => $this->registry->permission_from_wp( $name ),
					'meta'                => array(
						'annotations'  => array(
							'readonly'    => $annotations['readOnlyHint'] ?? false,
							'destructive' => $annotations['destructiveHint'] ?? false,
							'idempotent'  => false,
						),
						'show_in_rest' => true,
					),
				)
			);
		}
	}

	/**
	 * A schema as plain arrays (WordPress's validator doesn't take objects).
	 *
	 * @param array<string, mixed> $schema Schema.
	 * @return array<string, mixed>
	 */
	private static function plain( array $schema ): array {
		$plain = json_decode( (string) wp_json_encode( $schema ), true );

		return is_array( $plain ) ? $plain : array();
	}
}
