<?php
/**
 * `GET|PUT /settings/{tab}`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Settings\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use stdClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and saves one stored settings tab (rest-api.md §2; EO-SET-001, EO-SET-004).
 * The capability is the tab's own; a tab that isn't registered, or whose module is off,
 * answers `404 eorb_tab_hidden`.
 */
final class SettingsController extends RestController {

	/**
	 * Tabs.
	 *
	 * @var SettingsRegistry
	 */
	private SettingsRegistry $registry;

	/**
	 * Option storage.
	 *
	 * @var SettingsRepository
	 */
	private SettingsRepository $repository;

	/**
	 * Build the controller.
	 *
	 * @param SettingsRegistry   $registry   Tabs.
	 * @param SettingsRepository $repository Option storage.
	 */
	public function __construct( SettingsRegistry $registry, SettingsRepository $repository ) {
		parent::__construct();
		$this->registry   = $registry;
		$this->repository = $repository;
		$this->rest_base  = 'settings';
	}

	/**
	 * Register `GET|PUT /settings/{tab}`.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/(?P<tab>[a-z0-9_-]{1,40})',
			array(
				'args' => array(
					'tab' => array(
						'description' => 'Settings tab key.',
						'type'        => 'string',
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						// Required object, checked in update_item() so a signed-out request gets 401 first.
						'values' => array(
							'description' => 'Field key => value.',
							'required'    => false,
						),
					),
				),
			)
		);
	}

	/**
	 * The tab's capability; unknown tabs need any Settings capability (then 404).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->tab_permission( $request );
	}

	/**
	 * As GET.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->tab_permission( $request );
	}

	/**
	 * `{values, locked, secrets}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$schema = $this->available_schema( $request );
		if ( null === $schema ) {
			return $this->hidden();
		}

		return rest_ensure_response( $this->payload( $schema->key() ) );
	}

	/**
	 * Validate and save `values`; answers as GET.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$schema = $this->available_schema( $request );
		if ( null === $schema ) {
			return $this->hidden();
		}

		$values = $request->get_param( 'values' );
		if ( ! is_array( $values ) ) {
			return $this->invalid_params( array( 'values' => __( 'Send an object of settings.', 'editorialorbit' ) ) );
		}

		$tab = $schema->key();

		return $this->respond(
			function () use ( $tab, $values ): array {
				$this->repository->save( $tab, $values, get_current_user_id() );

				return $this->payload( $tab );
			}
		);
	}

	/**
	 * The response body.
	 *
	 * @param string $tab Tab key.
	 * @return array{values: array<string, mixed>|stdClass, locked: array<string, string>|stdClass, secrets: array<string, array<string, mixed>>|stdClass}
	 */
	private function payload( string $tab ): array {
		$values  = $this->repository->all( $tab );
		$locked  = $this->repository->locked( $tab );
		$secrets = $this->repository->secrets( $tab );

		return array(
			'values'  => array() === $values ? new stdClass() : $values,
			'locked'  => array() === $locked ? new stdClass() : $locked,
			// Write-only: `{set, last4, locked, unavailable}`, never the value (security.md §2).
			'secrets' => array() === $secrets ? new stdClass() : $secrets,
		);
	}

	/**
	 * Permission for the tab in the URL.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	private function tab_permission( $request ) {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}

		// A connected site keeps only the Related posts and Updated date settings (R946).
		if ( ! SettingsRegistry::open_here( (string) $request->get_param( 'tab' ) ) ) {
			return $this->error( 'eorb_connected_site', __( 'This site receives its settings from its main site.', 'editorialorbit' ), 403 );
		}

		$schema = $this->registry->schema( (string) $request->get_param( 'tab' ) );
		if ( null !== $schema ) {
			return $this->authorize( $schema->capability() );
		}

		return $this->registry->user_can_open_settings( get_current_user_id() ) ? true : $this->forbidden();
	}

	/**
	 * The registered tab when its module is on, else null.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function available_schema( $request ): ?TabSchema {
		$schema = $this->registry->schema( (string) $request->get_param( 'tab' ) );

		return null !== $schema && $this->registry->schema_available( $schema ) ? $schema : null;
	}

	/**
	 * `404 eorb_tab_hidden`.
	 */
	private function hidden(): WP_Error {
		return $this->error( 'eorb_tab_hidden', __( 'This settings tab isn\'t available.', 'editorialorbit' ), 404 );
	}
}
