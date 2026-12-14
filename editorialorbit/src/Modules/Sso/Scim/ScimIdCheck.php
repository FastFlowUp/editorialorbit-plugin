<?php
/**
 * Check set-up: do automatic account updates send the same ID people sign in with? (R751)
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Identity\IdentityLinkRepository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * A person's link is keyed on one stable ID (sso.md §4): SCIM `externalId` when provisioned,
 * the SAML NameID or OIDC `oid`/`sub` at sign-in. Microsoft Entra's provisioning sends
 * `mailNickname` as `externalId` by default while sign-in sends the object ID, so a provisioned
 * person's first sign-in finds no link and is refused (`email_in_use`, sso.md open question 4).
 *
 * The check looks at the connection's people added by automatic account updates who haven't
 * signed in yet and warns when:
 * - `id_format`: their `externalId` isn't shaped like the sign-in IDs: GUIDs (object IDs)
 *   for an Entra connection, or when every person who did sign in has a GUID;
 * - `first_sign_in_failed`: their first sign-in in the last 30 days was refused with
 *   `email_in_use` (the sign-in ID didn't match their link).
 * Each warning links to the Entra guide's mapping steps. Nothing is changed.
 *
 * @phpstan-import-type LinkRow from IdentityLinkRepository
 * @phpstan-type CheckResult array{key: string, ok: bool, skipped: bool, message: string, people: list<string>, count: int, guide_url: string}
 */
final class ScimIdCheck {

	/**
	 * The Entra guide's section on matching provisioning to sign-in.
	 */
	public const GUIDE_URL = 'https://editorialorbit.com/docs/sso/entra#match-provisioning-to-sign-in';

	/**
	 * An Entra object ID (and any GUID).
	 */
	public const GUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

	/**
	 * How far back refused first sign-ins count.
	 */
	public const WINDOW_DAYS = 30;

	/**
	 * People shown by name in a warning.
	 */
	private const SHOWN = 5;

	/**
	 * Build.
	 *
	 * @param IdentityLinkRepository  $links    Links.
	 * @param ActivityRepository|null $activity Activity log (refused sign-ins).
	 */
	public function __construct( private IdentityLinkRepository $links, private ?ActivityRepository $activity = null ) {
	}

	/**
	 * The two checks for a connection.
	 *
	 * @param Connection $connection Connection.
	 * @return list<CheckResult>
	 */
	public function run( Connection $connection ): array {
		$rows    = $this->links->search( $connection->link_id(), 'user', array(), 0, 2000 )['rows'];
		$waiting = array_values( array_filter( $rows, static fn( array $r ): bool => 'scim' === $r['source'] && null === $r['last_login_at'] ) );
		$signed  = array_values( array_filter( $rows, static fn( array $r ): bool => null !== $r['last_login_at'] ) );

		if ( array() === $waiting ) {
			$skip = __( 'No one added by automatic account updates is waiting for a first sign-in.', 'editorialorbit' );

			return array( self::result( 'id_format', true, true, $skip, array() ), self::result( 'first_sign_in_failed', true, true, $skip, array() ) );
		}

		return array( $this->id_format( $connection, $waiting, $signed ), $this->failed( $connection, $waiting ) );
	}

