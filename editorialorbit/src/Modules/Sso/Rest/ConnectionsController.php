<?php
/**
 * Presets, connections, test sign-in and the network's connections (rest-api.md §13b).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Rest;

use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Sso\Connections\CertificateStore;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Connections\Endpoints;
use EditorialOrbit\Modules\Sso\Connections\Presets;
use EditorialOrbit\Modules\Sso\Connections\SpCertificate;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Modules\Sso\Network\NetworkEvents;
use EditorialOrbit\Modules\Sso\Oidc\Discovery;
use EditorialOrbit\Modules\Sso\Scim\ScimIdCheck;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\Keys;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use EditorialOrbit\Modules\Sso\Test\TestResultStore;
use EditorialOrbit\Plugin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Site routes need `eorb_manage_sso`; the `/network/sso/*` copy (multisite, R55b) needs
 * `manage_network_options` and works on `scope = network` rows. Secrets are write-only:
 * reads return `{set, last4}`.
 */
final class ConnectionsController extends RestController {

	/**
	 * Whether this instance serves the network routes.
	 *
	 * @var bool
	 */
	private bool $network;

	/**
	 * Build.
	 *
	 * @param bool $network Network routes.
	 */
	public function __construct( bool $network = false ) {
		parent::__construct();
		$this->network = $network;
	}

	/**
	 * Connections repository for this instance.
	 */
	private function repo(): ConnectionRepository {
		return new ConnectionRepository( $this->network );
	}

