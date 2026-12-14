<?php
/**
 * Branded login page (EO-ADM-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

defined( 'ABSPATH' ) || exit;

/**
 * Logo, background, button colours and logo link on wp-login.php, on top of the Sign-in page
 * (`LoginScreen`, priority 10) at priority 20, and on WordPress's plain page when the Sign-in page
 * module is off. Continue with Google and Continue with Microsoft keep their official look: only
 * `.button-primary` is recoloured, never `.eo-login-provider`. Without a logo the site icon is
 * used, else WordPress's own.
 */
final class LoginBranding {

	/**
	 * Style handle for the inline rules.
	 */
	public const HANDLE = 'editorialorbit-login-branding';

	/**
	 * Branding settings.
	 *
	 * @var BrandingSettings
	 */
	private BrandingSettings $settings;

	/**
	 * Build the branding.
	 *
	 * @param BrandingSettings $settings Branding settings.
	 */
	public function __construct( BrandingSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook the login page.
	 */
	public function register(): void {
		add_action( 'login_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_filter( 'login_headerurl', array( $this, 'header_url' ), 20 );
		add_filter( 'login_headertext', array( $this, 'header_text' ), 20 );
	}

	/**
	 * `login_enqueue_scripts`: the colour and logo rules.
	 */
	public function enqueue(): void {
		if ( ! $this->settings->enabled() ) {
			return;
		}

		$css = $this->css();
		if ( '' === $css ) {
			return;
		}

		wp_register_style( self::HANDLE, false, array(), EORB_VERSION );
		wp_enqueue_style( self::HANDLE );
		wp_add_inline_style( self::HANDLE, $css );
	}

	/**
	 * `login_headerurl`: the chosen link, else the site's home page.
	 *
	 * @param mixed $url Link so far.
	 * @return mixed
	 */
	public function header_url( $url ) {
		if ( ! $this->settings->enabled() ) {
			return $url;
		}

		$link = $this->settings->text( 'login_logo_url' );

		return '' !== $link ? esc_url( $link ) : home_url( '/' );
	}

	/**
	 * `login_headertext`: on the Sign-in page, the uploaded logo replaces the mark and site name.
	 *
	 * @param mixed $text Header text so far.
	 * @return mixed
	 */
	public function header_text( $text ) {
		if ( ! $this->settings->enabled() || ! is_string( $text ) || ! str_contains( $text, 'eo-login__mark' ) ) {
			return $text;
		}

		$logo = $this->logo_url();
		if ( '' === $logo ) {
			return $text;
		}

		return sprintf(
			'<img class="eo-login__brand-logo" src="%1$s" alt="%2$s" />',
			esc_url( $logo ),
			esc_attr( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) )
		);
	}

	/**
	 * The inline rules.
	 */
	public function css(): string {
		$rules  = array();
		$bg     = $this->settings->color( 'login_bg_color' );
		$button = $this->settings->color( 'login_button_color' );
		$text   = $this->settings->color( 'login_button_text_color' );

		if ( '' !== $bg ) {
			$rules[] = sprintf( 'body.login,body.login.eo-login{background:%s}', $bg );
			$rules[] = sprintf( 'html:has(> body.login){background:%s}', $bg ); // Its own rule: older browsers drop a list with :has().
		}

		if ( '' !== $button || '' !== $text ) {
			$selector = 'body.login #login .button-primary:not(.eo-login-provider),body.login.eo-login #login .button.button-primary:not(.eo-login-provider)';
			$base     = array();
			$hover    = array();
			if ( '' !== $button ) {
				$base[]  = sprintf( 'background:%1$s;border-color:%1$s', $button );
				$hover[] = sprintf( 'background:%1$s;border-color:%1$s', Contrast::shade( $button, 0.12 ) );
			}
			if ( '' !== $text ) {
				$base[]  = sprintf( 'color:%s', $text );
				$hover[] = sprintf( 'color:%s', $text );
			}
			$rules[] = $selector . '{' . implode( ';', $base ) . ';text-shadow:none}';
			$rules[] = self::states( $selector, ':hover' ) . ',' . self::states( $selector, ':active' ) . '{' . implode( ';', $hover ) . '}';
			$rules[] = self::states( $selector, ':focus' ) . '{' . implode( ';', $base ) . '}';
		}

		$logo = $this->logo_url();
		if ( '' !== $logo ) {
			// WordPress's own page shows the logo as the heading link's background.
			$rules[] = sprintf(
				'body.login:not(.eo-login) h1 a{background-image:url("%s");background-size:contain;background-position:center;background-repeat:no-repeat;width:240px;height:80px}',
				esc_url_raw( $logo )
			);
			$rules[] = 'body.login.eo-login .eo-login__brand-logo{display:block;width:auto;height:auto;max-width:240px;max-height:56px}';
		}

		return implode( "\n", $rules );
	}

	/**
	 * The logo: the uploaded one, else the site icon, else '' (WordPress's own).
	 */
	public function logo_url(): string {
		$id = $this->settings->id( 'login_logo_id' );
		if ( $id > 0 ) {
			$url = wp_get_attachment_url( $id );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}

		return has_site_icon() ? (string) get_site_icon_url( 160 ) : '';
	}

	/**
	 * A selector list with a state added to each selector.
	 *
	 * @param string $selectors Comma-separated selectors.
	 * @param string $state     State, e.g. `:hover`.
	 */
	private static function states( string $selectors, string $state ): string {
		return implode( ',', array_map( static fn( string $one ): string => $one . $state, explode( ',', $selectors ) ) );
	}
}
