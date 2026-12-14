<?php
/**
 * Continue with Microsoft (auth.md §3.2, EO-AUTH-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Social;

use EditorialOrbit\Modules\SignIn\Oidc\SignInFailure;

defined( 'ABSPATH' ) || exit;

/**
 * Audience `organizations` (default), one tenant, or `common`. The issuer must be
 * `https://login.microsoftonline.com/{tid}/v2.0` for the token's own `tid` (and the chosen
 * tenant). Stable ID `tid:oid`. The email is trusted only for a work account with `xms_edov: true`;
 * personal accounts (tenant `9188040d-…`) are never linked by email.
 */
class MicrosoftProvider extends BaseProvider {

	/**
	 * Tenant of personal Microsoft accounts.
	 */
	public const PERSONAL_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

	/**
	 * `microsoft`.
	 */
	public function key(): string {
		return 'microsoft';
	}

	/**
	 * `Microsoft`.
	 */
	public function name(): string {
		return 'Microsoft';
	}

	/**
	 * Whether the client ID, secret and (for one organisation) tenant are there.
	 */
	public function configured(): bool {
		return parent::configured() && ( 'tenant' !== $this->settings->microsoft_audience() || '' !== $this->settings->microsoft_tenant_id() );
	}

	/**
	 * The authority segment: `organizations`, `common` or the tenant ID.
	 */
	public function authority(): string {
		$audience = $this->settings->microsoft_audience();

		return 'tenant' === $audience ? $this->settings->microsoft_tenant_id() : $audience;
	}

	/**
	 * Discovery address.
	 */
	public function discovery_url(): string {
		$url = 'https://login.microsoftonline.com/' . rawurlencode( $this->authority() ) . '/v2.0/.well-known/openid-configuration';

		/** This filter is documented in src/Modules/SignIn/Social/GoogleProvider.php */
		return (string) apply_filters( 'eorb_auth_discovery_url', $url, 'microsoft' );
	}

	/**
	 * No extra parameters.
	 *
	 * @return array<string, string>
	 */
	public function authorize_params(): array {
		return array();
	}

	/**
	 * `iss` = `https://login.microsoftonline.com/{tid}/v2.0` for the token's `tid`, and the chosen
	 * tenant for **Only our organisation**.
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function issuer_ok( array $claims ): bool {
		$tid = isset( $claims['tid'] ) && is_string( $claims['tid'] ) ? strtolower( $claims['tid'] ) : '';
		if ( '' === $tid || ! isset( $claims['iss'] ) || ! is_string( $claims['iss'] ) ) {
			return false;
		}

		/**
		 * The issuer template for Microsoft (`{tid}` is replaced; tests point it at a stand-in).
		 *
		 * @param string $template Template.
		 */
		$template = (string) apply_filters( 'eorb_auth_microsoft_issuer', 'https://login.microsoftonline.com/{tid}/v2.0' );
		if ( strtolower( $claims['iss'] ) !== strtolower( str_replace( '{tid}', $tid, $template ) ) ) {
			return false;
		}

		$audience = $this->settings->microsoft_audience();
		if ( 'tenant' === $audience ) {
			return $tid === $this->settings->microsoft_tenant_id();
		}
		if ( 'organizations' === $audience ) {
			return self::PERSONAL_TENANT !== $tid;
		}

		return true;
	}

	/**
	 * Another tenant reads "Your account isn't in the allowed organisation."
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function issuer_reason( array $claims ): string {
		$tid = isset( $claims['tid'] ) && is_string( $claims['tid'] ) ? strtolower( $claims['tid'] ) : '';

		return 'tenant' === $this->settings->microsoft_audience() && '' !== $tid && $tid !== $this->settings->microsoft_tenant_id() ? 'not_in_org' : 'provider_error';
	}

	/**
	 * `tid:oid`.
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function stable_id( array $claims ): string {
		$tid = isset( $claims['tid'] ) && is_string( $claims['tid'] ) ? strtolower( $claims['tid'] ) : '';
		$oid = isset( $claims['oid'] ) && is_string( $claims['oid'] ) ? strtolower( $claims['oid'] ) : '';

		return '' === $tid || '' === $oid ? '' : $tid . ':' . $oid;
	}

	/**
	 * Email, or `preferred_username` when it's an address.
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function email( array $claims ): string {
		$email = parent::email( $claims );
		if ( '' === $email && isset( $claims['preferred_username'] ) && is_string( $claims['preferred_username'] ) && is_email( $claims['preferred_username'] ) ) {
			$email = strtolower( $claims['preferred_username'] );
		}

		return $email;
	}

	/**
	 * Work account with `xms_edov: true`; personal accounts never.
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function email_trusted( array $claims ): bool {
		$tid = isset( $claims['tid'] ) && is_string( $claims['tid'] ) ? strtolower( $claims['tid'] ) : '';
		if ( self::PERSONAL_TENANT === $tid ) {
			return false;
		}
		$edov = $claims['xms_edov'] ?? false;

		return true === $edov || 'true' === $edov || 1 === $edov || '1' === $edov;
	}

	/**
	 * Microsoft only refuses linking or creating by an untrusted email.
	 */
	public function needs_trusted_email(): bool {
		return false;
	}

	/**
	 * Nothing beyond the email's domain.
	 *
	 * @param array<string, mixed> $claims Claims.
	 * @param string               $domain The email's domain.
	 */
	public function domain_claims_ok( array $claims, string $domain ): bool {
		unset( $claims, $domain );

		return true;
	}

	/**
	 * `AADSTS65001` / `consent_required` → admin consent; `AADSTS50020` → not in the organisation.
	 *
	 * @param string $error       Error code.
	 * @param string $description Error description.
	 */
	public function map_error( string $error, string $description ): SignInFailure {
		if ( 'consent_required' === $error || str_contains( $description, 'AADSTS65001' ) ) {
			return new SignInFailure( 'consent_required', 'provider_error', array( 'consent_url' => $this->consent_url() ), 'consent' );
		}
		if ( str_contains( $description, 'AADSTS50020' ) ) {
			return new SignInFailure( 'not_in_org', 'provider_error', array(), 'AADSTS50020' );
		}

		return parent::map_error( $error, $description );
	}

	/**
	 * The admin-consent address for the app.
	 */
	public function consent_url(): string {
		$authority = 'common' === $this->authority() ? 'organizations' : $this->authority();

		return add_query_arg(
			array(
				'client_id'    => rawurlencode( $this->client_id() ),
				'redirect_uri' => rawurlencode( add_query_arg( 'action', 'eorb_auth_return', wp_login_url() ) ),
			),
			'https://login.microsoftonline.com/' . rawurlencode( $authority ) . '/adminconsent'
		);
	}
}
