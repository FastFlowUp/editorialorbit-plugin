<?php
/**
 * One connected agent: a row of `eorb_agent_clients` (EO-AGT-012).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * `user_id` 0 marks an OAuth client that registered but nobody has allowed yet; each person who
 * allows it gets their own row with the same `client_id` (data-model.md A1).
 */
final class AgentClient {

	public const AUTH_APP_PASSWORD = 'app_password';
	public const AUTH_OAUTH        = 'oauth';

	public const STATUS_ACTIVE  = 'active';
	public const STATUS_PAUSED  = 'paused';
	public const STATUS_EXPIRED = 'expired';
	public const STATUS_REVOKED = 'revoked';
	public const STATUS_PENDING = 'pending';

	/**
	 * Build from stored values.
	 *
	 * @param int           $id                Row ID.
	 * @param int           $user_id           The person it works for (0: registered, not allowed yet).
	 * @param string        $name              Name shown to people.
	 * @param string        $auth_type         `app_password` or `oauth`.
	 * @param string|null   $client_id         OAuth client ID.
	 * @param string|null   $app_password_uuid Application password UUID.
	 * @param string[]      $redirect_uris     Registered redirect URIs.
	 * @param string|null   $software_id       RFC 7591 software ID.
	 * @param string[]|null $abilities         Abilities the person allowed (null: all the site allows).
	 * @param string        $status            Status.
	 * @param string|null   $last_used_at      Last call (UTC).
	 * @param string        $created_at        Connected (UTC).
	 * @param string|null   $revoked_at        Disconnected (UTC).
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $user_id,
		public readonly string $name,
		public readonly string $auth_type,
		public readonly ?string $client_id,
		public readonly ?string $app_password_uuid,
		public readonly array $redirect_uris,
		public readonly ?string $software_id,
		public readonly ?array $abilities,
		public readonly string $status,
		public readonly ?string $last_used_at,
		public readonly string $created_at,
		public readonly ?string $revoked_at
	) {
	}

	/**
	 * From a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$uris      = Json::decode_or( isset( $row['redirect_uris'] ) ? (string) $row['redirect_uris'] : null, array() );
		$abilities = Json::decode_or( isset( $row['abilities'] ) ? (string) $row['abilities'] : null, null );

		return new self(
			(int) $row['id'],
			(int) $row['user_id'],
			(string) $row['name'],
			(string) $row['auth_type'],
			isset( $row['client_id'] ) ? (string) $row['client_id'] : null,
			isset( $row['app_password_uuid'] ) ? (string) $row['app_password_uuid'] : null,
			is_array( $uris ) ? array_values( array_map( 'strval', $uris ) ) : array(),
			isset( $row['software_id'] ) ? (string) $row['software_id'] : null,
			is_array( $abilities ) ? array_values( array_map( 'strval', $abilities ) ) : null,
			(string) $row['status'],
			isset( $row['last_used_at'] ) ? (string) $row['last_used_at'] : null,
			(string) $row['created_at'],
			isset( $row['revoked_at'] ) ? (string) $row['revoked_at'] : null
		);
	}

	/**
	 * Whether the person allowed an ability for this agent (the site switch is checked apart).
	 *
	 * @param string $ability Ability name.
	 */
	public function allows( string $ability ): bool {
		return null === $this->abilities || in_array( $ability, $this->abilities, true );
	}
}
