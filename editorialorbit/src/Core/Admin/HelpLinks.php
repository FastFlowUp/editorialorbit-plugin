<?php
/**
 * The Help tab on every EditorialOrbit screen (principles 3.2.6, SCR-CORE-04 "Help";
 * EO-CLD-017, EO-CLD-018; URL scheme in cloud.md §12.1).
 *
 * WordPress's own Help tab at the top right links to the docs page for the screen
 * (`/docs/go/{screen}`), to the docs search (**Get help**, `/docs?q=`), to **Contact
 * support** with the site, versions and screen filled in, and to the wordpress.org forum.
 * The tab is the same on every site, connected to EditorialOrbit Cloud or not: it reads no
 * cloud state (ADR-024); the cloud routes support requests from the signed-in account (R534).
 * These are plain external links: nothing is sent to editorialorbit.com until the person
 * opens one.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the help links and adds the Help tab.
 */
final class HelpLinks {

	public const DOCS    = 'https://editorialorbit.com/docs';
	public const SUPPORT = 'https://editorialorbit.com/support';
	public const FORUM   = 'https://wordpress.org/support/plugin/editorialorbit/';

	/**
	 * Query parameters that name a screen's view or tab, in the order they are read.
	 */
	private const VIEW_PARAMS = array( 'tab', 'view' );

	/**
	 * The screen key for `/docs/go/{screen}`: the page slug, with the tab or view after a dot
	 * (`eorb-task.publish`, `eorb-plan.calendar`).
	 *
	 * @param string               $page  Admin page slug.
	 * @param array<string, mixed> $query Request query (`$_GET`).
	 */
	public static function screen_key( string $page, array $query = array() ): string {
		$key = sanitize_key( $page );
		foreach ( self::VIEW_PARAMS as $param ) {
			$value = isset( $query[ $param ] ) && is_string( $query[ $param ] ) ? sanitize_key( $query[ $param ] ) : '';
			if ( '' !== $value ) {
				return $key . '.' . $value;
			}
		}

		return $key;
	}

	/**
	 * The docs page for a screen.
	 *
	 * @param string $screen Screen key.
	 */
	public static function docs_url( string $screen ): string {
		return self::DOCS . '/go/' . rawurlencode( $screen );
	}

	/**
	 * The docs search (**Get help**).
	 *
	 * @param string $words Words to search for.
	 */
	public static function search_url( string $words = '' ): string {
		$words = trim( $words );

		return '' === $words ? self::DOCS : add_query_arg( 'q', rawurlencode( $words ), self::DOCS );
	}

	/**
	 * **Contact support** with the form filled in. Every value is only shown to support.
	 *
	 * @param string $screen Screen key.
	 */
	public static function support_url( string $screen ): string {
		$args = array_filter(
			array(
				'site'   => home_url( '/' ),
				'v'      => defined( 'EORB_VERSION' ) ? (string) EORB_VERSION : '',
				'wp'     => (string) get_bloginfo( 'version' ),
				'screen' => $screen,
				'topic'  => 'problem',
			),
			static fn( string $value ): bool => '' !== $value
		);

		return add_query_arg( array_map( 'rawurlencode', $args ), self::SUPPORT );
	}

