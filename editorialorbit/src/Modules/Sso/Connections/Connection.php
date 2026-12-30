<?php
/**
 * One connection to a sign-in provider (a row of `eorb_sso_connections`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable view of a row with its JSON columns decoded. Secrets stay in their stored `eo1:`
 * form; Secrets::decrypt() opens them where they're used.
 *
 * @phpstan-type IdpCert array{fingerprint_sha256: string, pem: string, not_before: string|null, not_after: string|null, source: string, added_at: string}
 * @phpstan-type SpCert array{fingerprint_sha256: string, pem: string, private_key: string, not_after: string|null, state: string}
 * @phpstan-type GroupRule array{group: string, role: string, team_ids: list<int>}
 */
final class Connection {

	public const PROTOCOLS = array( 'saml', 'oidc' );
	public const STATUSES  = array( 'draft', 'tested', 'active', 'off' );
	public const SCOPES    = array( 'site', 'network' );

	/**
	 * Role of an account made at first sign-in, until an administrator chooses another one or a
	 * group rule gives one (R1004): it can only read.
	 */
	public const DEFAULT_ROLE = 'subscriber';

	/**
	 * Added to a network connection's ID in identity links.
	 */
	public const NETWORK_LINK_OFFSET = 1000000000;

	/**
	 * Default `options`.
	 */
	public const DEFAULT_OPTIONS = array(
		'allow_idp_initiated'       => false,
		'sign_requests'             => true,
		'want_assertions_signed'    => true,
		'want_messages_signed'      => false,
		'want_assertions_encrypted' => false,
		'name_id_format'            => 'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent',
		'link_attribute'            => 'NameID',
		'clock_skew_s'              => 120,
		'lowercase_urlencoding'     => false,
		'token_auth'                => 'client_secret_post',
	);

	/**
	 * The decoded row.
	 *
	 * @var array<string, mixed>
	 */
	private array $row;

	/**
	 * Build from a database row (JSON columns still encoded) or an already decoded one.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public function __construct( array $row ) {
		foreach ( array( 'idp_certificates', 'sp_certificates', 'oidc_config', 'options', 'attribute_map', 'group_rules', 'allowed_domains', 'email_domains' ) as $json ) {
			$value = $row[ $json ] ?? null;
			if ( is_string( $value ) ) {
				$decoded      = json_decode( $value, true );
				$row[ $json ] = is_array( $decoded ) ? $decoded : array();
			} elseif ( ! is_array( $value ) ) {
				$row[ $json ] = array();
			}
		}
		$this->row = $row;
	}

	/**
	 * Row ID.
	 */
	public function id(): int {
		return (int) ( $this->row['id'] ?? 0 );
	}

	/**
	 * The `connection_id` used in this site's `eorb_identity_links`. Network connections live in
	 * the main site's table, so their IDs could clash with a site's own connections: links to
	 * them use the ID plus NETWORK_LINK_OFFSET.
	 */
	public function link_id(): int {
		return 'network' === $this->scope() ? self::NETWORK_LINK_OFFSET + $this->id() : $this->id();
	}

	/**
	 * URL slug.
	 */
	public function slug(): string {
		return (string) ( $this->row['slug'] ?? '' );
	}

	/**
	 * `site` or `network`.
	 */
	public function scope(): string {
		return (string) ( $this->row['scope'] ?? 'site' );
	}

	/**
	 * Name shown to admins.
	 */
	public function name(): string {
		return (string) ( $this->row['name'] ?? '' );
	}

	/**
	 * `saml` or `oidc`.
	 */
	public function protocol(): string {
		return (string) ( $this->row['protocol'] ?? 'saml' );
	}

	/**
	 * Preset key.
	 */
	public function preset(): string {
		return (string) ( $this->row['preset'] ?? 'generic_saml' );
	}

	/**
	 * `draft`, `tested`, `active` or `off`.
	 */
	public function status(): string {
		return (string) ( $this->row['status'] ?? 'draft' );
	}

	/**
	 * Whether people can sign in with it.
	 */
	public function is_active(): bool {
		return 'active' === $this->status() && null === ( $this->row['deleted_at'] ?? null );
	}

	/**
	 * Whether a test sign-in has passed at some point (tested, active or off).
	 */
	public function was_tested(): bool {
		return in_array( $this->status(), array( 'tested', 'active', 'off' ), true );
	}

	/**
	 * The button's words: the label, or "Sign in with {name}".
	 */
	public function button_label(): string {
		$label = trim( (string) ( $this->row['button_label'] ?? '' ) );
		/* translators: %s: connection name, e.g. "Lumen SSO". */
		return '' !== $label ? $label : sprintf( __( 'Sign in with %s', 'editorialorbit' ), $this->name() );
	}

