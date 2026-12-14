<?php
/**
 * Who the provider says the person is, from a SAML assertion or an OIDC ID token.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Identity;

defined( 'ABSPATH' ) || exit;

/**
 * Parsed, non-secret attributes only: never the raw assertion or token (SSO rule 6).
 */
final class Attributes {

	/**
	 * Provider's stable ID (NameID, the link attribute, `sub` or `oid`).
	 *
	 * @var string
	 */
	public string $external_id;

	/**
	 * Email (lower case), or ''.
	 *
	 * @var string
	 */
	public string $email;

	/**
	 * Whether the provider vouches for the email. SAML assertions are signed by the provider, so
	 * true; OIDC follows `email_verified`.
	 *
	 * @var bool
	 */
	public bool $email_verified;

	/**
	 * First name.
	 *
	 * @var string
	 */
	public string $first_name;

	/**
	 * Last name.
	 *
	 * @var string
	 */
	public string $last_name;

	/**
	 * Display name.
	 *
	 * @var string
	 */
	public string $display_name;

	/**
	 * Group names or IDs.
	 *
	 * @var list<string>
	 */
	public array $groups;

	/**
	 * Whether the provider left groups out (Entra overage).
	 *
	 * @var bool
	 */
	public bool $groups_overage;

	/**
	 * Whether the provider sent a groups attribute at all.
	 *
	 * @var bool
	 */
	public bool $groups_received;

	/**
	 * Session details for sign-out: `session_index`, `name_id`, `name_id_format`, `sid`, `id_token_hint`.
	 *
	 * @var array<string, string>
	 */
	public array $session;

	/**
	 * Every attribute received, name => values (for the test report; no credentials).
	 *
	 * @var array<string, list<string>>
	 */
	public array $raw;

	/**
	 * Build.
	 *
	 * @param array<string, mixed> $values Values by property name.
	 */
	public function __construct( array $values ) {
		$this->external_id     = (string) ( $values['external_id'] ?? '' );
		$this->email           = strtolower( trim( (string) ( $values['email'] ?? '' ) ) );
		$this->email_verified  = (bool) ( $values['email_verified'] ?? false );
		$this->first_name      = trim( (string) ( $values['first_name'] ?? '' ) );
		$this->last_name       = trim( (string) ( $values['last_name'] ?? '' ) );
		$this->display_name    = trim( (string) ( $values['display_name'] ?? '' ) );
		$this->groups          = array_values( array_unique( array_filter( array_map( 'strval', (array) ( $values['groups'] ?? array() ) ), static fn( string $g ): bool => '' !== $g ) ) );
		$this->groups_overage  = (bool) ( $values['groups_overage'] ?? false );
		$this->groups_received = (bool) ( $values['groups_received'] ?? array() !== $this->groups );
		$this->session         = array_map( 'strval', (array) ( $values['session'] ?? array() ) );
		$raw                   = array();
		foreach ( (array) ( $values['raw'] ?? array() ) as $name => $list ) {
			$raw[ (string) $name ] = array_values( array_map( static fn( $v ): string => is_scalar( $v ) ? (string) $v : (string) wp_json_encode( $v ), (array) $list ) );
		}
		$this->raw = $raw;
	}

	/**
	 * The email's domain, or ''.
	 */
	public function email_domain(): string {
		$at = strrpos( $this->email, '@' );

		return false === $at ? '' : substr( $this->email, $at + 1 );
	}

	/**
	 * Name to show: display name, else first + last, else the email.
	 */
	public function name(): string {
		if ( '' !== $this->display_name ) {
			return $this->display_name;
		}
		$full = trim( $this->first_name . ' ' . $this->last_name );

		return '' !== $full ? $full : $this->email;
	}

	/**
	 * Stored copy for the identity link (`attributes` column).
	 *
	 * @return array<string, mixed>
	 */
	public function to_link_attributes(): array {
		return array(
			'email'        => $this->email,
			'first_name'   => $this->first_name,
			'last_name'    => $this->last_name,
			'display_name' => $this->display_name,
			'groups'       => $this->groups,
		);
	}
}
