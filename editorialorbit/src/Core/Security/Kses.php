<?php
/**
 * Allowed-HTML lists for `wp_kses()` (docs/03-architecture/security.md §3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Named allow-lists, so every caller sanitises the same field the same way.
 */
final class Kses {

	/**
	 * Comments: links, emphasis, code, lists, paragraphs, line breaks and quotes.
	 * Usage: `wp_kses( $body, Kses::comment() )`.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function comment(): array {
		return array(
			'a'          => array( 'href' => true ),
			'strong'     => array(),
			'em'         => array(),
			'code'       => array(),
			'ul'         => array(),
			'ol'         => array(),
			'li'         => array(),
			'p'          => array(),
			'br'         => array(),
			'blockquote' => array(),
		);
	}

	/**
	 * Branding footer text (EO-ADM-007).
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function footer(): array {
		return array(
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'strong' => array(),
			'em'     => array(),
			'br'     => array(),
		);
	}

	/**
	 * Post content someone submits: WordPress's own list for posts, whoever submits it, so no
	 * script gets in through EditorialOrbit even from people with `unfiltered_html` (R998). HTML
	 * that is exactly what the post holds already is left alone.
	 *
	 * @param string $html    Submitted HTML.
	 * @param string $current The post's HTML now, or ''.
	 */
	public static function clean_post( string $html, string $current = '' ): string {
		return '' !== $html && $html === $current ? $html : wp_kses_post( $html );
	}

	/**
	 * Whether filtering took a tag, an event attribute or a script address out of some HTML, and
	 * didn't only tidy its spacing.
	 *
	 * @param string $before Submitted HTML.
	 * @param string $after  Filtered HTML.
	 */
	public static function removed_code( string $before, string $after ): bool {
		if ( $before === $after ) {
			return false;
		}
		$count = static fn( string $html ): int => (int) preg_match_all( '#<[a-z/!]|\son[a-z]+\s*=|javascript\s*:#i', $html );

		return $count( $before ) > $count( $after );
	}

	/**
	 * Sanitise a comment body.
	 *
	 * @param string $html Comment HTML.
	 */
	public static function clean_comment( string $html ): string {
		return wp_kses( $html, self::comment() );
	}

	/**
	 * Sanitise footer text.
	 *
	 * @param string $html Footer HTML.
	 */
	public static function clean_footer( string $html ): string {
		return wp_kses( $html, self::footer() );
	}
}