	/**
	 * Provisioned IDs shaped unlike the sign-in IDs.
	 *
	 * @param Connection $connection Connection.
	 * @param array      $waiting    Provisioned, never signed in.
	 * @param array      $signed     Signed in at least once.
	 * @phpstan-param list<LinkRow> $waiting
	 * @phpstan-param list<LinkRow> $signed
	 * @return CheckResult
	 */
	private function id_format( Connection $connection, array $waiting, array $signed ): array {
		$expect_guid = array() !== $signed
			? array() === array_filter( $signed, static fn( array $r ): bool => 1 !== preg_match( self::GUID, $r['external_id'] ) )
			: 'entra' === $connection->preset();
		if ( ! $expect_guid ) {
			return self::result( 'id_format', true, true, __( 'There’s no sign-in ID format to compare with yet.', 'editorialorbit' ), array() );
		}

		$odd = array_values( array_filter( $waiting, static fn( array $r ): bool => 1 !== preg_match( self::GUID, $r['external_id'] ) ) );
		if ( array() === $odd ) {
			return self::result( 'id_format', true, false, __( 'Automatic account updates send the same kind of ID people sign in with.', 'editorialorbit' ), array() );
		}

		$nickname = array() !== array_filter( $odd, static fn( array $r ): bool => 1 === preg_match( '/^[A-Za-z0-9._-]+$/', $r['external_id'] ) );
		$message  = $nickname && 'entra' === $connection->preset()
			? __( 'Microsoft Entra is sending each person’s mail nickname as externalId, but they sign in with their object ID, so their first sign-in will be refused. In Entra, change the provisioning mapping so externalId comes from objectId, then restart provisioning.', 'editorialorbit' )
			: __( 'Automatic account updates send an ID that doesn’t look like the ID people sign in with, so their first sign-in will be refused. Change your provider’s provisioning mapping so externalId is the sign-in ID, then restart provisioning.', 'editorialorbit' );

		return self::result( 'id_format', false, false, $message, $odd );
	}

	/**
	 * Provisioned people whose first sign-in was refused with `email_in_use`.
	 *
	 * @param Connection $connection Connection.
	 * @param array      $waiting    Provisioned, never signed in.
	 * @phpstan-param list<LinkRow> $waiting
	 * @return CheckResult
	 */
	private function failed( Connection $connection, array $waiting ): array {
		if ( null === $this->activity ) {
			return self::result( 'first_sign_in_failed', true, true, '', array() );
		}
		$since   = gmdate( 'Y-m-d H:i:s', time() - self::WINDOW_DAYS * DAY_IN_SECONDS );
		$refused = array();
		foreach ( $this->activity->for_object( 'sso', $connection->id(), 1, 500 ) as $row ) {
			if ( 'sso.login_failed' !== $row['action'] || $row['created_at'] < $since ) {
				continue;
			}
			$meta = Json::decode_or( (string) $row['meta'], array() );
			if ( is_array( $meta ) && 'email_in_use' === ( $meta['reason'] ?? '' ) && is_string( $meta['person'] ?? null ) ) {
				$refused[ strtolower( $meta['person'] ) ] = true;
			}
		}

		$hit = array_values( array_filter( $waiting, static fn( array $r ): bool => isset( $refused[ strtolower( (string) $r['email'] ) ] ) ) );
		if ( array() === $hit ) {
			return self::result( 'first_sign_in_failed', true, false, __( 'No first sign-in of someone added by automatic account updates was refused in the last 30 days.', 'editorialorbit' ), array() );
		}

		return self::result(
			'first_sign_in_failed',
			false,
			false,
			__( 'People added by automatic account updates couldn’t sign in the first time: the ID their sign-in sent doesn’t match the one provisioning sent. Make provisioning send the sign-in ID as externalId, then restart provisioning.', 'editorialorbit' ),
			$hit
		);
	}

	/**
	 * One result.
	 *
	 * @param string $key     Key.
	 * @param bool   $ok      Passed.
	 * @param bool   $skipped Nothing to check.
	 * @param string $message Message.
	 * @param array  $people  People it is about.
	 * @phpstan-param list<LinkRow> $people
	 * @return CheckResult
	 */
	private static function result( string $key, bool $ok, bool $skipped, string $message, array $people ): array {
		return array(
			'key'       => $key,
			'ok'        => $ok,
			'skipped'   => $skipped,
			'message'   => $message,
			'people'    => array_map(
				static fn( array $r ): string => (string) ( $r['email'] ?? $r['user_name'] ?? $r['external_id'] ),
				array_slice( $people, 0, self::SHOWN )
			),
			'count'     => count( $people ),
			'guide_url' => $ok ? '' : self::GUIDE_URL,
		);
	}
}
