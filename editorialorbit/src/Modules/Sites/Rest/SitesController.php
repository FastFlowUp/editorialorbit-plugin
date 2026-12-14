<?php
/**
 * `/sites…` on the main site (rest-api.md §13, M2-T34…T37, T43).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationErrorRepository;
use EditorialOrbit\Modules\Sites\Mappings\MappingRepository;
use EditorialOrbit\Modules\Sites\Pairing\PairingService;
use EditorialOrbit\Modules\Sites\Pause;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SiteService;
use EditorialOrbit\Modules\Sites\SitesSettings;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Writes and the full list need `eorb_manage_integrations`; `GET /sites` with only
 * `eorb_view_plan` answers the picker shape `{id, name, icon_url, environment}` (TC-HUB-008e).
 * `GET /sites/pause` is open to `eorb_view_plan` (the banner); `PUT` needs
 * `eorb_manage_integrations` and `confirm: true`. The routes exist only while the Sites module
 * is loaded.
 */
final class SitesController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param SiteRepository                                             $sites    Sites.
	 * @param PairingService                                             $pairing  Pairing.
	 * @param SiteService                                                $service  Health, structure, mappings.
	 * @param MappingRepository                                          $mappings Mappings.
	 * @param PublishTargetRepository                                    $targets  Targets (post counts).
	 * @param IntegrationErrorRepository                                 $errors   Errors (open counts).
	 * @param Pause                                                      $pause    Pause.
	 * @param SitesSettings                                              $settings Settings.
	 * @param \EditorialOrbit\Modules\Sites\Targets\EnvironmentRule|null $rule Staging rule (pills).
	 */
	public function __construct(
		private SiteRepository $sites,
		private PairingService $pairing,
		private SiteService $service,
		private MappingRepository $mappings,
		private PublishTargetRepository $targets,
		private IntegrationErrorRepository $errors,
		private Pause $pause,
		private SitesSettings $settings,
		private ?\EditorialOrbit\Modules\Sites\Targets\EnvironmentRule $rule = null
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$id_arg = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/sites',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_sites' ),
					'permission_callback' => array( $this, 'can_read_list' ),
					'args'                => array(
						'status'      => array(
							'type' => 'string',
							'enum' => array( 'pending', 'paired', 'offline', 'outdated', 'expired', 'revoked', 'removed' ),
						),
						'environment' => array(
							'type' => 'string',
							'enum' => Site::ENVIRONMENTS,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_site' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'url'         => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 191,
						),
						'name'        => array(
							'type'      => 'string',
							'default'   => '',
							'maxLength' => 191,
						),
						'environment' => array(
							'type'    => 'string',
							'enum'    => Site::ENVIRONMENTS,
							'default' => 'production',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/sites/pause',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_pause' ),
					'permission_callback' => array( $this, 'can_view_plan' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'put_pause' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'paused'         => array(
							'type'     => 'boolean',
							'required' => true,
						),
						'confirm'        => array( 'type' => 'boolean' ),
						'reason'         => array(
							'type'      => 'string',
							'maxLength' => 200,
							'default'   => '',
						),
						'resume_overdue' => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'integer' ),
							'default' => array(),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/sites/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_site' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'patch_site' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $id_arg + array(
						'name'        => array(
							'type'      => 'string',
							'maxLength' => 191,
						),
						'environment' => array(
							'type' => 'string',
							'enum' => Site::ENVIRONMENTS,
						),
						'settings'    => array( 'type' => 'object' ),
						'term_map'    => array( 'type' => 'array' ),
						'author_map'  => array( 'type' => 'array' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_site' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/sites/(?P<id>\d+)/pairing-code',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'pairing_code' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $id_arg,
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/sites/(?P<id>\d+)/refresh',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'refresh_site' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $id_arg,
			)
		);
	}

	/**
	 * `eorb_manage_integrations`.
	 *
	 * @return true|WP_Error
	 */
	public function can_manage() {
		return $this->authorize( 'eorb_manage_integrations' );
	}

	/**
	 * `eorb_view_plan`.
	 *
	 * @return true|WP_Error
	 */
	public function can_view_plan() {
		return current_user_can( 'eorb_manage_integrations' ) ? $this->authorize( 'eorb_manage_integrations' ) : $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * The list: managers, or the picker for people who plan.
	 *
	 * @return true|WP_Error
	 */
	public function can_read_list() {
		return $this->can_view_plan();
	}

	/**
	 * `GET /sites`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function list_sites( WP_REST_Request $request ): WP_REST_Response {
		$this->sites->ensure_local();
		$filters = array_filter(
			array(
				'status'      => (string) $request->get_param( 'status' ),
				'environment' => (string) $request->get_param( 'environment' ),
			)
		);
		$all     = array_values( array_filter( $this->sites->all( $filters ), static fn( Site $s ): bool => Site::STATUS_REMOVED !== $s->status || isset( $filters['status'] ) ) );

		if ( ! current_user_can( 'eorb_manage_integrations' ) ) {
			$picker = array_values(
				array_map(
					static fn( Site $s ): array => array(
						'id'          => $s->id,
						'name'        => $s->label(),
						'icon_url'    => $s->icon_url,
						'environment' => $s->environment,
					),
					array_filter( $all, static fn( Site $s ): bool => $s->is_local || $s->is_connected() )
				)
			);

			return rest_ensure_response( $picker );
		}

		$counts = $this->targets->post_counts();
		$open   = $this->errors->open_by_site();
		$out    = array_map( fn( Site $s ): array => $this->shape( $s, $counts, $open ), $all );

		$response = rest_ensure_response( $out );
		$response->header( 'X-EO-Environment', null === $this->rule ? 'production' : $this->rule->master_environment() );
		$usage = $this->pairing->usage();
		$response->header( 'X-EO-Site-Limit', $usage['used'] . '/' . ( null === $usage['limit'] ? 'unlimited' : (string) $usage['limit'] ) );

		return $response;
	}

	/**
	 * `POST /sites`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_site( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$this->sites->ensure_local();
				$added    = $this->pairing->add( (string) $request->get_param( 'url' ), (string) $request->get_param( 'name' ), (string) $request->get_param( 'environment' ) );
				$response = rest_ensure_response(
					array(
						'site'    => $this->shape( $added['site'] ),
						'pairing' => $added['pairing'],
						'usage'   => $this->pairing->usage(),
					)
				);
				$response->set_status( 201 );

				return $response;
			}
		);
	}

	/**
	 * `GET /sites/{id}`: the site with its mappings and the cached structure.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_site( WP_REST_Request $request ) {
		$site = $this->sites->find( (int) $request->get_param( 'id' ) );
		if ( null === $site || Site::STATUS_REMOVED === $site->status ) {
			return $this->not_found();
		}

		return rest_ensure_response( $this->detail( $site ) );
	}

	/**
	 * `PATCH /sites/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function patch_site( WP_REST_Request $request ) {
		$site = $this->sites->find( (int) $request->get_param( 'id' ) );
		if ( null === $site || Site::STATUS_REMOVED === $site->status ) {
			return $this->not_found();
		}

		$errors   = array();
		$settings = null;
		if ( null !== $request->get_param( 'settings' ) ) {
			$settings = self::clean_settings( (array) $request->get_param( 'settings' ), $errors );
		}
		$term_map = null;
		if ( null !== $request->get_param( 'term_map' ) ) {
			$term_map = array();
			foreach ( (array) $request->get_param( 'term_map' ) as $i => $row ) {
				$row = is_array( $row ) ? $row : array();
				$tt  = (int) ( $row['term_taxonomy_id'] ?? 0 );
				$tax = (string) ( $row['remote_taxonomy'] ?? '' );
				$rid = (int) ( $row['remote_term_id'] ?? 0 );
				if ( $tt <= 0 || $rid <= 0 || ! in_array( $tax, array( 'category', 'post_tag' ), true ) ) {
					$errors[ "term_map[{$i}]" ] = __( 'Choose a term here and a category or tag on the site.', 'editorialorbit' );
					continue;
				}
				$term_map[ $tt . ':' . $tax ] = array(
					'term_taxonomy_id' => $tt,
					'remote_taxonomy'  => $tax,
					'remote_term_id'   => $rid,
				);
			}
			$term_map = array_values( $term_map );
		}
		$author_map = null;
		if ( null !== $request->get_param( 'author_map' ) ) {
			$author_map = array();
			foreach ( (array) $request->get_param( 'author_map' ) as $i => $row ) {
				$row  = is_array( $row ) ? $row : array();
				$user = (int) ( $row['user_id'] ?? 0 );
				$rid  = (int) ( $row['remote_user_id'] ?? 0 );
				if ( $user <= 0 || $rid <= 0 || false === get_userdata( $user ) ) {
					$errors[ "author_map[{$i}]" ] = __( 'Choose a person here and an author on the site.', 'editorialorbit' );
					continue;
				}
				$author_map[ $user ] = array(
					'user_id'        => $user,
					'remote_user_id' => $rid,
				);
			}
			$author_map = array_values( $author_map );
		}
		if ( array() !== $errors ) {
			return $this->invalid_params( $errors );
		}

		$other = array();
		if ( null !== $request->get_param( 'name' ) ) {
			$other['name'] = mb_substr( trim( wp_strip_all_tags( (string) $request->get_param( 'name' ) ) ), 0, 191 );
		}
		if ( null !== $request->get_param( 'environment' ) && ! $site->is_local ) {
			$other['environment'] = (string) $request->get_param( 'environment' );
		}

		$this->service->save_mappings( $site, $settings, $term_map, $author_map, $other );
		$fresh = $this->sites->find( $site->id ) ?? $site;

		return rest_ensure_response( $this->detail( $fresh ) );
	}

	/**
	 * `DELETE /sites/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_site( WP_REST_Request $request ) {
		$site = $this->sites->find( (int) $request->get_param( 'id' ) );
		if ( null === $site || Site::STATUS_REMOVED === $site->status ) {
			return $this->not_found();
		}

		return $this->respond( fn(): array => $this->pairing->remove( $site ) );
	}

	/**
	 * `POST /sites/{id}/pairing-code` (Re-pair).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function pairing_code( WP_REST_Request $request ) {
		$site = $this->sites->find( (int) $request->get_param( 'id' ) );
		if ( null === $site || Site::STATUS_REMOVED === $site->status ) {
			return $this->not_found();
		}

		return $this->respond( fn(): array => $this->pairing->issue( $site ) );
	}

	/**
	 * `POST /sites/{id}/refresh`: health and structure now.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function refresh_site( WP_REST_Request $request ) {
		$site = $this->sites->find( (int) $request->get_param( 'id' ) );
		if ( null === $site || Site::STATUS_REMOVED === $site->status ) {
			return $this->not_found();
		}
		if ( $site->is_local ) {
			$this->sites->ensure_local();
			return rest_ensure_response( $this->detail( $this->sites->find( $site->id ) ?? $site ) );
		}

		$started = microtime( true );
		$outcome = $this->service->refresh( $site );
		$elapsed = (int) round( ( microtime( true ) - $started ) * 1000 );
		$fresh   = $this->sites->find( $site->id ) ?? $site;
		if ( 'ok' !== $outcome['kind'] ) {
			return $this->error(
				'unreachable' === $outcome['kind'] ? 'eorb_site_unreachable' : (string) $outcome['code'],
				'unreachable' === $outcome['kind']
					/* translators: %s: site name. */
					? sprintf( __( 'Couldn’t reach %s', 'editorialorbit' ), $fresh->label() )
					: ( '' !== $outcome['message'] ? $outcome['message'] : __( 'The site refused the request.', 'editorialorbit' ) ),
				502,
				array(
					'kind' => $outcome['kind'],
					'site' => $this->shape( $fresh ),
				)
			);
		}

		return rest_ensure_response( $this->detail( $fresh ) + array( 'elapsed_ms' => $elapsed ) );
	}

	/**
	 * `GET /sites/pause`.
	 */
	public function get_pause(): WP_REST_Response {
		return rest_ensure_response( $this->pause->state() );
	}

	/**
	 * `PUT /sites/pause`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function put_pause( WP_REST_Request $request ) {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return $this->error( 'eorb_confirm_required', __( 'Confirm to change publishing.', 'editorialorbit' ), 400, array( 'params' => array( 'confirm' => __( 'Confirm to change publishing.', 'editorialorbit' ) ) ) );
		}

		return $this->respond(
			fn(): array => $this->pause->set(
				(bool) $request->get_param( 'paused' ),
				get_current_user_id(),
				(string) $request->get_param( 'reason' ),
				array_values( array_map( 'intval', (array) $request->get_param( 'resume_overdue' ) ) )
			)
		);
	}

	/**
	 * The list shape (rest-api.md §13).
	 *
	 * @param Site            $site   Site.
	 * @param array<int, int> $counts Posts by site.
	 * @param array<int, int> $open   Open problems by site.
	 * @return array<string, mixed>
	 */
	public function shape( Site $site, array $counts = array(), array $open = array() ): array {
		$acts_as = is_array( $site->capabilities['acts_as'] ?? null ) ? $site->capabilities['acts_as'] : null;

		return array(
			'id'                     => $site->id,
			'url'                    => $site->url,
			'host'                   => $site->host(),
			'name'                   => $site->label(),
			'own_name'               => $site->name,
			'icon_url'               => $site->icon_url,
			'environment'            => $site->environment,
			'environment_reported'   => $site->environment_reported,
			'is_local'               => $site->is_local,
			'status'                 => $site->status,
			'health_state'           => self::health_state( $site, (int) ( $open[ $site->id ] ?? 0 ) ),
			'connector_version'      => $site->connector_version,
			'connector_core_version' => (string) ( $site->health['connector_core_version'] ?? $site->capabilities['connector_core_version'] ?? '' ),
			'plugin'                 => (string) ( $site->health['plugin'] ?? $site->capabilities['plugin'] ?? '' ),
			'seo_plugin'             => $site->seo_plugin,
			'health'                 => (object) $site->health,
			'timezone'               => $site->is_local ? wp_timezone_string() : (string) ( $site->health['timezone'] ?? '' ),
			'locale'                 => $site->is_local ? get_locale() : $site->locale,
			'acts_as'                => $acts_as,
			'last_seen_at'           => Dates::to_iso( $site->last_seen_at ),
			'last_sync_at'           => Dates::to_iso( $site->last_sync_at ),
			'paired_at'              => Dates::to_iso( $site->paired_at ),
			'open_errors'            => (int) ( $open[ $site->id ] ?? 0 ),
			'posts'                  => (int) ( $counts[ $site->id ] ?? 0 ),
			'flags'                  => $site->flags(),
			'not_sent_from_here'     => null !== $this->rule && $this->rule->blocks( $site ),
			'move_pending'           => true === ( $site->capabilities['move_pending'] ?? false ),
		);
	}

	/**
	 * The single-site shape: the list shape, settings, mappings, structure and this site's
	 * own categories, tags, labels and people to map from.
	 *
	 * @param Site $site Site.
	 * @return array<string, mixed>
	 */
	private function detail( Site $site ): array {
		$structure = $this->sites->structure( $site->id );

		return $this->shape( $site, $this->targets->post_counts(), $this->errors->open_by_site() ) + array(
			'settings'        => $site->effective_settings( $this->settings->defaults() ),
			'term_map'        => $this->mappings->term_maps( $site->id ),
			'author_map'      => $this->mappings->author_maps( $site->id ),
			'structure'       => array(
				'categories' => array_values( is_array( $structure['categories'] ?? null ) ? $structure['categories'] : array() ),
				'tags'       => array_values( is_array( $structure['tags'] ?? null ) ? $structure['tags'] : array() ),
				'authors'    => array_values( is_array( $structure['authors'] ?? null ) ? $structure['authors'] : array() ),
				'post_types' => array_values( is_array( $structure['post_types'] ?? null ) ? $structure['post_types'] : array() ),
				'synced_at'  => $structure['synced_at'] ?? null,
			),
			'broken_mappings' => $site->is_local ? array() : $this->service->broken_mappings( $site->id ),
			'local'           => $site->is_local ? null : self::local_terms(),
		);
	}

	/**
	 * Words for the health pill (SCR-HUB-01): `working`, `attention`, `offline`, `waiting`
	 * (pairing not finished), `expired`.
	 *
	 * @param Site $site Site.
	 * @param int  $open Open problems.
	 */
	private static function health_state( Site $site, int $open ): string {
		if ( $site->is_local ) {
			return 'working';
		}

		return match ( $site->status ) {
			Site::STATUS_PENDING => 'waiting',
			Site::STATUS_OFFLINE => 'offline',
			Site::STATUS_EXPIRED, Site::STATUS_REVOKED => 'expired',
			Site::STATUS_OUTDATED => 'attention',
			default => $open > 0 ? 'attention' : 'working',
		};
	}

	/**
	 * What can be matched on this site: categories, tags, label terms and people who write.
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	private static function local_terms(): array {
		$terms = array();
		foreach ( get_taxonomies( array( 'show_ui' => true ), 'objects' ) as $taxonomy ) {
			$is_label = str_starts_with( $taxonomy->name, 'eorb_' );
			if ( ! in_array( $taxonomy->name, array( 'category', 'post_tag' ), true ) && ! $is_label ) {
				continue;
			}
			$found = get_terms(
				array(
					'taxonomy'   => $taxonomy->name,
					'hide_empty' => false,
					'number'     => 500,
				)
			);
			if ( ! is_array( $found ) ) {
				continue;
			}
			foreach ( $found as $term ) {
				$terms[] = array(
					'term_taxonomy_id' => (int) $term->term_taxonomy_id,
					'name'             => $term->name,
					'taxonomy'         => $taxonomy->name,
					'group'            => (string) $taxonomy->labels->singular_name,
				);
			}
		}

		$users = get_users(
			array(
				'capability' => 'edit_posts',
				'number'     => 500,
				'orderby'    => 'display_name',
				'fields'     => array( 'ID', 'display_name', 'user_email' ),
			)
		);

		return array(
			'terms' => $terms,
			'users' => array_values(
				array_map(
					static fn( $u ): array => array(
						'id'    => (int) $u->ID,
						'name'  => (string) $u->display_name,
						'email' => (string) $u->user_email,
					),
					$users
				)
			),
		);
	}

	/**
	 * Clean a site's settings (EO-HUB-009).
	 *
	 * @param array<mixed, mixed>   $input  Input.
	 * @param array<string, string> $errors Errors, by field.
	 * @return array<string, mixed>
	 */
	private static function clean_settings( array $input, array &$errors ): array {
		$out = array();
		foreach ( array(
			'default_status' => SitesSettings::STATUSES,
			'media_mode'     => SitesSettings::MEDIA_MODES,
			'canonical'      => SitesSettings::CANONICALS,
			'tags'           => Site::TAG_MODES,
		) as $key => $allowed ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			if ( ! in_array( $input[ $key ], $allowed, true ) ) {
				$errors[ "settings.{$key}" ] = __( 'Choose one of the options.', 'editorialorbit' );
				continue;
			}
			$out[ $key ] = $input[ $key ];
		}
		if ( array_key_exists( 'timezone', $input ) ) {
			$tz = (string) $input['timezone'];
			// A site set to a UTC offset reports it as `+05:30` (wp_timezone_string()), R581.
			if ( '' !== $tz && ! in_array( $tz, timezone_identifiers_list(), true ) && 1 !== preg_match( '/^[+-](0\d|1[0-4]):(00|15|30|45)$/', $tz ) ) {
				$errors['settings.timezone'] = __( 'Choose a time zone.', 'editorialorbit' );
			} else {
				$out['timezone'] = $tz;
			}
		}
		foreach ( array( 'default_category', 'default_author' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$out[ $key ] = max( 0, (int) $input[ $key ] );
			}
		}
		if ( array_key_exists( 'previews', $input ) ) {
			$out['previews'] = (bool) $input['previews'];
		}
		// Send custom fields to this site, matched by key (R750).
		if ( array_key_exists( 'sync_fields', $input ) ) {
			$out['sync_fields'] = (bool) $input['sync_fields'];
		}
		// Image sizes for this site (EO-IMG-016): a main-site size slug, or null for the site's own.
		if ( array_key_exists( 'images', $input ) ) {
			$images = is_array( $input['images'] ) ? $input['images'] : array();
			$sizes  = array();
			foreach ( array( 'featured_size', 'share_size' ) as $key ) {
				$slug = $images[ $key ] ?? null;
				if ( null !== $slug && ( ! is_string( $slug ) || 1 !== preg_match( '/^[a-z0-9-]{2,40}$/', $slug ) ) ) {
					$errors[ "settings.images.{$key}" ] = __( 'Choose one of the image sizes.', 'editorialorbit' );
					continue;
				}
				$sizes[ $key ] = $slug;
			}
			if ( array() !== $sizes ) {
				$out['images'] = $sizes;
			}
		}

		return $out;
	}
}
