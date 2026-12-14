<?php
/**
 * Ends a front-end sign-in request: a redirect or a small page.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Login;

defined( 'ABSPATH' ) || exit;

/**
 * The login controllers never call `exit` themselves; tests swap in a Responder that throws
 * ResponseSent so a whole flow can run inside PHPUnit.
 */
class Responder {

	/**
	 * Redirect and stop. External URLs (provider) are allowed only when `$external` is true.
	 *
	 * @param string $url      Address.
	 * @param bool   $external Whether the address may be off-site (the provider).
	 * @return never
	 */
	public function redirect( string $url, bool $external = false ) {
		if ( $external ) {
			wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the provider's own address from the connection.
		} else {
			wp_safe_redirect( $url );
		}
		exit;
	}

	/**
	 * A small page (test sign-in finished, metadata XML, logout response) and stop.
	 *
	 * @param string $body         Body (already escaped HTML, or XML).
	 * @param string $content_type Content type.
	 * @param int    $status       HTTP status.
	 * @return never
	 */
	public function send( string $body, string $content_type = 'text/html', int $status = 200 ) {
		status_header( $status );
		header( 'Content-Type: ' . $content_type . '; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: no-store' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the caller (HTML) or XML built by the SAML library.
		exit;
	}

	/**
	 * An auto-submitting form (SAML HTTP-POST binding) and stop.
	 *
	 * @param string                $action Address.
	 * @param array<string, string> $fields Hidden fields.
	 * @return never
	 */
	public function post_form( string $action, array $fields ) {
		$inputs = '';
		foreach ( $fields as $name => $value ) {
			$inputs .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		$this->send( '<!DOCTYPE html><html><body onload="document.forms[0].submit()"><form method="post" action="' . esc_url( $action ) . '">' . $inputs . '<noscript><button type="submit">' . esc_html__( 'Continue', 'editorialorbit' ) . '</button></noscript></form></body></html>' );
	}
}