	/**
	 * Log.
	 */
	private function log(): SsoLog {
		return Plugin::instance()->container()->get( SsoLog::class );
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$base  = $this->network ? '/network/sso' : '/sso';
		$perm  = array( $this, 'permission' );
		$ns    = self::NAMESPACE;
		$id_rx = '/connections/(?P<id>\d+)';

		if ( ! $this->network ) {
			register_rest_route(
				$ns,
				'/sso/presets',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'presets' ),
					'permission_callback' => $perm,
				)
			);
		}
		register_rest_route(
			$ns,
			$base . '/connections',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_items' ),
					'permission_callback' => $perm,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => $perm,
				),
			)
		);
		register_rest_route(
			$ns,
			$base . $id_rx,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'read' ),
					'permission_callback' => $perm,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'change' ),
					'permission_callback' => $perm,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove' ),
					'permission_callback' => $perm,
				),
			)
		);
		if ( $this->network ) {
			register_rest_route(
				$ns,
				'/network/sso/settings',
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'network_settings' ),
					'permission_callback' => $perm,
				)
			);
			return;
		}
		register_rest_route(
			$ns,
			'/sso/connections/(?P<id>\d+)/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'start_test' ),
				'permission_callback' => $perm,
			)
		);
		register_rest_route(
			$ns,
			'/sso/connections/(?P<id>\d+)/check',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'check' ),
				'permission_callback' => $perm,
			)
		);
		register_rest_route(
			$ns,
			'/sso/tests/(?P<test_id>[0-9a-f-]{36})',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'test_result' ),
				'permission_callback' => $perm,
			)
		);
	}

	/**
	 * Permission: `eorb_manage_sso`, or `manage_network_options` for network routes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function permission( $request ) {
		unset( $request );
		if ( $this->network ) {
			return is_multisite() && is_user_logged_in() && current_user_can( 'manage_network_options' ) ? true : $this->forbidden();
		}

		return $this->authorize( 'eorb_manage_sso' );
	}

	/**
	 * `GET /sso/presets`.
	 */
	public function presets(): WP_REST_Response {
		$out = array();
		foreach ( Presets::all() as $key => $preset ) {
			$protocol = (string) ( $preset['protocols'][0] ?? 'saml' );
			$out[]    = array(
				'key'        => $key,
				'name'       => $preset['name'],
				'protocols'  => $preset['protocols'],
				'defaults'   => Presets::defaults( $key, $protocol ),
				'labels'     => $preset['labels'],
				'guide_url'  => $preset['guide_url'],
				'scim'       => $preset['scim'],
				'note'       => $preset['note'],
				'groups_fix' => $preset['groups_fix'],
			);
		}

		return rest_ensure_response( $out );
	}

	/**
	 * `GET /sso/connections`.
	 */
	public function list_items(): WP_REST_Response {
		$rows = array();
		foreach ( $this->repo()->all() as $connection ) {
			$rows[] = $this->row( $connection );
		}

		return rest_ensure_response( $rows );
	}

	/**
	 * `GET /sso/connections/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function read( $request ) {
		$connection = $this->find( $request );

		return null === $connection ? $this->not_found() : rest_ensure_response( $this->detail( $connection ) );
	}

	/**
	 * `GET /sso/connections/{id}/check`: Check set-up (R751). Read-only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function check( $request ) {
		$connection = $this->find( $request );
		if ( null === $connection ) {
			return $this->not_found();
		}
		$container = Plugin::instance()->container();
		$check     = new ScimIdCheck(
			$container->has( IdentityLinkRepository::class ) ? $container->get( IdentityLinkRepository::class ) : new IdentityLinkRepository(),
			$container->has( ActivityRepository::class ) ? $container->get( ActivityRepository::class ) : null
		);

		return rest_ensure_response( array( 'checks' => $check->run( $connection ) ) );
	}

	/**
	 * `POST /sso/connections`: a draft.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( $request ) {
		$name     = trim( sanitize_text_field( (string) $request->get_param( 'name' ) ) );
		$protocol = (string) $request->get_param( 'protocol' );
		$preset   = (string) ( $request->get_param( 'preset' ) ?? ( 'oidc' === $protocol ? 'generic_oidc' : 'generic_saml' ) );
		$errors   = array();
		if ( '' === $name || strlen( $name ) > 100 ) {
			$errors['name'] = __( 'Enter a name of up to 100 characters.', 'editorialorbit' );
		}
		if ( ! in_array( $protocol, Connection::PROTOCOLS, true ) ) {
			$errors['protocol'] = __( 'Choose SAML or OpenID Connect.', 'editorialorbit' );
		}
		$definition = Presets::get( $preset );
		if ( null === $definition || ( isset( $errors['protocol'] ) === false && ! in_array( $protocol, (array) $definition['protocols'], true ) ) ) {
			$errors['preset'] = __( 'Choose a provider.', 'editorialorbit' );
		}
		$slug = (string) ( $request->get_param( 'slug' ) ?? '' );
		if ( '' === $slug ) {
			$slug = $this->free_slug( sanitize_title( $name ) );
		} elseif ( 1 !== preg_match( '/^[a-z0-9-]{1,60}$/', $slug ) ) {
			$errors['slug'] = __( 'Use lower-case letters, numbers and hyphens.', 'editorialorbit' );
		}
		if ( array() !== $errors ) {
			return $this->invalid_params( $errors );
		}
		if ( $this->slug_taken( $slug ) ) {
			return $this->error( 'eorb_slug_exists', __( 'Another sign-in provider already uses this address name.', 'editorialorbit' ), 409 );
		}

		$defaults   = Presets::defaults( $preset, $protocol );
		$id         = $this->repo()->insert(
			array(
				'slug'          => $slug,
				'name'          => $name,
				'protocol'      => $protocol,
				'preset'        => $preset,
				'status'        => 'draft',
				'position'      => count( $this->repo()->all() ),
				'attribute_map' => $defaults['attribute_map'],
				'options'       => $defaults['options'],
				'group_rules'   => array(),
				'created_by'    => get_current_user_id(),
			)
		);
		$connection = $this->repo()->find( $id );
		if ( null === $connection ) {
			return $this->not_found();
		}
		if ( 'saml' === $protocol && Keys::available() ) {
			$connection = SpCertificate::ensure( $connection, $this->repo() );
		}
		$this->changed( 'sso.connection_created', $connection, array( 'name', 'protocol', 'preset' ) );

		$response = rest_ensure_response( $this->detail( $connection ) );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * `PATCH /sso/connections/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function change( $request ) {
		$connection = $this->find( $request );
		if ( null === $connection ) {
			return $this->not_found();
		}

		return $this->respond(
			function () use ( $connection, $request ): array {
				$params  = (array) $request->get_json_params();
				$data    = $this->changes( $connection, $params );
				$changed = array_keys( $data );
				if ( array() === $data ) {
					return $this->detail( $connection );
				}
				$this->repo()->update( $connection->id(), $data );
				$fresh = $this->repo()->find( $connection->id() );
				if ( null === $fresh ) {
					throw new RestError( 'eorb_not_found', esc_html__( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
				}
				$action = 'sso.connection_updated';
				if ( isset( $data['status'] ) && $data['status'] !== $connection->status() ) {
					$action = 'active' === $data['status'] ? 'sso.connection_activated' : 'sso.connection_off';
				}
				$this->changed( $action, $fresh, $changed );

				return $this->detail( $fresh );
			}
		);
	}

	/**
	 * `DELETE /sso/connections/{id}` (soft delete; links stay, inactive).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove( $request ) {
		$connection = $this->find( $request );
		if ( null === $connection ) {
			return $this->not_found();
		}
		if ( true !== $request->get_param( 'confirm' ) && 'true' !== $request->get_param( 'confirm' ) && '1' !== (string) $request->get_param( 'confirm' ) ) {
			return $this->invalid_params( array( 'confirm' => __( 'Confirm that you want to remove this sign-in provider.', 'editorialorbit' ) ) );
		}
		if ( $connection->is_active() && $this->is_last_required( $connection ) ) {
			return $this->error( 'eorb_sso_required_last', __( 'Turn off Require single sign-on first: this is the only sign-in provider that\'s on.', 'editorialorbit' ), 409 );
		}
		$this->repo()->soft_delete( $connection->id() );
		$people = 0;
		if ( ! $this->network ) {
			$links  = new IdentityLinkRepository();
			$people = count( $links->people( $connection->link_id() ) );
		}
		$this->changed( 'sso.connection_deleted', $connection, array( 'deleted_at' ) );

		return rest_ensure_response(
			array(
				'deleted'         => true,
				'people_unlinked' => $people,
			)
		);
	}

	/**
	 * `PUT /network/sso/settings`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function network_settings( $request ) {
		$value = $request->get_param( 'allow_site_override' );
		if ( ! is_bool( $value ) ) {
			return $this->invalid_params( array( 'allow_site_override' => __( 'Choose on or off.', 'editorialorbit' ) ) );
		}
		update_site_option( SsoSettings::NETWORK_OPTION, array( 'allow_site_override' => $value ) );

		return rest_ensure_response( array( 'allow_site_override' => $value ) );
	}

	/**
	 * `POST /sso/connections/{id}/test`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function start_test( $request ) {
		$scope      = 'network' === $request->get_param( 'scope' ) ? 'network' : 'site';
		$repo       = new ConnectionRepository( 'network' === $scope );
		$connection = $repo->find( (int) $request->get_param( 'id' ) );
		if ( null === $connection || null !== ( $connection->to_array()['deleted_at'] ?? null ) ) {
			return $this->not_found();
		}
		if ( 'network' === $scope && ! current_user_can( 'manage_network_options' ) ) {
			return $this->forbidden();
		}
		$test_id = Plugin::instance()->container()->get( TestResultStore::class )->start( get_current_user_id(), $connection->id() );

		return rest_ensure_response(
			array(
				'test_id'    => $test_id,
				'start_url'  => add_query_arg(
					array(
						'action'     => 'eorb_sso',
						'connection' => $connection->slug(),
						'eorb_test'  => $test_id,
					),
					wp_login_url()
				),
				'expires_at' => gmdate( 'c', time() + TestResultStore::TTL ),
			)
		);
	}

	/**
	 * `GET /sso/tests/{test_id}` (owner only; others get 404).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function test_result( $request ) {
		$result = Plugin::instance()->container()->get( TestResultStore::class )->get( (string) $request->get_param( 'test_id' ), get_current_user_id() );
		if ( null === $result ) {
			return $this->not_found();
		}
		$attributes = array();
		foreach ( (array) $result['attributes'] as $name => $values ) {
			$attributes[] = array(
				'name'   => (string) $name,
				'values' => array_values( (array) $values ),
			);
		}
		$skew = null;
		foreach ( (array) $result['checks'] as $check ) {
			if ( is_array( $check ) && isset( $check['skew_s'] ) ) {
				$skew = (int) $check['skew_s'];
			}
		}

		return rest_ensure_response(
			array(
				'status'     => 'done' === $result['status'] ? 'done' : 'waiting',
				'passed'     => (bool) $result['passed'],
				'reason'     => (string) ( $result['reason'] ?? '' ),
				'checks'     => array_values( (array) $result['checks'] ),
				'attributes' => $attributes,
				'would'      => $result['would'],
				'skew_s'     => $skew,
			)
		);
	}

	/**
	 * Validate PATCH params into columns.
	 *
	 * @param Connection           $connection Connection.
	 * @param array<string, mixed> $params     Params.
	 * @return array<string, mixed>
	 * @throws RestError On invalid input.
	 */
	private function changes( Connection $connection, array $params ): array {
		$data   = array();
		$errors = array();

		foreach ( array( 'name', 'button_label' ) as $key ) {
			if ( array_key_exists( $key, $params ) ) {
				$value = trim( sanitize_text_field( (string) $params[ $key ] ) );
				if ( ( 'name' === $key && '' === $value ) || strlen( $value ) > 100 ) {
					$errors[ $key ] = __( 'Enter up to 100 characters.', 'editorialorbit' );
					continue;
				}
				$data[ $key ] = $value;
			}
		}
		if ( array_key_exists( 'position', $params ) ) {
			$data['position'] = max( 0, (int) $params['position'] );
		}
		if ( isset( $params['idp'] ) && is_array( $params['idp'] ) ) {
			$map = array(
				'entity_id' => 'idp_entity_id',
				'sso_url'   => 'idp_sso_url',
				'slo_url'   => 'idp_slo_url',
			);
			foreach ( $map as $in => $column ) {
				if ( ! array_key_exists( $in, $params['idp'] ) ) {
					continue;
				}
				$value = trim( (string) $params['idp'][ $in ] );
				if ( 'entity_id' !== $in && '' !== $value && ! wp_http_validate_url( $value ) ) {
					$errors[ 'idp.' . $in ] = __( 'Enter a full https:// address.', 'editorialorbit' );
					continue;
				}
				$data[ $column ] = sanitize_text_field( $value );
			}
		}
		if ( isset( $params['oidc'] ) && is_array( $params['oidc'] ) ) {
			$oidc = $params['oidc'];
			if ( isset( $oidc['issuer'] ) && is_string( $oidc['issuer'] ) && '' !== trim( $oidc['issuer'] ) ) {
				$issuer = untrailingslashit( trim( $oidc['issuer'] ) );
				$config = Plugin::instance()->container()->get( Discovery::class )->fetch( $issuer );

				$data['idp_entity_id'] = '' !== (string) $config['issuer'] ? (string) $config['issuer'] : $issuer;
				$data['oidc_config']   = $config;
			}
			if ( array_key_exists( 'client_id', $oidc ) ) {
				$data['oidc_client_id'] = sanitize_text_field( (string) $oidc['client_id'] );
			}
			if ( isset( $oidc['client_secret'] ) && is_string( $oidc['client_secret'] ) && '' !== $oidc['client_secret'] ) {
				if ( ! Keys::available() ) {
					throw new RestError( 'eorb_weak_salts', esc_html__( 'Set unique WordPress salts or EORB_ENCRYPTION_KEY first.', 'editorialorbit' ), 400 );
				}
				$data['oidc_client_secret'] = Keys::encrypt( $oidc['client_secret'] );
			}
			if ( isset( $oidc['scopes'] ) && is_string( $oidc['scopes'] ) ) {
				$scopes              = preg_replace( '/[^a-zA-Z0-9_:\.\- ]/', '', $oidc['scopes'] );
				$data['oidc_scopes'] = str_contains( ' ' . (string) $scopes . ' ', ' openid ' ) ? trim( (string) $scopes ) : 'openid ' . trim( (string) $scopes );
			}
			if ( isset( $oidc['token_auth'] ) ) {
				if ( ! in_array( $oidc['token_auth'], array( 'client_secret_basic', 'client_secret_post' ), true ) ) {
					$errors['oidc.token_auth'] = __( 'Choose one of the options.', 'editorialorbit' );
				} else {
					$options_now     = $connection->json( 'options' );
					$data['options'] = array_merge( $options_now, array( 'token_auth' => $oidc['token_auth'] ) );
				}
			}
		}
		if ( isset( $params['options'] ) && is_array( $params['options'] ) ) {
			$options = isset( $data['options'] ) && is_array( $data['options'] ) ? $data['options'] : $connection->json( 'options' );
			foreach ( array( 'allow_idp_initiated', 'sign_requests', 'want_assertions_signed', 'want_messages_signed', 'want_assertions_encrypted', 'lowercase_urlencoding' ) as $flag ) {
				if ( array_key_exists( $flag, $params['options'] ) ) {
					$options[ $flag ] = (bool) $params['options'][ $flag ];
				}
			}
			foreach ( array( 'name_id_format', 'link_attribute' ) as $text ) {
				if ( isset( $params['options'][ $text ] ) && is_string( $params['options'][ $text ] ) ) {
					$options[ $text ] = sanitize_text_field( $params['options'][ $text ] );
				}
			}
			if ( isset( $params['options']['clock_skew_s'] ) ) {
				$options['clock_skew_s'] = max( 0, min( 600, (int) $params['options']['clock_skew_s'] ) );
			}
			if ( empty( $options['want_assertions_signed'] ) && empty( $options['want_messages_signed'] ) ) {
				$errors['options'] = __( 'Ask for signed assertions or signed messages: at least one is needed.', 'editorialorbit' );
			}
			$data['options'] = $options;
		}
		if ( isset( $params['attribute_map'] ) && is_array( $params['attribute_map'] ) ) {
			$map = $connection->json( 'attribute_map' );
			foreach ( array( 'email', 'first_name', 'last_name', 'display_name', 'groups', 'external_id' ) as $field ) {
				if ( array_key_exists( $field, $params['attribute_map'] ) ) {
					$map[ $field ] = sanitize_text_field( (string) $params['attribute_map'][ $field ] );
				}
			}
			$data['attribute_map'] = $map;
		}
		if ( array_key_exists( 'group_rules', $params ) ) {
			$data['group_rules'] = $this->group_rules( $params['group_rules'], ! empty( $params['confirm_admin_mapping'] ), $connection );
		}
		foreach ( array( 'jit_enabled', 'sync_roles', 'scim_enabled' ) as $flag ) {
			if ( array_key_exists( $flag, $params ) ) {
				$data[ $flag ] = (bool) $params[ $flag ] ? 1 : 0;
			}
		}
		if ( array_key_exists( 'default_role', $params ) ) {
			$role = (string) $params['default_role'];
			if ( '' !== $role && ( null === get_role( $role ) || 'administrator' === $role ) ) {
				$errors['default_role'] = __( 'Choose a role other than Administrator.', 'editorialorbit' );
			} else {
				$data['default_role'] = $role;
			}
		}
		foreach ( array( 'allowed_domains', 'email_domains' ) as $list ) {
			if ( ! array_key_exists( $list, $params ) ) {
				continue;
			}
			$domains = array();
			foreach ( (array) $params[ $list ] as $domain ) {
				$domain = strtolower( trim( (string) $domain ) );
				if ( '' === $domain ) {
					continue;
				}
				if ( 1 !== preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $domain ) ) {
					$errors[ $list ] = __( 'Enter domain names like lumen.com.', 'editorialorbit' );
					continue 2;
				}
				$domains[] = $domain;
			}
			$domains = array_values( array_unique( $domains ) );
			if ( 'email_domains' === $list ) {
				$this->check_domains_free( $connection, $domains );
			}
			$data[ $list ] = $domains;
		}
		if ( array_key_exists( 'status', $params ) ) {
			$status = (string) $params['status'];
			if ( ! in_array( $status, array( 'active', 'off' ), true ) ) {
				$errors['status'] = __( 'Choose on or off.', 'editorialorbit' );
			} elseif ( 'active' === $status && ! $connection->was_tested() ) {
				throw new RestError( 'eorb_sso_not_tested', esc_html__( 'Test sign-in first.', 'editorialorbit' ), 400 );
			} elseif ( 'off' === $status && $connection->is_active() && $this->is_last_required( $connection ) ) {
				throw new RestError( 'eorb_sso_required_last', esc_html__( 'Turn off Require single sign-on first: this is the only sign-in provider that\'s on.', 'editorialorbit' ), 409 );
			} else {
				$data['status'] = $status;
			}
		}

		if ( array() !== $errors ) {
			throw new RestError(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				esc_html( sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) ) ),
				400,
				array( 'params' => array_map( 'esc_html', $errors ) )
			);
		}

		return $data;
	}

	/**
	 * Clean group rules; mapping to Administrator needs `confirm_admin_mapping`.
	 *
	 * @param mixed      $value      Submitted rules.
	 * @param bool       $confirmed  Whether Administrator mapping was confirmed.
	 * @param Connection $connection Connection.
	 * @return list<array{group: string, role: string, team_ids: list<int>}>
	 * @throws RestError When invalid or unconfirmed.
	 */
	private function group_rules( $value, bool $confirmed, Connection $connection ): array {
		if ( ! is_array( $value ) || count( $value ) > 100 ) {
			throw new RestError( 'rest_invalid_param', esc_html__( 'Send a list of rules.', 'editorialorbit' ), 400, array( 'params' => array( 'group_rules' => esc_html__( 'Send a list of rules.', 'editorialorbit' ) ) ) );
		}
		$rules     = array();
		$had_admin = in_array( 'administrator', array_column( $connection->group_rules(), 'role' ), true );
		$new_admin = false;
		foreach ( $value as $rule ) {
			$group = is_array( $rule ) ? trim( sanitize_text_field( (string) ( $rule['group'] ?? '' ) ) ) : '';
			$role  = is_array( $rule ) ? (string) ( $rule['role'] ?? '' ) : '';
			if ( '' === $group || ( '' !== $role && null === get_role( $role ) ) ) {
				throw new RestError( 'rest_invalid_param', esc_html__( 'Each rule needs a group and an existing role.', 'editorialorbit' ), 400, array( 'params' => array( 'group_rules' => esc_html__( 'Each rule needs a group and an existing role.', 'editorialorbit' ) ) ) );
			}
			$team_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $rule['team_ids'] ?? array() ) ) ) ) );
			if ( 'administrator' === $role ) {
				$new_admin = true;
			}
			$rules[] = array(
				'group'    => $group,
				'role'     => $role,
				'team_ids' => $team_ids,
			);
		}
		if ( $new_admin && ! $had_admin && ! $confirmed ) {
			throw new RestError( 'eorb_sso_admin_mapping_unconfirmed', esc_html__( 'Everyone in this group will be able to change every setting, including single sign-on. Confirm Map to Administrator.', 'editorialorbit' ), 400 );
		}

		return $rules;
	}

	/**
	 * Work-email domains are unique across connections (`409 eorb_sso_domain_in_use`).
	 *
	 * @param Connection         $connection Connection.
	 * @param array<int, string> $domains    Domains.
	 * @throws RestError When another connection has one.
	 */
	private function check_domains_free( Connection $connection, array $domains ): void {
		foreach ( $this->repo()->all() as $other ) {
			if ( $other->id() === $connection->id() ) {
				continue;
			}
			$clash = array_intersect( $domains, $other->email_domains() );
			if ( array() !== $clash ) {
				throw new RestError(
					'eorb_sso_domain_in_use',
					/* translators: 1: domain, 2: connection name. */
					esc_html( sprintf( __( '%1$s already goes to %2$s.', 'editorialorbit' ), (string) reset( $clash ), $other->name() ) ),
					409
				);
			}
		}
	}

	/**
	 * Whether this is the last active connection while Require SSO is on.
	 *
	 * @param Connection $connection Connection.
	 */
	private function is_last_required( Connection $connection ): bool {
		if ( $this->network ) {
			return false;
		}
		if ( ! ( new SsoSettings() )->require_sso_stored() ) {
			return false;
		}
		foreach ( $this->repo()->active() as $active ) {
			if ( $active->id() !== $connection->id() ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A connection from the route.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function find( $request ): ?Connection {
		$connection = $this->repo()->find( (int) $request->get_param( 'id' ) );

		return null === $connection || null !== ( $connection->to_array()['deleted_at'] ?? null ) ? null : $connection;
	}

	/**
	 * Whether a slug is used on this site or the network.
	 *
	 * @param string $slug Slug.
	 */
	private function slug_taken( string $slug ): bool {
		if ( ( new ConnectionRepository() )->slug_taken( $slug ) ) {
			return true;
		}

		return is_multisite() && ( new ConnectionRepository( true ) )->slug_taken( $slug );
	}

	/**
	 * A free slug from a base.
	 *
	 * @param string $base Base.
	 */
	private function free_slug( string $base ): string {
		$base = substr( '' !== $base ? $base : 'sso', 0, 55 );
		$slug = $base;
		$n    = 2;
		while ( $this->slug_taken( $slug ) ) {
			$slug = $base . '-' . $n;
			++$n;
		}

		return $slug;
	}

	/**
	 * Log a connection change; network changes are logged on every site that uses them.
	 *
	 * @param string             $action     Action.
	 * @param Connection         $connection Connection.
	 * @param array<int, string> $keys       Changed keys.
	 */
	private function changed( string $action, Connection $connection, array $keys ): void {
		$keys = array_map(
			static fn( string $k ): string => 'oidc_client_secret' === $k ? '(secret updated)' : $k,
			$keys
		);
		$meta = array(
			'connection' => $connection->slug(),
			'changed'    => array_values( $keys ),
			'scope'      => $connection->scope(),
		);
		$this->log()->log( $action, $connection->id(), $meta, array( 'actor_id' => get_current_user_id() ) );
		if ( $this->network ) {
			NetworkEvents::connection_changed( $connection, $action, get_current_user_id() );
		}
	}

	/**
	 * A list row.
	 *
	 * @param Connection $connection Connection.
	 * @return array<string, mixed>
	 */
	private function row( Connection $connection ): array {
		$expires = null;
		foreach ( $connection->idp_certificates() as $cert ) {
			$after = $cert['not_after'] ?? null;
			if ( is_string( $after ) && ( null === $expires || $after < $expires ) ) {
				$expires = $after;
			}
		}
		$people = $this->network ? 0 : count( ( new IdentityLinkRepository() )->people( $connection->link_id() ) );

		return array(
			'id'               => $connection->id(),
			'slug'             => $connection->slug(),
			'scope'            => $connection->scope(),
			'name'             => $connection->name(),
			'protocol'         => $connection->protocol(),
			'preset'           => $connection->preset(),
			'status'           => $connection->status(),
			'button_label'     => $connection->str( 'button_label' ),
			'position'         => $connection->int( 'position' ),
			'last_test_at'     => self::iso( $connection->str( 'last_test_at' ) ),
			'last_test_result' => $connection->str( 'last_test_result' ),
			'last_login_at'    => self::iso( $connection->str( 'last_login_at' ) ),
			'cert_expires_at'  => $expires,
			'scim_enabled'     => 1 === $connection->int( 'scim_enabled' ),
			'people'           => $people,
		);
	}

	/**
	 * The full connection.
	 *
	 * @param Connection $connection Connection.
	 * @return array<string, mixed>
	 */
	private function detail( Connection $connection ): array {
		$secret = $connection->str( 'oidc_client_secret' );
		$rules  = array();
		$teams  = new TeamRepository();
		foreach ( $connection->group_rules() as $rule ) {
			$rule['missing_team_ids'] = array_values( array_filter( $rule['team_ids'], static fn( int $id ): bool => null === $teams->find( $id ) ) );
			$rules[]                  = $rule;
		}
		$config = $connection->json( 'oidc_config' );

		return array_merge(
			$this->row( $connection ),
			Endpoints::for_rest( $connection ),
			array(
				'endpoints'       => Endpoints::for_rest( $connection )[ 'oidc' === $connection->protocol() ? 'rp' : 'sp' ],
				'idp'             => array(
					'entity_id' => $connection->str( 'idp_entity_id' ),
					'sso_url'   => $connection->str( 'idp_sso_url' ),
					'slo_url'   => $connection->str( 'idp_slo_url' ),
				),
				'metadata_url'    => $connection->str( 'metadata_url' ),
				'oidc'            => array(
					'issuer'        => 'oidc' === $connection->protocol() ? $connection->str( 'idp_entity_id' ) : '',
					'client_id'     => $connection->str( 'oidc_client_id' ),
					'client_secret' => array(
						'set'   => '' !== $secret,
						'last4' => '' === $secret ? '' : Keys::last4( $secret ),
					),
					'scopes'        => $connection->str( 'oidc_scopes' ),
					'token_auth'    => (string) $connection->option( 'token_auth' ),
					'config'        => array() === $config ? null : $config,
				),
				'options'         => $connection->options(),
				'attribute_map'   => $connection->json( 'attribute_map' ),
				'group_rules'     => $rules,
				'jit_enabled'     => $connection->jit_enabled(),
				'default_role'    => $connection->default_role(),
				'allowed_domains' => $connection->allowed_domains(),
				'email_domains'   => $connection->email_domains(),
				'sync_roles'      => $connection->sync_roles(),
				'certificates'    => 'saml' === $connection->protocol() ? CertificateStore::for_rest( $connection ) : array(),
				'sp_certificate'  => 'saml' === $connection->protocol() ? SpCertificate::for_rest( $connection ) : null,
			)
		);
	}

	/**
	 * A database time as ISO 8601 UTC, or null.
	 *
	 * @param string $value Value.
	 */
	private static function iso( string $value ): ?string {
		return '' === $value ? null : gmdate( 'c', (int) strtotime( $value . ' UTC' ) );
	}
}
