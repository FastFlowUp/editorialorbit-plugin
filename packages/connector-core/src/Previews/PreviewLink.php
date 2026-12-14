<?php
/**
 * Signed links to preview copies on a connected site (connector-protocol.md §7, R38).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Previews;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * `home_url( '/' )?eorb_preview={post_id}&eorb_exp={unix}&eorb_sig={hex}`, the same shape as the
 * main site's own preview links (EO-WF-034): `sig` = hex HMAC-SHA256 of `{post_id}.{exp}` keyed
 * with the preview secret `hash_hkdf( 'sha256', site secret key, 32,
 * 'editorialorbit/preview/v1' )`. The secret comes from the pairing, so revoking or re-pairing
 * ends every link at once (TC-HUB-003h). Links work for `eorb_preview_link_ttl` seconds (3600,
 * clamped to 60…86400) and can't be revoked one by one.
 */
final class PreviewLink {

	public const ARG_POST = 'eorb_preview';
	public const ARG_EXP  = 'eorb_exp';
	public const ARG_SIG  = 'eorb_sig';

	public const DEFAULT_TTL = 3600;
	public const MIN_TTL     = 60;
	public const MAX_TTL     = 86400;

	public const VALID   = 'valid';
	public const EXPIRED = 'expired';
	public const INVALID = 'invalid';

	private const INFO = 'editorialorbit/preview/v1';

	/**
	 * Returns the preview secret, or null when unpaired.
	 *
	 * @var Closure(): ?string
	 */
	private Closure $secret;

	/**
	 * Current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Build the signer.
	 *
	 * @param Closure      $secret Returns the preview secret or null.
	 * @param Closure|null $clock  Returns Unix time.
	 * @phpstan-param Closure(): ?string $secret
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( Closure $secret, ?Closure $clock = null ) {
		$this->secret = $secret;
		$this->clock  = $clock ?? static fn(): int => time();
	}

	/**
	 * The preview secret of a site secret key.
	 *
	 * @param string $site_secret_key The site's Ed25519 secret key.
	 */
	public static function derive_secret( string $site_secret_key ): string {
		return hash_hkdf( 'sha256', $site_secret_key, 32, self::INFO );
	}

	/**
	 * Seconds a new link works for.
	 */
	public function ttl(): int {
		/** This filter is documented in the full plugin's Core/Previews/PreviewLink.php. */
		$ttl = apply_filters( 'eorb_preview_link_ttl', self::DEFAULT_TTL );

		return is_numeric( $ttl ) ? max( self::MIN_TTL, min( self::MAX_TTL, (int) $ttl ) ) : self::DEFAULT_TTL;
	}

	/**
	 * A signed link, or null when the site isn't paired.
	 *
	 * @param int $post_id Preview copy.
	 * @return array{url: string, expires: int}|null
	 */
	public function create( int $post_id ): ?array {
		$secret = ( $this->secret )();
		if ( null === $secret ) {
			return null;
		}

		$expires = ( $this->clock )() + $this->ttl();

		return array(
			'url'     => add_query_arg(
				array(
					self::ARG_POST => $post_id,
					self::ARG_EXP  => $expires,
					self::ARG_SIG  => self::sign( $post_id, $expires, $secret ),
				),
				home_url( '/' )
			),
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
	public function verify( mixed $post_id, mixed $expires, mixed $signature ): string {
		$secret = ( $this->secret )();
		if ( null === $secret || ! ( is_string( $post_id ) || is_int( $post_id ) ) || ! ( is_string( $expires ) || is_int( $expires ) ) || ! is_string( $signature ) ) {
			return self::INVALID;
		}
		if ( 1 !== preg_match( '/^[1-9]\d{0,19}$/', (string) $post_id ) || 1 !== preg_match( '/^[1-9]\d{0,19}$/', (string) $expires ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $signature ) ) {
			return self::INVALID;
		}
		if ( ! hash_equals( self::sign( (int) $post_id, (int) $expires, $secret ), $signature ) ) {
			return self::INVALID;
		}

		return (int) $expires > ( $this->clock )() ? self::VALID : self::EXPIRED;
	}

	/**
	 * Hex HMAC-SHA256 of `{post_id}.{exp}`.
	 *
	 * @param int    $post_id Copy.
	 * @param int    $expires Unix expiry.
	 * @param string $secret  Preview secret.
	 */
	public static function sign( int $post_id, int $expires, string $secret ): string {
		return hash_hmac( 'sha256', $post_id . '.' . $expires, $secret );
	}
}
