<?php
/**
 * Shared parts of Google and Microsoft.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Social;

use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Modules\SignIn\Oidc\SignInFailure;

defined( 'ABSPATH' ) || exit;

/**
 * Settings, names and the common error mapping (`access_denied` → cancelled, no failure logged).
 */
abstract class BaseProvider implements Provider {

	/**
	 * Settings.
	 *
	 * @var AuthSettings
	 */
	protected AuthSettings $settings;

	/**
	 * Build it.
	 *
	 * @param AuthSettings $settings Settings.
	 */
	public function __construct( AuthSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Client ID.
	 */
	public function client_id(): string {
		return $this->settings->client_id( $this->key() );
	}

	/**
	 * Client secret.
	 */
	public function client_secret(): string {
		return $this->settings->client_secret( $this->key() );
	}

	/**
	 * Whether the client ID and secret are there.
	 */
	public function configured(): bool {
		return '' !== $this->client_id() && '' !== $this->client_secret();
	}

	/**
	 * Whether the method is switched on and set up: the site's own app, or EditorialOrbit Cloud's
	 * broker when the site has none (R683).
	 */
	public function enabled(): bool {
		return $this->settings->method_on( $this->key() ) && ( $this->configured() || $this->uses_broker() );
	}

	/**
	 * Whether sign-in goes through the EditorialOrbit Cloud broker: no app of the site's own, and
	 * the broker is available (the site's own app always wins, EO-CLD-031).
	 */
	public function uses_broker(): bool {
		return ! $this->configured() && ( new CloudBrokerProvider() )->available();
	}

	/**
	 * Email claim, lower-case.
	 *
	 * @param array<string, mixed> $claims Claims.
	 */
	public function email( array $claims ): string {
		$email = isset( $claims['email'] ) && is_string( $claims['email'] ) ? $claims['email'] : '';

		return is_email( $email ) ? strtolower( $email ) : '';
	}

	/**
	 * Names from `given_name`, `family_name`, `name`.
	 *
	 * @param array<string, mixed> $claims Claims.
	 * @return array{first: string, last: string, display: string}
	 */
	public function names( array $claims ): array {
		$first = isset( $claims['given_name'] ) && is_string( $claims['given_name'] ) ? sanitize_text_field( $claims['given_name'] ) : '';
		$last  = isset( $claims['family_name'] ) && is_string( $claims['family_name'] ) ? sanitize_text_field( $claims['family_name'] ) : '';
		$name  = isset( $claims['name'] ) && is_string( $claims['name'] ) ? sanitize_text_field( $claims['name'] ) : trim( $first . ' ' . $last );

		return array(
			'first'   => $first,
			'last'    => $last,
			'display' => $name,
		);
	}

	/**
	 * Common error mapping.
	 *
	 * @param string $error       Error code.
	 * @param string $description Error description.
	 */
	public function map_error( string $error, string $description ): SignInFailure {
		if ( 'access_denied' === $error && ! str_contains( $description, 'AADSTS65001' ) ) {
			return new SignInFailure( 'cancelled', '' );
		}

		return new SignInFailure( 'provider_error', 'provider_error', array(), substr( preg_replace( '/[^A-Za-z0-9_ .:-]/', '', $error ) ?? '', 0, 60 ) );
	}
}
