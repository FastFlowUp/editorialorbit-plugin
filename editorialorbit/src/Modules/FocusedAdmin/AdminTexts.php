<?php
/**
 * Admin bar greeting, footer text and favicon (EO-ADM-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use EditorialOrbit\Core\Security\Kses;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces WordPress's "Howdy, %s" (only that string, through `gettext`, so no other text
 * changes; TC-ADM-007g), the admin footer text (links and basic formatting only) and the admin
 * favicon, on every wp-admin page.
 */
final class AdminTexts {

	/**
	 * Branding settings.
	 *
	 * @var BrandingSettings
	 */
	private BrandingSettings $settings;

	/**
	 * Build the texts.
	 *
	 * @param BrandingSettings $settings Branding settings.
	 */
	public function __construct( BrandingSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook the texts. The `gettext` filter is added only when a greeting is set.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_greeting' ), 20 );
		add_filter( 'admin_footer_text', array( $this, 'footer' ), 20 );
		add_action( 'admin_head', array( $this, 'favicon' ), 1 );
	}

	/**
	 * `init`: add the greeting filter when Focused admin is on and a greeting is set.
	 */
	public function maybe_greeting(): void {
		if ( $this->settings->enabled() && '' !== $this->settings->text( 'howdy_text' ) ) {
			add_filter( 'gettext', array( $this, 'greeting' ), 20, 3 );
		}
	}

	/**
	 * `gettext`: "Howdy, %s" becomes the chosen greeting.
	 *
	 * @param mixed $translation Translated text.
	 * @param mixed $text        Original text.
	 * @param mixed $domain      Text domain.
	 * @return mixed
	 */
	public function greeting( $translation, $text = '', $domain = 'default' ) {
		if ( 'Howdy, %s' !== $text || 'default' !== $domain ) {
			return $translation;
		}

		$greeting = $this->settings->text( 'howdy_text' );

		return '' === $greeting ? $translation : self::format( $greeting );
	}

	/**
	 * A greeting safe for `sprintf()`: the first `%s` is the name, every other `%` is literal.
	 *
	 * @param string $greeting The greeting.
	 */
	public static function format( string $greeting ): string {
		$escaped = str_replace( '%', '%%', $greeting );
		$at      = strpos( $escaped, '%%s' );

		return false === $at ? $escaped : substr_replace( $escaped, '%s', $at, 3 );
	}

	/**
	 * `admin_footer_text`.
	 *
	 * @param mixed $text Footer so far.
	 * @return mixed
	 */
	public function footer( $text ) {
		$footer = $this->settings->text( 'footer_text' );
		if ( ! $this->settings->enabled() || '' === $footer ) {
			return $text;
		}

		return Kses::clean_footer( $footer );
	}

	/**
	 * `admin_head`: the chosen favicon instead of the site icon.
	 */
	public function favicon(): void {
		$id = $this->settings->id( 'favicon_id' );
		if ( ! $this->settings->enabled() || $id <= 0 ) {
			return;
		}

		$url = wp_get_attachment_url( $id );
		if ( ! is_string( $url ) || '' === $url ) {
			return;
		}

		remove_action( 'admin_head', 'wp_site_icon' );
		printf( '<link rel="icon" href="%1$s" type="%2$s" />' . "\n", esc_url( $url ), esc_attr( (string) get_post_mime_type( $id ) ) );
	}
}
