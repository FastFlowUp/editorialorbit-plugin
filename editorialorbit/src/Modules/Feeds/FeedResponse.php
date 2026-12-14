<?php
/**
 * A built feed response: status, headers and body, sent once.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds;

defined( 'ABSPATH' ) || exit;

/**
 * Kept as data so tests can read the headers (PHP CLI drops `header()`), and so the conditional
 * check (`304`) and caching sit in one place.
 */
final class FeedResponse {

	/**
	 * Build a response.
	 *
	 * @param int                   $status  HTTP status.
	 * @param array<string, string> $headers Header => value.
	 * @param string                $body    Body ('' for 304 and errors).
	 */
	public function __construct(
		public readonly int $status,
		public readonly array $headers,
		public readonly string $body = ''
	) {
	}

	/**
	 * Whether a request's `If-None-Match` or `If-Modified-Since` matches (EO-FEED-004, 006).
	 *
	 * @param string                $etag          This response's ETag.
	 * @param string                $last_modified This response's `Last-Modified` (HTTP date).
	 * @param array<string, string> $request       Request headers, lower-case names.
	 */
	public static function not_modified( string $etag, string $last_modified, array $request ): bool {
		$none_match = trim( (string) ( $request['if-none-match'] ?? '' ) );
		if ( '' !== $none_match ) {
			$strip = static fn( string $tag ): string => (string) preg_replace( '#^W/#', '', trim( $tag ) );
			foreach ( explode( ',', $none_match ) as $candidate ) {
				if ( '*' === trim( $candidate ) || $strip( $candidate ) === $strip( $etag ) ) {
					return true;
				}
			}

			return false;
		}

		$since = trim( (string) ( $request['if-modified-since'] ?? '' ) );
		if ( '' !== $since ) {
			$since_time = strtotime( $since );
			$last_time  = strtotime( $last_modified );

			return false !== $since_time && false !== $last_time && $since_time >= $last_time;
		}

		return false;
	}

	/**
	 * The current request's conditional headers, lower-case names.
	 *
	 * @return array<string, string>
	 */
	public static function request_headers(): array {
		$out = array();
		foreach ( array(
			'if-none-match'     => 'HTTP_IF_NONE_MATCH',
			'if-modified-since' => 'HTTP_IF_MODIFIED_SINCE',
			'authorization'     => 'HTTP_AUTHORIZATION',
		) as $name => $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$out[ $name ] = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			}
		}
		if ( ! isset( $out['authorization'] ) && isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) && is_string( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$out['authorization'] = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
		}

		return $out;
	}

	/**
	 * Send the status, headers and body. The body is a prepared JSON or XML document.
	 */
	public function send(): void {
		status_header( $this->status );
		if ( ! headers_sent() ) {
			foreach ( $this->headers as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}
		if ( '' !== $this->body ) {
			echo $this->body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a feed document: JSON from wp_json_encode() or XML with every value escaped by the renderer.
		}
	}
}
