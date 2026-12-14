<?php
/**
 * Signed preview links (R38, EO-WF-034, EO-WF-035; security.md §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Previews;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * A link is `home_url( '/' )?eorb_preview={post_id}&eorb_exp={unix}&eorb_sig={hex}` where the
 * signature is HMAC-SHA256 over `{post_id}.{exp}` keyed with `wp_salt( 'auth' )`. Links are
 * not stored, can't be revoked one by one and expire after `eorb_preview_link_ttl` seconds
 * (3600). Signatures are compared in constant time.
 */
class PreviewLink {

	public const ARG_POST = 'eorb_preview';
	public const ARG_EXP  = 'eorb_exp';
	public const ARG_SIG  = 'eorb_sig';

	public const DEFAULT_TTL = 3600;

	/**
	 * Shortest and longest lifetime a filter may set (a copy is gone 24 h after its last preview).
	 */
	public const MIN_TTL = 60;
	public const MAX_TTL = 86400;

	public const VALID   = 'valid';
	public const EXPIRED = 'expired';
	public const INVALID = 'invalid';

	/**
	 * Current Unix time (tests set a fixed clock).
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Build the signer.
	 *
	 * @param Closure|null $clock Returns the Unix time; `time()` when null.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Set the clock (tests).
	 *
	 * @param Closure $clock Returns the Unix time.
	 * @phpstan-param Closure(): int $clock
	 */
	public function set_clock( Closure $clock ): void {
		$this->clock = $clock;
	}

	/**
	 * Seconds a new link works for.
	 */
	public function ttl(): int {
		/**
		 * Filters how long a signed preview link works, in seconds (hooks.md; 60 to 86400).
		 *
		 * @param int $seconds 3600.
		 */
		$ttl = apply_filters( 'eorb_preview_link_ttl', self::DEFAULT_TTL );

		return is_numeric( $ttl ) ? max( self::MIN_TTL, min( self::MAX_TTL, (int) $ttl ) ) : self::DEFAULT_TTL; // @phpstan-ignore ternary.elseUnreachable (a filter may return anything)
	}

	/**
	 * A signed link to a copy.
	 *
	 * @param int $post_id Copy post.
	 * @return array{url: string, expires: int}
	 */
	public function create( int $post_id ): array {
		$expires = ( $this->clock )() + $this->ttl();

		$url = add_query_arg(
			array(
				self::ARG_POST => $post_id,
				self::ARG_EXP  => $expires,
				self::ARG_SIG  => self::sign( $post_id, $expires ),
			),
			home_url( '/' )
		);

		return array(
			'url'     => $url,
			'expires' => $expires,
		);
	}

	/**
	 * Check a link's parts: `valid`, `expired` (well signed, too old) or `invalid`.
	 *
	 * @param mixed $post_id   `eorb_preview`.
	 * @param mixed $expires   `eorb_exp`.
	 * @param mixed $signature `eorb_sig`.
	 */
	public function verify( $post_id, $expires, $signature ): string {
		if ( ! ( is_string( $post_id ) || is_int( $post_id ) ) || ! ( is_string( $expires ) || is_int( $expires ) ) || ! is_string( $signature ) ) {
			return self::INVALID;
		}
		if ( 1 !== preg_match( '/^[1-9]\d{0,19}$/', (string) $post_id ) || 1 !== preg_match( '/^[1-9]\d{0,19}$/', (string) $expires ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $signature ) ) {
			return self::INVALID;
		}

		if ( ! hash_equals( self::sign( (int) $post_id, (int) $expires ), $signature ) && ! self::signed_by_other_key( (int) $post_id, (int) $expires, $signature ) ) {
			return self::INVALID;
		}

		return (int) $expires > ( $this->clock )() ? self::VALID : self::EXPIRED;
	}

	/**
	 * Whether another key signed the link: on a site paired as a destination, the main site's
	 * copies are linked with the connector's key (R315, M2-T46), added through
	 * `eorb_preview_link_secrets`.
	 *
	 * @param int    $post_id   Copy post.
	 * @param int    $expires   Unix expiry.
	 * @param string $signature Hex signature.
	 */
	private static function signed_by_other_key( int $post_id, int $expires, string $signature ): bool {
		/**
		 * Filters the extra keys a preview link may be signed with (hex HMAC-SHA256 over `{post_id}.{exp}`).
		 *
		 * @param string[] $secrets Raw keys; none by default.
		 */
		$secrets = apply_filters( 'eorb_preview_link_secrets', array() );
		foreach ( is_array( $secrets ) ? $secrets : array() as $secret ) { // @phpstan-ignore ternary.elseUnreachable (a filter may return anything)
			if ( is_string( $secret ) && '' !== $secret && hash_equals( hash_hmac( 'sha256', $post_id . '.' . $expires, $secret ), $signature ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * HMAC-SHA256 over `{post_id}.{exp}` with `wp_salt( 'auth' )`, hex.
	 *
	 * @param int $post_id Copy post.
	 * @param int $expires Unix expiry.
	 */
	public static function sign( int $post_id, int $expires ): string {
		return hash_hmac( 'sha256', $post_id . '.' . $expires, wp_salt( 'auth' ) );
	}
}