	/**
	 * A string column.
	 *
	 * @param string $key Column.
	 */
	public function str( string $key ): string {
		$value = $this->row[ $key ] ?? '';

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * An int column.
	 *
	 * @param string $key Column.
	 */
	public function int( string $key ): int {
		return (int) ( $this->row[ $key ] ?? 0 );
	}

	/**
	 * A decoded JSON column.
	 *
	 * @param string $key Column.
	 * @return array<mixed>
	 */
	public function json( string $key ): array {
		$value = $this->row[ $key ] ?? array();

		return is_array( $value ) ? $value : array();
	}

	/**
	 * One option with the default applied.
	 *
	 * @param string $key Option key.
	 * @return mixed
	 */
	public function option( string $key ) {
		$options = $this->json( 'options' );

		return array_key_exists( $key, $options ) ? $options[ $key ] : ( self::DEFAULT_OPTIONS[ $key ] ?? null );
	}

	/**
	 * Options with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function options(): array {
		return array_merge( self::DEFAULT_OPTIONS, $this->json( 'options' ) );
	}

	/**
	 * Attribute or claim name for a field (`email`, `first_name`, `last_name`, `display_name`, `groups`, `external_id`).
	 *
	 * @param string $field Field.
	 */
	public function attribute( string $field ): string {
		$map = $this->json( 'attribute_map' );

		return isset( $map[ $field ] ) && is_string( $map[ $field ] ) ? $map[ $field ] : '';
	}

	/**
	 * Ordered group rules.
	 *
	 * @return list<GroupRule>
	 */
	public function group_rules(): array {
		$rules = array();
		foreach ( $this->json( 'group_rules' ) as $rule ) {
			if ( ! is_array( $rule ) || ! isset( $rule['group'] ) || ! is_string( $rule['group'] ) ) {
				continue;
			}
			$rules[] = array(
				'group'    => $rule['group'],
				'role'     => isset( $rule['role'] ) && is_string( $rule['role'] ) ? $rule['role'] : '',
				'team_ids' => array_values( array_filter( array_map( 'intval', (array) ( $rule['team_ids'] ?? array() ) ) ) ),
			);
		}

		return $rules;
	}

	/**
	 * Allowed email domains (lower case).
	 *
	 * @return list<string>
	 */
	public function allowed_domains(): array {
		return array_values( array_filter( array_map( static fn( $d ): string => strtolower( trim( (string) $d ) ), $this->json( 'allowed_domains' ) ) ) );
	}

	/**
	 * Work-email domains routed to this connection by Sign in with SSO (EO-AUTH-021).
	 *
	 * @return list<string>
	 */
	public function email_domains(): array {
		return array_values( array_filter( array_map( static fn( $d ): string => strtolower( trim( (string) $d ) ), $this->json( 'email_domains' ) ) ) );
	}

	/**
	 * Whether accounts are made on first sign-in.
	 */
	public function jit_enabled(): bool {
		return 1 === (int) ( $this->row['jit_enabled'] ?? 1 );
	}

	/**
	 * Role for new people, or '' (no access until a group matches).
	 */
	public function default_role(): string {
		return (string) ( $this->row['default_role'] ?? self::DEFAULT_ROLE );
	}

	/**
	 * Whether group rules set roles on every sign-in.
	 */
	public function sync_roles(): bool {
		return 1 === (int) ( $this->row['sync_roles'] ?? 1 );
	}

	/**
	 * Provider certificates.
	 *
	 * @return list<IdpCert>
	 */
	public function idp_certificates(): array {
		/**
		 * Certificates.
		 *
		 * @var list<IdpCert> $certs
		 */
		$certs = array_values( array_filter( $this->json( 'idp_certificates' ), 'is_array' ) );

		return $certs;
	}

	/**
	 * The site's own certificates.
	 *
	 * @return list<SpCert>
	 */
	public function sp_certificates(): array {
		/**
		 * Certificates.
		 *
		 * @var list<SpCert> $certs
		 */
		$certs = array_values( array_filter( $this->json( 'sp_certificates' ), 'is_array' ) );

		return $certs;
	}

	/**
	 * The raw row (JSON decoded). Includes encrypted secrets: never send it as is.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->row;
	}

	/**
	 * A copy with changed columns.
	 *
	 * @param array<string, mixed> $changes Columns.
	 */
	public function with( array $changes ): self {
		return new self( array_merge( $this->row, $changes ) );
	}
}
