<?php
/**
 * Presets for Okta, Microsoft Entra ID, Google Workspace and generic providers (sso.md §2.3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Data, not code: a preset only pre-fills values that stay editable under Advanced
 * (EO-SSO-004). `labels` are the provider's own words for the values to copy (step 2).
 */
final class Presets {

	public const KEYS = array( 'okta', 'entra', 'google', 'generic_saml', 'generic_oidc' );

	private const ENTRA_CLAIM = 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/';

	/**
	 * Every preset.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		$saml_names = array(
			'email'        => 'email',
			'first_name'   => 'firstName',
			'last_name'    => 'lastName',
			'display_name' => '',
			'groups'       => 'groups',
			'external_id'  => '',
		);
		$oidc_names = array(
			'email'        => 'email',
			'first_name'   => 'given_name',
			'last_name'    => 'family_name',
			'display_name' => 'name',
			'groups'       => 'groups',
			'external_id'  => 'sub',
		);
		$email      = 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress';
		$persistent = 'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent';

		return array(
			'okta'         => array(
				'key'        => 'okta',
				'name'       => __( 'Okta', 'editorialorbit' ),
				'protocols'  => array( 'saml', 'oidc' ),
				'guide_url'  => 'https://editorialorbit.com/docs/sso/okta',
				'scim'       => true,
				'groups'     => 'names',
				'saml'       => array(
					'attribute_map' => $saml_names,
					'options'       => array(
						'name_id_format'         => $email,
						'want_assertions_signed' => true,
						'want_messages_signed'   => false,
					),
				),
				'oidc'       => array( 'attribute_map' => $oidc_names ),
				'labels'     => array(
					'entity_id'    => __( 'Audience URI (SP Entity ID)', 'editorialorbit' ),
					'acs_url'      => __( 'Single sign-on URL', 'editorialorbit' ),
					'slo_url'      => __( 'Single Logout URL', 'editorialorbit' ),
					'redirect_uri' => __( 'Sign-in redirect URIs', 'editorialorbit' ),
					'logout_uri'   => __( 'Sign-out redirect URIs', 'editorialorbit' ),
				),
				'groups_fix' => __( 'In Okta, add a Group Attribute Statement named groups.', 'editorialorbit' ),
				'note'       => '',
			),
			'entra'        => array(
				'key'        => 'entra',
				'name'       => __( 'Microsoft Entra ID', 'editorialorbit' ),
				'protocols'  => array( 'saml', 'oidc' ),
				'guide_url'  => 'https://editorialorbit.com/docs/sso/entra',
				'scim'       => true,
				'groups'     => 'ids',
				'saml'       => array(
					'attribute_map' => array(
						'email'        => self::ENTRA_CLAIM . 'emailaddress',
						'first_name'   => self::ENTRA_CLAIM . 'givenname',
						'last_name'    => self::ENTRA_CLAIM . 'surname',
						'display_name' => 'http://schemas.microsoft.com/identity/claims/displayname',
						'groups'       => 'http://schemas.microsoft.com/ws/2008/06/identity/claims/groups',
						'external_id'  => '',
					),
					'options'       => array(
						'name_id_format'         => $persistent,
						'want_assertions_signed' => true,
						'want_messages_signed'   => false,
					),
				),
				'oidc'       => array(
					'attribute_map' => array_merge(
						$oidc_names,
						array( 'external_id' => 'oid' )
					),
				),
				'labels'     => array(
					'entity_id'    => __( 'Identifier (Entity ID)', 'editorialorbit' ),
					'acs_url'      => __( 'Reply URL (Assertion Consumer Service URL)', 'editorialorbit' ),
					'slo_url'      => __( 'Logout Url', 'editorialorbit' ),
					'redirect_uri' => __( 'Redirect URI (Web)', 'editorialorbit' ),
					'logout_uri'   => __( 'Front-channel logout URL', 'editorialorbit' ),
				),
				'groups_fix' => __( 'In Entra, add a group claim and send only the groups assigned to the application.', 'editorialorbit' ),
				'note'       => '',
			),
			'google'       => array(
				'key'        => 'google',
				'name'       => __( 'Google Workspace', 'editorialorbit' ),
				'protocols'  => array( 'saml' ),
				'guide_url'  => 'https://editorialorbit.com/docs/sso/google',
				'scim'       => false,
				'groups'     => 'names',
				'saml'       => array(
					'attribute_map' => $saml_names,
					'options'       => array(
						'name_id_format'         => $email,
						'want_assertions_signed' => true,
						'want_messages_signed'   => false,
						'sign_requests'          => false,
					),
				),
				'labels'     => array(
					'entity_id' => __( 'Entity ID', 'editorialorbit' ),
					'acs_url'   => __( 'ACS URL', 'editorialorbit' ),
					'slo_url'   => __( 'Sign-out address', 'editorialorbit' ),
				),
				'groups_fix' => __( 'In Google Admin, add a Group membership mapping named groups.', 'editorialorbit' ),
				'note'       => __( 'Google Workspace can\'t send automatic account updates to custom apps. People are created when they first sign in, and turned off when they\'re removed from the app.', 'editorialorbit' ),
			),
			'generic_saml' => array(
				'key'        => 'generic_saml',
				'name'       => __( 'Other SAML provider', 'editorialorbit' ),
				'protocols'  => array( 'saml' ),
				'guide_url'  => 'https://editorialorbit.com/docs/sso/saml',
				'scim'       => true,
				'groups'     => 'names',
				'saml'       => array(
					'attribute_map' => array_merge( $saml_names, array( 'first_name' => 'firstName' ) ),
					'options'       => array(
						'name_id_format'         => $persistent,
						'want_assertions_signed' => true,
						'want_messages_signed'   => false,
					),
				),
				'labels'     => array(
					'entity_id' => __( 'Entity ID', 'editorialorbit' ),
					'acs_url'   => __( 'Sign-in address (ACS)', 'editorialorbit' ),
					'slo_url'   => __( 'Sign-out address', 'editorialorbit' ),
				),
				'groups_fix' => __( 'In your provider, send an attribute named groups with the person\'s groups.', 'editorialorbit' ),
				'note'       => '',
			),
			'generic_oidc' => array(
				'key'        => 'generic_oidc',
				'name'       => __( 'Other OpenID provider', 'editorialorbit' ),
				'protocols'  => array( 'oidc' ),
				'guide_url'  => 'https://editorialorbit.com/docs/sso/oidc',
				'scim'       => true,
				'groups'     => 'names',
				'oidc'       => array( 'attribute_map' => $oidc_names ),
				'labels'     => array(
					'redirect_uri' => __( 'Redirect address', 'editorialorbit' ),
					'logout_uri'   => __( 'Sign-out redirect address', 'editorialorbit' ),
				),
				'groups_fix' => __( 'In your provider, add a groups claim to the ID token.', 'editorialorbit' ),
				'note'       => '',
			),
		);
	}

	/**
	 * One preset, or null.
	 *
	 * @param string $key Preset key.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $key ): ?array {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Columns a new connection starts with for a preset and protocol.
	 *
	 * @param string $key      Preset key.
	 * @param string $protocol `saml` or `oidc`.
	 * @return array{attribute_map: array<string, string>, options: array<string, mixed>}
	 */
	public static function defaults( string $key, string $protocol ): array {
		$preset = self::get( $key ) ?? self::get( 'saml' === $protocol ? 'generic_saml' : 'generic_oidc' );
		$part   = is_array( $preset ) && isset( $preset[ $protocol ] ) && is_array( $preset[ $protocol ] ) ? $preset[ $protocol ] : array();

		return array(
			'attribute_map' => isset( $part['attribute_map'] ) && is_array( $part['attribute_map'] ) ? $part['attribute_map'] : array(),
			'options'       => array_merge( Connection::DEFAULT_OPTIONS, isset( $part['options'] ) && is_array( $part['options'] ) ? $part['options'] : array() ),
		);
	}
}
