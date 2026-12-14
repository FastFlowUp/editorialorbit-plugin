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
