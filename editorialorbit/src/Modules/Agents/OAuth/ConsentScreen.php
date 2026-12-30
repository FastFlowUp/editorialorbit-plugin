<?php
/**
 * SCR-AGT-02 "Allow {agent} to work for you on {site}?": the OAuth consent page
 * (`admin.php?page=eorb-agent-connect`, EO-AGT-007, EO-AGT-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\OAuth;

use EditorialOrbit\Core\Admin\StandalonePage;
use EditorialOrbit\Modules\Agents\AgentsSettings;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * A standalone page printed on `admin_init` (wp-admin's sign-in redirect, and Require SSO's,
 * apply first). Never framed (`X-Frame-Options: DENY`, `frame-ancestors 'none'`). Allow is a
 * POST with a nonce; the code goes back to the exact registered redirect URI with `state` and
 * `iss` (RFC 9207). Bad links show a page; they are never redirected.
 */
class ConsentScreen {

	public const PAGE  = 'eorb-agent-connect';
	public const NONCE = 'eorb_agent_connect';

	/**
	 * Build the screen.
	 *
	 * @param AuthorizationServer $server   OAuth.
	 * @param AgentsSettings      $settings Settings.
	 */
	public function __construct( private AuthorizationServer $server, private AgentsSettings $settings ) {
	}

	/**
	 * `admin_init`: handle the page and stop.
	 */
	public function maybe_handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only; the POST is checked in handle().
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::PAGE !== $page ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$result = $this->handle( self::read_query(), 'POST' === $method ? self::read_post() : null, wp_get_current_user() );

