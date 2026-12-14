<?php
/**
 * Turns validated ID token claims into Attributes (sso.md §2.3 presets).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Identity\Attributes;

defined( 'ABSPATH' ) || exit;

/**
 * - Stable ID: the `external_id` claim of the attribute map (Entra `oid`), else `sub`.
 * - Email: the mapped claim; Entra falls back to `preferred_username` when there's no email.
 *   It counts as verified only when the token says `email_verified: true`.
 * - Groups: the mapped claim; `_claim_names.groups` (Entra overage) marks them as left out.
 * - Session: `sid` and the ID token as `id_token_hint`, which stays only in the person's own
 *   WordPress session record for RP-initiated sign-out (R523). Raw claims for the test report
 *   leave out `nonce`, `at_hash` and `c_hash`.
 */
final class ClaimsMapper {

	/**
	 * Map claims.
	 *
	 * @param Connection           $connection Connection.
	 * @param array<string, mixed> $claims     Validated claims.
	 * @param string               $id_token   The ID token (session only).
	 */
	public static function attributes( Connection $connection, array $claims, string $id_token = '' ): Attributes {
		$claim = static function ( string $field, string $fallback ) use ( $connection, $claims ) {
			$name = $connection->attribute( $field );
			$name = '' !== $name ? $name : $fallback;

			return '' !== $name && array_key_exists( $name, $claims ) ? $claims[ $name ] : null;
		};

		$external = $claim( 'external_id', 'sub' );
		$external = is_scalar( $external ) && '' !== (string) $external ? (string) $external : (string) ( $claims['sub'] ?? '' );

		$email = $claim( 'email', 'email' );
		if ( ( ! is_string( $email ) || '' === $email ) && 'entra' === $connection->preset() && isset( $claims['preferred_username'] ) && is_string( $claims['preferred_username'] ) && str_contains( $claims['preferred_username'], '@' ) ) {
			$email = $claims['preferred_username'];
		}
		$verified = $claims['email_verified'] ?? false;

		$groups   = $claim( 'groups', 'groups' );
		$overage  = isset( $claims['_claim_names'] ) && is_array( $claims['_claim_names'] ) && array_key_exists( 'groups', $claims['_claim_names'] );
		$received = null !== $groups;
		$groups   = is_array( $groups ) ? $groups : ( is_string( $groups ) && '' !== $groups ? array( $groups ) : array() );

		$raw = array();
		foreach ( $claims as $name => $value ) {
			if ( in_array( $name, array( 'nonce', 'at_hash', 'c_hash' ), true ) ) {
				continue;
			}
			$raw[ (string) $name ] = is_array( $value ) ? array_values( $value ) : array( $value );
		}

		$session = array();
		if ( isset( $claims['sid'] ) && is_string( $claims['sid'] ) ) {
			$session['sid'] = $claims['sid'];
		}
		if ( '' !== $id_token ) {
			$session['id_token_hint'] = $id_token;
		}

		return new Attributes(
			array(
				'external_id'     => $external,
				'email'           => is_string( $email ) ? $email : '',
				'email_verified'  => true === $verified || 'true' === $verified,
				'first_name'      => self::text( $claim( 'first_name', 'given_name' ) ),
				'last_name'       => self::text( $claim( 'last_name', 'family_name' ) ),
				'display_name'    => self::text( $claim( 'display_name', 'name' ) ),
				'groups'          => $groups,
				'groups_overage'  => $overage,
				'groups_received' => $received || $overage,
				'session'         => $session,
				'raw'             => $raw,
			)
		);
	}

	/**
	 * A scalar claim as text.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
