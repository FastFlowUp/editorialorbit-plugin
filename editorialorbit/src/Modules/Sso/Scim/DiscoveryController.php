<?php
/**
 * SCIM discovery: ServiceProviderConfig, ResourceTypes and Schemas (RFC 7644 §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

defined( 'ABSPATH' ) || exit;

/**
 * Declares what we support (PATCH, filter with max 200) and what we don't (bulk, sort, ETags,
 * password change), so providers don't try them.
 */
final class DiscoveryController {

	/**
	 * `GET /ServiceProviderConfig`.
	 *
	 * @return array<string, mixed>
	 */
	public function config(): array {
		return array(
			'schemas'               => array( 'urn:ietf:params:scim:schemas:core:2.0:ServiceProviderConfig' ),
			'documentationUri'      => 'https://editorialorbit.com/docs/sso/scim',
			'patch'                 => array( 'supported' => true ),
			'bulk'                  => array(
				'supported'      => false,
				'maxOperations'  => 0,
				'maxPayloadSize' => 0,
			),
			'filter'                => array(
				'supported'  => true,
				'maxResults' => 200,
			),
			'changePassword'        => array( 'supported' => false ),
			'sort'                  => array( 'supported' => false ),
			'etag'                  => array( 'supported' => false ),
			'authenticationSchemes' => array(
				array(
					'type'        => 'oauthbearertoken',
					'name'        => 'Provisioning key',
					'description' => 'Authorization: Bearer with a provisioning key from Settings › Single sign-on.',
					'primary'     => true,
				),
			),
			'meta'                  => array(
				'resourceType' => 'ServiceProviderConfig',
				'location'     => rest_url( 'editorialorbit/v1/scim/v2/ServiceProviderConfig' ),
			),
		);
	}

	/**
	 * `GET /ResourceTypes`.
	 *
	 * @return array<string, mixed>
	 */
	public function resource_types(): array {
		$types = array(
			array(
				'schemas'          => array( 'urn:ietf:params:scim:schemas:core:2.0:ResourceType' ),
				'id'               => 'User',
				'name'             => 'User',
				'endpoint'         => '/Users',
				'schema'           => ScimSerializer::USER_SCHEMA,
				'schemaExtensions' => array(
					array(
						'schema'   => ScimSerializer::ENTERPRISE_SCHEMA,
						'required' => false,
					),
				),
				'meta'             => array(
					'resourceType' => 'ResourceType',
					'location'     => rest_url( 'editorialorbit/v1/scim/v2/ResourceTypes/User' ),
				),
			),
			array(
				'schemas'  => array( 'urn:ietf:params:scim:schemas:core:2.0:ResourceType' ),
				'id'       => 'Group',
				'name'     => 'Group',
				'endpoint' => '/Groups',
				'schema'   => ScimSerializer::GROUP_SCHEMA,
				'meta'     => array(
					'resourceType' => 'ResourceType',
					'location'     => rest_url( 'editorialorbit/v1/scim/v2/ResourceTypes/Group' ),
				),
			),
		);

		return ScimSerializer::list( $types, count( $types ), 1 );
	}

	/**
	 * `GET /Schemas`.
	 *
	 * @return array<string, mixed>
	 */
	public function schemas(): array {
		$attr = static fn( string $name, string $type = 'string', bool $multi = false, string $mutability = 'readWrite', array $sub = array() ): array => array_filter(
			array(
				'name'          => $name,
				'type'          => $type,
				'multiValued'   => $multi,
				'required'      => 'userName' === $name || ( 'displayName' === $name && array() === $sub ),
				'caseExact'     => false,
				'mutability'    => $mutability,
				'returned'      => 'default',
				'uniqueness'    => 'userName' === $name ? 'server' : 'none',
				'subAttributes' => $sub,
			),
			static fn( $v ) => array() !== $v
		);

		$schemas = array(
			array(
				'id'          => ScimSerializer::USER_SCHEMA,
				'name'        => 'User',
				'description' => 'A person',
				'attributes'  => array(
					$attr( 'userName' ),
					$attr( 'name', 'complex', false, 'readWrite', array( $attr( 'givenName' ), $attr( 'familyName' ), $attr( 'formatted' ) ) ),
					$attr( 'displayName' ),
					$attr( 'emails', 'complex', true, 'readWrite', array( $attr( 'value' ), $attr( 'type' ), $attr( 'primary', 'boolean' ) ) ),
					$attr( 'active', 'boolean' ),
					$attr( 'groups', 'complex', true, 'readOnly', array( $attr( 'value', 'string', false, 'readOnly' ), $attr( 'display', 'string', false, 'readOnly' ) ) ),
				),
			),
			array(
				'id'          => ScimSerializer::GROUP_SCHEMA,
				'name'        => 'Group',
				'description' => 'A group',
				'attributes'  => array(
					$attr( 'displayName' ),
					$attr( 'members', 'complex', true, 'readWrite', array( $attr( 'value' ), $attr( 'display', 'string', false, 'readOnly' ) ) ),
				),
			),
			array(
				'id'          => ScimSerializer::ENTERPRISE_SCHEMA,
				'name'        => 'EnterpriseUser',
				'description' => 'Enterprise User (stored, not used)',
				'attributes'  => array( $attr( 'employeeNumber' ), $attr( 'department' ), $attr( 'organization' ) ),
			),
		);
		foreach ( $schemas as &$schema ) {
			$schema['schemas'] = array( 'urn:ietf:params:scim:schemas:core:2.0:Schema' );
			$schema['meta']    = array(
				'resourceType' => 'Schema',
				'location'     => rest_url( 'editorialorbit/v1/scim/v2/Schemas/' . $schema['id'] ),
			);
		}
		unset( $schema );

		return ScimSerializer::list( $schemas, count( $schemas ), 1 );
	}
}
