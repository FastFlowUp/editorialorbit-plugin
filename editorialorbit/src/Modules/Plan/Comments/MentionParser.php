<?php
/**
 * Mentions in comment bodies: `@[user:ID]` tokens (EO-WF-007, security.md §3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Comments;

defined( 'ABSPATH' ) || exit;

/**
 * Mentions are stored as `@[user:ID]` tokens. The mention picker inserts tokens; a typed
 * `@handle` (user login or nicename) is turned into a token when it names a user. The parser
 * has no WordPress calls of its own: lookups are passed in, so it is unit-tested alone.
 *
 * Rules:
 * - A token is `@[user:` + digits + `]`.
 * - A handle is `@` followed by letters, digits, `.`, `_` or `-`, at the start of the text or
 *   after whitespace, `(`, `>` or `;` (so `me@example.com` is not a mention). Trailing `.`, `-`
 *   are sentence punctuation, not part of the handle.
 * - A mention of someone who may not see the object is turned back into plain `@Name` text
 *   (no token, no notification).
 */
final class MentionParser {

	/**
	 * A stored mention token.
	 */
	public const TOKEN_PATTERN = '/@\[user:(\d{1,20})\]/';

	/**
	 * A typed handle.
	 */
	private const HANDLE_PATTERN = '/(^|[\s(>;])@([A-Za-z0-9._-]{1,60})/u';

	/**
	 * The token for a user.
	 *
	 * @param int $user_id User ID.
	 */
	public static function token( int $user_id ): string {
		return '@[user:' . $user_id . ']';
	}

	/**
	 * User IDs mentioned by token, in order of first appearance.
	 *
	 * @param string $body Body.
	 * @return list<int>
	 */
	public function extract( string $body ): array {
		if ( false === preg_match_all( self::TOKEN_PATTERN, $body, $matches ) ) {
			return array();
		}

		$ids = array();
		foreach ( $matches[1] as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Turn typed `@handle`s that name a user into tokens.
	 *
	 * @param string                 $body    Body.
	 * @param callable(string): ?int $resolve Handle → user ID, or null when nobody has it.
	 */
	public function tokenize_handles( string $body, callable $resolve ): string {
		$result = preg_replace_callback(
			self::HANDLE_PATTERN,
			static function ( array $found ) use ( $resolve ): string {
				$handle = rtrim( $found[2], '.-' );
				$rest   = substr( $found[2], strlen( $handle ) );
				$id     = '' === $handle ? null : $resolve( $handle );

				return null === $id || $id <= 0 ? $found[0] : $found[1] . self::token( $id ) . $rest;
			},
			$body
		);

		return is_string( $result ) ? $result : $body;
	}

	/**
	 * Keep tokens only for allowed users; others become plain `@Name` text.
	 *
	 * @param string                 $body    Body.
	 * @param int[]                  $allowed Users who may be mentioned.
	 * @param callable(int): ?string $name_of User ID → display name, or null when unknown.
	 */
	public function keep_only( string $body, array $allowed, callable $name_of ): string {
		$result = preg_replace_callback(
			self::TOKEN_PATTERN,
			static function ( array $found ) use ( $allowed, $name_of ): string {
				$id = (int) $found[1];
				if ( in_array( $id, $allowed, true ) ) {
					return $found[0];
				}

				$name = $name_of( $id );

				return '@' . ( null === $name || '' === $name ? $id : $name );
			},
			$body
		);

		return is_string( $result ) ? $result : $body;
	}

	/**
	 * Replace tokens in already-sanitised HTML with mention markup:
	 * `<span class="eo-mention" data-user-id="12">@Priya Shah</span>`.
	 *
	 * @param string                   $html    Sanitised HTML.
	 * @param callable(int): ?string   $name_of User ID → display name, or null when unknown.
	 * @param callable(string): string $escape Escapes text for HTML (`esc_html`).
	 */
	public function render( string $html, callable $name_of, callable $escape ): string {
		$result = preg_replace_callback(
			self::TOKEN_PATTERN,
			static function ( array $found ) use ( $name_of, $escape ): string {
				$id   = (int) $found[1];
				$name = $name_of( $id );
				if ( null === $name || '' === $name ) {
					return '<span class="eo-mention">@' . $escape( (string) $id ) . '</span>';
				}

				return '<span class="eo-mention" data-user-id="' . $id . '">@' . $escape( $name ) . '</span>';
			},
			$html
		);

		return is_string( $result ) ? $result : $html;
	}

	/**
	 * Plain text with `@Name` for tokens (notification excerpts).
	 *
	 * @param string                 $body    Body.
	 * @param callable(int): ?string $name_of User ID → display name, or null when unknown.
	 */
	public function to_text( string $body, callable $name_of ): string {
		$result = preg_replace_callback(
			self::TOKEN_PATTERN,
			static function ( array $found ) use ( $name_of ): string {
				$name = $name_of( (int) $found[1] );

				return '@' . ( null === $name || '' === $name ? $found[1] : $name );
			},
			$body
		);

		return is_string( $result ) ? $result : $body;
	}
}
