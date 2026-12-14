<?php
/**
 * SCIM resources and list responses (RFC 7643, RFC 7644 §3.4.2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

use EditorialOrbit\Modules\Sso\Login\SignInFinisher;
use EditorialOrbit\Support\Dates;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Builds User and Group resources from identity links, and applies `attributes` /
 * `excludedAttributes` (top-level names; `id` and `schemas` always stay).
 */
final class ScimSerializer {

	public const USER_SCHEMA       = 'urn:ietf:params:scim:schemas:core:2.0:User';
	public const GROUP_SCHEMA      = 'urn:ietf:params:scim:schemas:core:2.0:Group';
	public const ENTERPRISE_SCHEMA = 'urn:ietf:params:scim:schemas:extension:enterprise:2.0:User';
	public const LIST_SCHEMA       = 'urn:ietf:params:scim:api:messages:2.0:ListResponse';

	/**
	 * Address of a resource.
	 *
	 * @param string $type `Users` or `Groups`.
	 * @param string $id   SCIM ID.
	 */
	public static function location( string $type, string $id ): string {
		return rest_url( 'editorialorbit/v1/scim/v2/' . $type . '/' . $id );
	}

	/**
	 * A User resource.
	 *
	 * @param array<string, mixed>                        $link   The `user` link row.
	 * @param WP_User|null                                $user   The WordPress user.
	 * @param list<array{value: string, display: string}> $groups Groups.
	 * @return array<string, mixed>
	 */
	public static function user( array $link, ?WP_User $user, array $groups = array() ): array {
		$scim_id = (string) $link['scim_id'];
		$email   = null !== $user ? (string) $user->user_email : (string) ( $link['email'] ?? '' );
		$given   = null !== $user ? (string) $user->first_name : '';
		$family  = null !== $user ? (string) $user->last_name : '';
		$extra   = isset( $link['attributes']['scim'] ) && is_array( $link['attributes']['scim'] ) ? $link['attributes']['scim'] : array();

		$resource = array(
			'schemas'     => array( self::USER_SCHEMA ),
			'id'          => $scim_id,
			'externalId'  => $link['scim_external_id'] ?? null,
			'userName'    => (string) ( $link['user_name'] ?? $email ),
			'name'        => array(
				'givenName'  => $given,
				'familyName' => $family,
				'formatted'  => trim( $given . ' ' . $family ),
			),
			'displayName' => null !== $user ? (string) $user->display_name : (string) ( $link['display_name'] ?? '' ),
			'emails'      => '' === $email ? array() : array(
				array(
					'value'   => $email,
					'type'    => 'work',
					'primary' => true,
				),
			),
			'active'      => 1 === (int) $link['active'] && ( null === $user || ! SignInFinisher::is_turned_off( $user->ID ) ),
			'groups'      => $groups,
			'meta'        => array(
				'resourceType' => 'User',
				'created'      => (string) Dates::to_iso( (string) $link['created_at'] ),
				'lastModified' => (string) Dates::to_iso( (string) $link['updated_at'] ),
				'location'     => self::location( 'Users', $scim_id ),
			),
		);
		if ( isset( $extra[ self::ENTERPRISE_SCHEMA ] ) && is_array( $extra[ self::ENTERPRISE_SCHEMA ] ) ) {
			$resource['schemas'][]               = self::ENTERPRISE_SCHEMA;
			$resource[ self::ENTERPRISE_SCHEMA ] = $extra[ self::ENTERPRISE_SCHEMA ];
		}
		if ( null === $resource['externalId'] ) {
			unset( $resource['externalId'] );
		}

		return $resource;
	}

	/**
	 * A Group resource.
	 *
	 * @param array<string, mixed>                             $group   The `group` row.
	 * @param list<array{value: string, display: string}>|null $members Members, or null to leave them out.
	 * @return array<string, mixed>
	 */
	public static function group( array $group, ?array $members ): array {
		$scim_id  = (string) $group['scim_id'];
		$resource = array(
			'schemas'     => array( self::GROUP_SCHEMA ),
			'id'          => $scim_id,
			'displayName' => (string) $group['display_name'],
			'meta'        => array(
				'resourceType' => 'Group',
				'created'      => (string) Dates::to_iso( (string) $group['created_at'] ),
				'lastModified' => (string) Dates::to_iso( (string) $group['updated_at'] ),
				'location'     => self::location( 'Groups', $scim_id ),
			),
		);
		if ( null !== ( $group['scim_external_id'] ?? null ) && '' !== $group['scim_external_id'] ) {
			$resource['externalId'] = (string) $group['scim_external_id'];
		}
		if ( null !== $members ) {
			$resource['members'] = $members;
		}

		return $resource;
	}

	/**
	 * A ListResponse.
	 *
	 * @param list<array<string, mixed>> $resources Resources.
	 * @param int                        $total     Total results.
	 * @param int                        $start     startIndex (1-based).
	 * @return array<string, mixed>
	 */
	public static function list( array $resources, int $total, int $start ): array {
		return array(
			'schemas'      => array( self::LIST_SCHEMA ),
			'totalResults' => $total,
			'itemsPerPage' => count( $resources ),
			'startIndex'   => $start,
			'Resources'    => $resources,
		);
	}

	/**
	 * Keep or drop top-level attributes.
	 *
	 * @param array<string, mixed> $data       Resource.
	 * @param string               $attributes Comma-separated names to keep, or ''.
	 * @param string               $excluded   Comma-separated names to drop, or ''.
	 * @return array<string, mixed>
	 */
	public static function project( array $data, string $attributes, string $excluded ): array {
		$names  = static fn( string $csv ): array => array_values(
			array_filter(
				array_map(
					static function ( string $name ): string {
						$name = strtolower( trim( $name ) );
						$dot  = strpos( $name, '.' );
						return false === $dot || str_starts_with( $name, 'urn:' ) ? $name : substr( $name, 0, $dot );
					},
					explode( ',', $csv )
				)
			)
		);
		$always = array( 'id', 'schemas' );
		if ( '' !== trim( $attributes ) ) {
			$keep = array_merge( $always, $names( $attributes ) );
			foreach ( array_keys( $data ) as $key ) {
				if ( ! in_array( strtolower( (string) $key ), $keep, true ) ) {
					unset( $data[ $key ] );
				}
			}
		}
		if ( '' !== trim( $excluded ) ) {
			foreach ( $names( $excluded ) as $drop ) {
				foreach ( array_keys( $data ) as $key ) {
					if ( strtolower( (string) $key ) === $drop && ! in_array( $drop, $always, true ) ) {
						unset( $data[ $key ] );
					}
				}
			}
		}

		return $data;
	}
}