	/**
	 * Add the Help tab to the current screen. Call from the screen's `load-` hook.
	 *
	 * @param string $slug  Admin page slug.
	 * @param string $label The screen's name, searched by **Get help**.
	 */
	public static function add( string $slug, string $label ): void {
		$current = get_current_screen();
		if ( null === $current ) {
			return;
		}

		$key = self::screen_key( $slug, ScreenQuery::current() );

		$current->add_help_tab(
			array(
				'id'      => 'eorb-help',
				'title'   => __( 'Help', 'editorialorbit' ),
				'content' => self::content( $label, $key ),
			)
		);
		$current->set_help_sidebar(
			'<p><strong>' . esc_html__( 'More help', 'editorialorbit' ) . '</strong></p>'
			. '<p>' . self::link( self::DOCS, __( 'EditorialOrbit docs', 'editorialorbit' ) ) . '</p>'
			. '<p>' . self::link( self::FORUM, __( 'wordpress.org forum', 'editorialorbit' ) ) . '</p>'
		);

		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * The tab's HTML.
	 *
	 * @param string $label The screen's name.
	 * @param string $key   Screen key.
	 */
	public static function content( string $label, string $key ): string {
		$html  = '<p>' . esc_html__( 'Help for this screen is on editorialorbit.com. The links open in a new tab; nothing is sent until you open one.', 'editorialorbit' ) . '</p>';
		$html .= '<ul class="eorb-help-links">';
		$html .= '<li>' . self::link( self::docs_url( $key ), __( 'Read the docs for this screen', 'editorialorbit' ), 'docs' ) . '</li>';
		$html .= '<li>' . self::link( self::search_url( $label ), __( 'Get help', 'editorialorbit' ), 'search' ) . '</li>';
		$html .= '<li>' . self::link( self::support_url( $key ), __( 'Contact support', 'editorialorbit' ), 'support' ) . '</li>';
		$html .= '<li>' . self::link( self::FORUM, __( 'Ask on the wordpress.org forum', 'editorialorbit' ) ) . '</li>';
		$html .= '</ul>';
		$html .= '<form class="eorb-help-search" role="search" method="get" target="_blank" action="' . esc_url( self::DOCS ) . '">'
			. '<label for="eorb-help-q">' . esc_html__( 'Search the docs', 'editorialorbit' ) . '</label> '
			. '<input type="search" id="eorb-help-q" name="q" class="regular-text" /> '
			. '<button type="submit" class="button">' . esc_html__( 'Search', 'editorialorbit' ) . '</button>'
			. '</form>';

		return $html;
	}

	/**
	 * An external link that opens in a new tab and says so to screen readers.
	 *
	 * @param string $url  Address.
	 * @param string $text Link text.
	 * @param string $kind `docs`, `search` or `support`: the link follows the screen's view.
	 */
	private static function link( string $url, string $text, string $kind = '' ): string {
		return sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer"%2$s>%3$s<span class="screen-reader-text"> %4$s</span></a>',
			esc_url( $url ),
			'' === $kind ? '' : ' data-eorb-help="' . esc_attr( $kind ) . '"',
			esc_html( $text ),
			esc_html__( '(opens in a new tab)', 'editorialorbit' )
		);
	}

	/**
	 * Screens change their tab or view without reloading: the docs and support links follow
	 * the address bar when clicked.
	 */
	public static function enqueue(): void {
		$script = <<<'JS'
document.addEventListener( 'click', function ( event ) {
	var link = event.target.closest && event.target.closest( 'a[data-eorb-help="docs"],a[data-eorb-help="support"]' );
	if ( ! link ) {
		return;
	}
	var params = new URLSearchParams( window.location.search );
	var key = ( params.get( 'page' ) || '' ).replace( /[^a-z0-9_-]/gi, '' ).toLowerCase();
	var view = ( params.get( 'tab' ) || params.get( 'view' ) || '' ).replace( /[^a-z0-9_-]/gi, '' ).toLowerCase();
	if ( ! key ) {
		return;
	}
	key = view ? key + '.' + view : key;
	var url = new URL( link.href );
	if ( 'docs' === link.getAttribute( 'data-eorb-help' ) ) {
		url.pathname = '/docs/go/' + encodeURIComponent( key );
	} else {
		url.searchParams.set( 'screen', key );
	}
	link.href = url.toString();
} );
JS;
		wp_register_script( 'editorialorbit-help-links', false, array(), EORB_VERSION, array( 'in_footer' => true ) );
		wp_enqueue_script( 'editorialorbit-help-links' );
		wp_add_inline_script( 'editorialorbit-help-links', $script );
	}
}
