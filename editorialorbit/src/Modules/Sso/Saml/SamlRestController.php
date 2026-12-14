<?php
/**
 * Admin routes for SAML connections: metadata and certificates (rest-api.md §13b).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Saml;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Sso\Connections\CertificateStore;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Connections\MetadataReader;
use EditorialOrbit\Modules\Sso\Connections\SpCertificate;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `POST /sso/connections/{id}/metadata`, `POST|DELETE /sso/connections/{id}/certificates[/{fp}]`,
 * `POST /sso/connections/{id}/sp-certificate`. Capability `eorb_manage_sso`; with
 * `scope=network` the connection is the network's and `manage_network_options` is needed too.
 */
class SamlRestController extends RestController {

	/**
	 * Metadata reader.
	 *
	 * @var MetadataReader
	 */
	private MetadataReader $reader;

	/**
	 * Log.
	 *
	 * @var SsoLog
	 */
	private SsoLog $log;

	/**
	 * Build.
	 *
	 * @param MetadataReader $reader Metadata.
	 * @param SsoLog         $log    Log.
	 */
	public function __construct( MetadataReader $reader, SsoLog $log ) {
		parent::__construct();
		$this->reader = $reader;
		$this->log    = $log;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$base  = '/sso/connections/(?P<id>\d+)';
		$scope = array(
			'scope' => array(
				'type'    => 'string',
				'enum'    => array( 'site', 'network' ),
				'default' => 'site',
			),
		);
		register_rest_route(
			self::NAMESPACE,
			$base . '/metadata',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'metadata' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $scope + array(
					'url'   => array( 'type' => 'string' ),
					'xml'   => array( 'type' => 'string' ),
					'apply' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			$base . '/certificates',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_certificate' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $scope + array(
					'pem' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			$base . '/certificates/(?P<fingerprint>[A-Fa-f0-9:]{64,95})',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'remove_certificate' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $scope,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			$base . '/sp-certificate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'sp_certificate' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $scope + array(
					'action' => array(
						'type'     => 'string',
						'enum'     => array( 'create_next', 'switch' ),
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Permission: `eorb_manage_sso`, plus `manage_network_options` for network connections.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_manage( $request ) {
		$allowed = $this->authorize( 'eorb_manage_sso' );
		if ( true !== $allowed ) {
			return $allowed;
		}
		if ( 'network' === $request->get_param( 'scope' ) && ( ! is_multisite() || ! current_user_can( 'manage_network_options' ) ) ) {
			return $this->forbidden();
		}

		return true;
	}

	/**
	 * Read metadata from `url` or `xml`; apply unless `apply: false`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function metadata( $request ) {
		return $this->respond(
			function () use ( $request ): array {
				[ $connection, $repository ] = $this->connection( $request );
				$url                         = trim( (string) $request->get_param( 'url' ) );
				$xml                         = (string) $request->get_param( 'xml' );
				if ( '' === $url && '' === trim( $xml ) ) {
					throw new RestError( 'eorb_metadata_invalid', esc_html__( 'Paste the metadata address or the metadata file.', 'editorialorbit' ), 400 );
				}
				$parsed = $this->reader->parse( '' !== $url ? $this->reader->fetch( $url ) : $xml );
				$apply  = false !== $request->get_param( 'apply' );
				if ( $apply ) {
					$before = array_column( $connection->idp_certificates(), 'fingerprint_sha256' );
					$repository->update( $connection->id(), MetadataReader::columns( $connection, $parsed, $url ) );
					$this->log->log(
						'sso.metadata_refreshed',
						$connection->id(),
						array(
							'connection' => $connection->slug(),
							'source'     => '' !== $url ? 'url' : 'xml',
						)
					);
					foreach ( $parsed['certificates'] as $cert ) {
						if ( ! in_array( $cert['fingerprint_sha256'], $before, true ) ) {
							$this->log->log(
								'sso.certificate_added',
								$connection->id(),
								array(
									'connection'  => $connection->slug(),
									'fingerprint' => $cert['fingerprint_sha256'],
									'not_after'   => $cert['not_after'],
								)
							);
						}
					}
				}

				return array(
					'entity_id'       => $parsed['entity_id'],
					'sso_url'         => $parsed['sso_url'],
					'slo_url'         => $parsed['slo_url'],
					'certificates'    => array_map(
						static fn( array $c ): array => array(
							'fingerprint_sha256' => $c['fingerprint_sha256'],
							'not_after'          => $c['not_after'],
						),
						$parsed['certificates']
					),
					'name_id_formats' => $parsed['name_id_formats'],
					'applied'         => $apply,
				);
			}
		);
	}

	/**
	 * Add a provider certificate (PEM).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_certificate( $request ) {
		return $this->respond(
			function () use ( $request ): array {
				[ $connection, $repository ] = $this->connection( $request );
				[ $certs, $fingerprint ]     = CertificateStore::with_added( $connection, (string) $request->get_param( 'pem' ) );
				$repository->update( $connection->id(), array( 'idp_certificates' => $certs ) );
				$updated = $connection->with( array( 'idp_certificates' => $certs ) );
				$added   = null;
				foreach ( $certs as $cert ) {
					if ( $cert['fingerprint_sha256'] === $fingerprint ) {
						$added = $cert;
					}
				}
				$this->log->log(
					'sso.certificate_added',
					$connection->id(),
					array(
						'connection'  => $connection->slug(),
						'fingerprint' => $fingerprint,
						'not_after'   => $added['not_after'] ?? null,
					)
				);

				return array( 'certificates' => CertificateStore::for_rest( $updated ) );
			}
		);
	}

	/**
	 * Remove a provider certificate.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove_certificate( $request ) {
		return $this->respond(
			function () use ( $request ): array {
				[ $connection, $repository ] = $this->connection( $request );
				$fingerprint                 = (string) $request->get_param( 'fingerprint' );
				$certs                       = CertificateStore::without( $connection, $fingerprint );
				$repository->update( $connection->id(), array( 'idp_certificates' => $certs ) );
				$this->log->log(
					'sso.certificate_removed',
					$connection->id(),
					array(
						'connection'  => $connection->slug(),
						'fingerprint' => strtolower( str_replace( ':', '', $fingerprint ) ),
					)
				);

				return array( 'certificates' => CertificateStore::for_rest( $connection->with( array( 'idp_certificates' => $certs ) ) ) );
			}
		);
	}

	/**
	 * Make the site's next certificate, or switch to it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function sp_certificate( $request ) {
		return $this->respond(
			function () use ( $request ): array {
				[ $connection, $repository ] = $this->connection( $request );
				$action                      = (string) $request->get_param( 'action' );
				$changed                     = SpCertificate::change( $connection, $action, $repository );
				$view                        = SpCertificate::for_rest( $changed );
				$this->log->log(
					'switch' === $action ? 'sso.sp_certificate_switched' : 'sso.certificate_added',
					$connection->id(),
					array(
						'connection'  => $connection->slug(),
						'kind'        => 'site',
						'fingerprint' => 'switch' === $action ? ( $view['current']['fingerprint'] ?? '' ) : ( $view['next']['fingerprint'] ?? '' ),
					)
				);

				return $view;
			}
		);
	}

	/**
	 * The SAML connection in the URL.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array{0: Connection, 1: ConnectionRepository}
	 * @throws RestError `404 eorb_not_found`; `409 eorb_locked_by_constant`.
	 */
	private function connection( $request ): array {
		if ( SsoSettings::disabled_by_constant() ) {
			throw new RestError( 'eorb_locked_by_constant', esc_html__( 'Single sign-on is turned off in wp-config.php.', 'editorialorbit' ), 409 );
		}
		$repository = new ConnectionRepository( 'network' === $request->get_param( 'scope' ) );
		$connection = $repository->find( (int) $request->get_param( 'id' ) );
		if ( null === $connection || 'saml' !== $connection->protocol() || null !== ( $connection->to_array()['deleted_at'] ?? null ) ) {
			throw new RestError( 'eorb_not_found', esc_html__( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		return array( $connection, $repository );
	}
}