		if ( 'redirect' === $result['type'] ) {
			wp_redirect( $result['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the client's registered redirect URI, matched exactly.
			exit;
		}

		nocache_headers();
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );
		status_header( $result['status'] );
		echo $result['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in page().
		exit;
	}

	/**
	 * The authorization request's own parameters, sanitised. Anything else in the address is
	 * left out.
	 *
	 * @return array<string, string>
	 */
	public static function read_query(): array {
		$query = array();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- an OAuth authorization request: it changes nothing, and the address is checked against the client's registration.
		foreach ( array( 'response_type', 'code_challenge', 'code_challenge_method', 'scope' ) as $key ) {
			$query[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		$query['redirect_uri'] = isset( $_GET['redirect_uri'] ) && is_string( $_GET['redirect_uri'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_uri'] ) ) : '';
		$query['resource']     = isset( $_GET['resource'] ) && is_string( $_GET['resource'] ) ? esc_url_raw( wp_unslash( $_GET['resource'] ) ) : '';

		// A registered ID (`eoc_…`), or the https address of a metadata document.
		$client_id          = isset( $_GET['client_id'] ) && is_string( $_GET['client_id'] ) ? sanitize_text_field( wp_unslash( $_GET['client_id'] ) ) : '';
		$query['client_id'] = str_starts_with( $client_id, 'https://' ) && isset( $_GET['client_id'] ) && is_string( $_GET['client_id'] ) ? esc_url_raw( wp_unslash( $_GET['client_id'] ) ) : $client_id;

		// `state` goes back to the client unchanged (RFC 6749 §4.1.2), so a text sanitiser that
		// drops parts of it would break the sign-in: only printable ASCII is accepted instead.
		$state = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? wp_unslash( $_GET['state'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked against a strict pattern on the next line.
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$query['state'] = 1 === preg_match( '/^[\x20-\x7E]{1,2048}$/D', $state ) ? $state : '';

		return $query;
	}

	/**
	 * The consent form's fields, sanitised. handle() checks the nonce before it uses the rest.
	 *
	 * @return array{_wpnonce: string, abilities: list<string>, cancel?: string}
	 */
	public static function read_post(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- handle() verifies this nonce first.
		$post = array(
			'_wpnonce'  => isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '',
			'abilities' => isset( $_POST['abilities'] ) && is_array( $_POST['abilities'] ) ? array_values( array_map( 'sanitize_key', wp_unslash( $_POST['abilities'] ) ) ) : array(),
		);
		if ( isset( $_POST['cancel'] ) ) {
			$post['cancel'] = '1';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $post;
	}

	/**
	 * Decide what to do with a request (testable without output).
	 *
	 * @param array<string, mixed>      $query Query parameters.
	 * @param array<string, mixed>|null $post  POST fields, when posted.
	 * @param WP_User                   $user  Signed-in person.
	 * @return array{type: string, url: string, status: int, html: string}
	 */
	public function handle( array $query, ?array $post, WP_User $user ): array {
		$page = static fn( int $status, string $html ): array => array(
			'type'   => 'page',
			'url'    => '',
			'status' => $status,
			'html'   => $html,
		);

		if ( $this->settings->is_off() || ! $this->settings->auth()['oauth'] ) {
			return $page( 403, $this->message( __( 'Agent access is turned off on this site.', 'editorialorbit' ) ) );
		}

		$check = $this->server->check_authorize( $query );
		if ( null === $check['client'] ) {
			return $page( 400, $this->message( __( 'This connection link isn\'t valid. Start again from your AI app.', 'editorialorbit' ) ) );
		}
		if ( ! $check['ok'] ) {
			return $this->back( $check['params'], array( 'error' => (string) $check['error'] ) );
		}
		if ( ! user_can( $user, 'eorb_use_agents' ) ) {
			return $page( 403, $this->message( __( 'You can\'t connect agents on this site. Ask an administrator to give you access.', 'editorialorbit' ), true ) );
		}

		if ( null === $post ) {
			return $page( 200, $this->form( $check['client'], $check['params'], $user ) );
		}

		if ( ! isset( $post['_wpnonce'] ) || ! is_string( $post['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( $post['_wpnonce'] ), self::NONCE ) ) {
			return $page( 400, $this->message( __( 'This page expired. Start again from your AI app.', 'editorialorbit' ) ) );
		}
		if ( isset( $post['cancel'] ) ) {
			return $this->back( $check['params'], array( 'error' => 'access_denied' ) );
		}

		$ticked    = isset( $post['abilities'] ) && is_array( $post['abilities'] ) ? array_map( 'sanitize_key', $post['abilities'] ) : array();
		$abilities = array();
		foreach ( AgentsSettings::rows() as $key => [ , , $names ] ) {
			foreach ( $names as $name ) {
				if ( in_array( $key, $ticked, true ) && $this->settings->ability_on( $name ) ) {
					$abilities[] = $name; // Never more than the site allows.
				}
			}
		}
		$code = $this->server->issue_code( $check['client'], $check['params'], $user, $abilities );

		return $this->back( $check['params'], array( 'code' => $code ) );
	}

	/**
	 * Back to the client with a result, `state` and `iss`.
	 *
	 * @param array<string, string> $params Checked parameters.
	 * @param array<string, string> $result `code` or `error`.
	 * @return array{type: string, url: string, status: int, html: string}
	 */
	private function back( array $params, array $result ): array {
		$args = $result + array( 'iss' => Metadata::issuer() );
		if ( '' !== $params['state'] ) {
			$args['state'] = $params['state'];
		}

		return array(
			'type'   => 'redirect',
			'url'    => add_query_arg( array_map( 'rawurlencode', $args ), $params['redirect_uri'] ),
			'status' => 302,
			'html'   => '',
		);
	}

	/**
	 * The consent form.
	 *
	 * @param array<string, mixed>  $client Client.
	 * @param array<string, string> $params Parameters.
	 * @param WP_User               $user   Person.
	 */
	private function form( array $client, array $params, WP_User $user ): string {
		$name  = (string) $client['name'];
		$site  = (string) get_bloginfo( 'name' );
		$host  = (string) wp_parse_url( $params['redirect_uri'], PHP_URL_HOST );
		$rows  = '';
		$count = 0;
		foreach ( AgentsSettings::rows() as $key => [ $label, $sentence, $names ] ) {
			$on = false;
			foreach ( $names as $ability ) {
				$on = $on || $this->settings->ability_on( $ability );
			}
			if ( ! $on ) {
				continue; // Abilities the site has off can't be given.
			}
			++$count;
			$rows .= sprintf(
				'<li><label class="eo-consent__ability"><input type="checkbox" name="abilities[]" value="%1$s" checked /> <span><strong>%2$s</strong><span class="eo-consent__hint">%3$s</span></span></label></li>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_html( $sentence )
			);
		}

		$action = add_query_arg( array_map( 'rawurlencode', array( 'page' => self::PAGE ) + $params ), admin_url( 'admin.php' ) );
		$mark   = mb_strtoupper( mb_substr( $name, 0, 1 ) );

		$body = sprintf(
			'<div class="eo-consent__logos" aria-hidden="true"><span class="eo-consent__agent">%1$s</span><span class="eo-consent__arrow">→</span><span class="eo-consent__eo">EO</span></div>
			<h1 id="eo-consent-title" tabindex="-1">%2$s</h1>
			<p class="eo-consent__lead">%3$s</p>
			<form method="post" action="%4$s">%5$s
				<fieldset class="eo-consent__card"><legend>%6$s</legend><ul>%7$s</ul></fieldset>
				<p class="eo-consent__hint">%8$s</p>
				<p class="eo-consent__origin">%9$s</p>
				<div class="eo-consent__actions"><button type="submit" name="cancel" value="1" class="eo-button eo-button--tertiary">%10$s</button><button type="submit" name="allow" value="1" class="eo-button eo-button--primary">%11$s</button></div>
			</form>',
			esc_html( $mark ),
			/* translators: 1: agent name, 2: site name. */
			esc_html( sprintf( __( 'Allow %1$s to work for you on %2$s?', 'editorialorbit' ), $name, $site ) ),
			/* translators: 1: person, 2: agent name. */
			esc_html( sprintf( __( 'Signed in as %1$s. %2$s will act as you and can never do more than you can. Everything it does is marked "by agent".', 'editorialorbit' ), $user->display_name, $name ) ),
			esc_url( $action ),
			wp_nonce_field( self::NONCE, '_wpnonce', false, false ),
			/* translators: %s: agent name. */
			esc_html( sprintf( __( '%s will be able to', 'editorialorbit' ), $name ) ),
			0 === $count ? '<li>' . esc_html__( 'Nothing yet: an administrator has switched every ability off.', 'editorialorbit' ) . '</li>' : $rows,
			esc_html__( 'Untick anything you don\'t want this agent to do. You can disconnect it any time from your profile.', 'editorialorbit' ),
			/* translators: %s: host name. */
			esc_html( sprintf( __( 'Wants to connect from %s', 'editorialorbit' ), $host ) ),
			esc_html__( 'Cancel', 'editorialorbit' ),
			esc_html__( 'Allow', 'editorialorbit' )
		);

		return $this->page( $body );
	}

	/**
	 * A one-message page.
	 *
	 * @param string $text Message.
	 * @param bool   $back Whether to link back to EditorialOrbit.
	 */
	private function message( string $text, bool $back = false ): string {
		$link = $back ? sprintf( '<p><a class="eo-button eo-button--secondary" href="%1$s">%2$s</a></p>', esc_url( admin_url( 'admin.php?page=eorb-home' ) ), esc_html__( 'Back to EditorialOrbit', 'editorialorbit' ) ) : '';

		return $this->page( '<h1 id="eo-consent-title" tabindex="-1">' . esc_html( $text ) . '</h1>' . $link );
	}

	/**
	 * The whole document.
	 *
	 * @param string $body Escaped body.
	 */
	private function page( string $body ): string {
		$css = <<<'CSS'
body{margin:0;min-height:100vh;display:grid;place-items:center;background:var(--eo-color-page,#F9FAFB);color:var(--eo-color-ink,#0F172A);font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif}
.eo-consent{box-sizing:border-box;width:min(480px,calc(100vw - 32px));margin:32px 0;padding:32px;background:var(--eo-color-surface,#fff);border:1px solid var(--eo-color-line,#E5E7EB);border-radius:12px;box-shadow:0 1px 2px rgba(15,23,42,.04),0 8px 24px rgba(15,23,42,.06)}
.eo-consent h1{font-size:20px;line-height:1.3;margin:16px 0 8px;outline:none}
.eo-consent__lead,.eo-consent__hint,.eo-consent__origin{color:var(--eo-color-ink-2,#566881);margin:0 0 16px}
.eo-consent__hint{display:block;font-size:13px;margin:2px 0 0}
.eo-consent__logos{display:flex;align-items:center;gap:10px}
.eo-consent__agent,.eo-consent__eo{display:grid;place-items:center;width:40px;height:40px;border-radius:10px;font-weight:600}
.eo-consent__agent{background:var(--eo-color-surface-2,#F3F4F6);color:var(--eo-color-ink,#0F172A)}
.eo-consent__eo{background:var(--eo-color-accent,#6D3FD6);color:#fff}
.eo-consent__arrow{color:var(--eo-color-ink-3,#5F6E85)}
.eo-consent__card{border:1px solid var(--eo-color-line,#E5E7EB);border-radius:10px;padding:12px 16px;margin:0 0 12px}
.eo-consent__card legend{font-weight:600;padding:0 4px}
.eo-consent__card ul{list-style:none;margin:0;padding:0}
.eo-consent__card li{padding:8px 0;border-top:1px solid var(--eo-color-line,#E5E7EB)}
.eo-consent__card li:first-child{border-top:0}
.eo-consent__ability{display:flex;gap:10px;align-items:flex-start;cursor:pointer}
.eo-consent__ability input{margin-top:3px;accent-color:var(--eo-color-accent,#6D3FD6);width:16px;height:16px}
.eo-consent__actions{display:flex;justify-content:flex-end;gap:8px;margin-top:20px}
.eo-button{font:inherit;font-weight:600;border-radius:8px;padding:8px 16px;cursor:pointer;border:1px solid transparent;text-decoration:none;display:inline-block}
.eo-button--primary{background:var(--eo-color-accent,#6D3FD6);color:#fff}
.eo-button--primary:hover{background:var(--eo-color-accent-hover,#592FBC)}
.eo-button--secondary{background:#fff;border-color:var(--eo-color-line-control,#DADCE2);color:var(--eo-color-ink,#0F172A)}
.eo-button--tertiary{background:transparent;color:var(--eo-color-ink-2,#566881)}
.eo-button:focus-visible,.eo-consent__ability input:focus-visible{outline:2px solid var(--eo-color-accent,#6D3FD6);outline-offset:2px}
CSS;

		$deps = array();
		if ( defined( 'EORB_FILE' ) ) {
			$deps[] = 'editorialorbit-tokens';
			if ( ! wp_style_is( 'editorialorbit-tokens', 'registered' ) ) {
				wp_register_style( 'editorialorbit-tokens', plugins_url( 'build/orbit-tokens.css', EORB_FILE ), array(), EORB_VERSION );
			}
		}
		StandalonePage::inline_style( 'editorialorbit-agent-consent', $css, $deps );
		StandalonePage::inline_script( 'editorialorbit-agent-consent', 'document.getElementById("eo-consent-title").focus();' );

		return sprintf(
			'<!DOCTYPE html><html %1$s><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width, initial-scale=1" /><meta name="robots" content="noindex" /><title>%2$s</title>%3$s</head><body class="eo-root"><main class="eo-consent" aria-labelledby="eo-consent-title">%4$s</main>%5$s</body></html>',
			get_language_attributes(),
			esc_html__( 'Connect an agent', 'editorialorbit' ),
			StandalonePage::styles( 'editorialorbit-agent-consent' ),
			$body,
			StandalonePage::scripts( 'editorialorbit-agent-consent' )
		);
	}
}
