<?php
/**
 * `GET|PUT /modules`: Settings › Modules (SCR-SET-04).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Settings\Rest;

use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Settings\ModuleSwitcher;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Lists every module with its state and switches modules on and off
 * (rest-api.md §2; EO-CORE-002, EO-CORE-003, EO-SET-008). `eorb_manage_settings` only.
 *
 * Names and descriptions are translated here, at request time, because the module
 * registry is built during early boot, before translations load.
 */
final class ModulesController extends RestController {

	/**
	 * Switching logic, shared with WP-CLI.
	 *
	 * @var ModuleSwitcher
	 */
	private ModuleSwitcher $switcher;

	/**
	 * Dependency logic.
	 *
	 * @var DependencyResolver
	 */
	private DependencyResolver $resolver;

	/**
	 * Build the controller.
	 *
	 * @param ModuleSwitcher     $switcher Switching logic.
	 * @param DependencyResolver $resolver Dependency logic.
	 */
	public function __construct( ModuleSwitcher $switcher, DependencyResolver $resolver ) {
		parent::__construct();
		$this->switcher  = $switcher;
		$this->resolver  = $resolver;
		$this->rest_base = 'modules';
	}

	/**
	 * Register `GET|PUT /modules`.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						// Required and `object<string,bool>`, but checked in update_item() after the
						// permission check, so a signed-out request gets 401 before any 400.
						'modules'         => array(
							'description' => 'Module key => on (true) or off (false).',
							'required'    => false,
						),
						'confirm'         => array(
							'type'    => 'boolean',
							'default' => false,
						),
						// Storage's "copy back first" choice (R16, EO-STO-009); used once Storage exists (M3).
						'copy_back_first' => array(
							'type'     => 'boolean',
							'required' => false,
						),
					),
				),
			)
		);
	}

	/**
	 * `eorb_manage_settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * `eorb_manage_settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * Every module, in table order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		return rest_ensure_response( $this->modules() );
	}

	/**
	 * Save switches. Keys left out keep their state.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$modules = $request->get_param( 'modules' );
		$confirm = (bool) $request->get_param( 'confirm' );

		$invalid = $this->invalid_params( array( 'modules' => __( 'Send an object of module keys and true or false.', 'editorialorbit' ) ) );

		if ( ! is_array( $modules ) ) {
			return $invalid;
		}

		$requested = array();
		foreach ( $modules as $key => $on ) {
			if ( ! is_bool( $on ) ) {
				return $invalid;
			}
			$requested[ (string) $key ] = $on;
		}

		// Storage refuses through the switcher's hooks: `409 eorb_storage_local_only` (R16) unless
		// `confirm` or `copy_back_first`, and `409 eorb_conflicting_plugin` (EO-STO-010).
		$options = array( 'copy_back_first' => (bool) $request->get_param( 'copy_back_first' ) );

		return $this->respond(
			function () use ( $requested, $confirm, $options ): array {
				$change = $this->switcher->change( $requested, $confirm, get_current_user_id(), ModuleSwitcher::SOURCE_REST, $options );

				return array(
					'modules' => $this->modules(),
					'added'   => $change['added'],
					'removed' => $change['removed'],
				);
			}
		);
	}

	/**
	 * Every module the plugin has code for, as the screen needs it. Modules listed for a later
	 * milestone aren't shown until they ship (ADR-024: no tiers, nothing to upgrade to).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function modules(): array {
		$switches  = $this->switcher->switches();
		$effective = $this->switcher->effective( $switches );
		$items     = array();

		foreach ( $this->switcher->registry()->all() as $key => $definition ) {
			$lock = $this->switcher->lock( $key );
			if ( ModuleSwitcher::LOCK_NOT_AVAILABLE === $lock ) {
				continue;
			}

			$label   = $this->label( $key );
			$refusal = empty( $switches[ $key ] ) && null === $lock ? $this->switcher->enable_error( $key ) : null;
			$reason  = ModuleSwitcher::LOCK_FORCED_OFF === $lock ? __( 'Set in wp-config.php', 'editorialorbit' ) : null;

			$items[] = array(
				'key'           => $key,
				'name'          => $label['name'],
				'description'   => $label['description'],
				'enabled'       => ! empty( $switches[ $key ] ),
				'effective'     => in_array( $key, $effective, true ),
				'depends'       => $this->resolver->dependencies( $key ),
				'dependants'    => $this->resolver->dependants( $key ),
				'locked_reason' => null !== $refusal ? $refusal->get_error_message() : $reason,
				// Why it can't turn on now (`eorb_module_conflict`, `eorb_no_image_editor`), with the plugin's name.
				'locked_code'   => null !== $refusal ? (string) $refusal->get_error_code() : null,
				'locked_plugin' => null !== $refusal ? self::plugin_of( $refusal ) : null,
			);
		}

		return $items;
	}

	/**
	 * Name and one-sentence description (SCR-SET-04 mockup and R48 names). Modules an add-on
	 * registers show their key until the add-on supplies labels.
	 *
	 * @param string $key Module key.
	 * @return array{name: string, description: string}
	 */
	private function label( string $key ): array {
		switch ( $key ) {
			case 'plan':
				return self::pair( __( 'Plan', 'editorialorbit' ), __( 'Calendar, board, list and the task page.', 'editorialorbit' ) );
			case 'workflows':
				return self::pair( __( 'Steps', 'editorialorbit' ), __( 'Review steps and approval before publishing, for the content you choose.', 'editorialorbit' ) );
			case 'briefs':
				return self::pair( __( 'Briefs', 'editorialorbit' ), __( 'A brief beside every draft.', 'editorialorbit' ) );
			case 'plan_pro':
				return self::pair( __( 'Campaigns', 'editorialorbit' ), __( 'Group tasks into campaigns, with a timeline and templates.', 'editorialorbit' ) );
			case 'library':
				return self::pair( __( 'Library', 'editorialorbit' ), __( 'Folders, collections, usage rights and duplicates for your media.', 'editorialorbit' ) );
			case 'storage':
				return self::pair( __( 'Storage & CDN', 'editorialorbit' ), __( 'Keep media in cloud storage and serve it faster.', 'editorialorbit' ) );
			case 'ai':
				return self::pair( __( 'AI', 'editorialorbit' ), __( 'Brief drafts, search titles, alt text and voice checks with your own AI account.', 'editorialorbit' ) );
			case 'analytics':
				return self::pair( __( 'Reports', 'editorialorbit' ), __( 'Visits and search results from Google for every post.', 'editorialorbit' ) );
			case 'feeds':
				return self::pair( __( 'Site feed', 'editorialorbit' ), __( 'A public feed of your published posts.', 'editorialorbit' ) );
			case 'focused_admin':
				return self::pair( __( 'Focused admin', 'editorialorbit' ), __( 'A simpler wp-admin for each role, with your branding.', 'editorialorbit' ) );
			case 'sites':
				return self::pair( __( 'Sites & feeds', 'editorialorbit' ), __( 'Publish to your other WordPress sites and to feeds.', 'editorialorbit' ) );
			case 'sso':
				return self::pair( __( 'Single sign-on', 'editorialorbit' ), __( 'Let people sign in with your company’s own provider.', 'editorialorbit' ) );
			case 'agents':
				return self::pair( __( 'Agent access', 'editorialorbit' ), __( 'Let AI assistants such as Claude and ChatGPT find tasks, write drafts and run checks for the people who connect them.', 'editorialorbit' ) );
			case 'images':
				return self::pair( __( 'Image optimisation', 'editorialorbit' ), __( 'Make uploaded images smaller and faster, on this server.', 'editorialorbit' ) );
			case 'sign_in':
				return self::pair( __( 'Sign-in page', 'editorialorbit' ), __( 'A calmer login page with two-step verification, sign-in links and Google or Microsoft. Off: the WordPress login page stays as it is.', 'editorialorbit' ) );
			default:
				return self::pair( $key, '' );
		}
	}

	/**
	 * The conflicting plugin's name in a refusal's data, or null.
	 *
	 * @param WP_Error $refusal Refusal.
	 */
	private static function plugin_of( WP_Error $refusal ): ?string {
		$data = $refusal->get_error_data();

		return is_array( $data ) && isset( $data['plugin'] ) && is_string( $data['plugin'] ) ? $data['plugin'] : null;
	}

	/**
	 * A name and description pair.
	 *
	 * @param string $name        Name.
	 * @param string $description Description.
	 * @return array{name: string, description: string}
	 */
	private static function pair( string $name, string $description ): array {
		return array(
			'name'        => $name,
			'description' => $description,
		);
	}
}
