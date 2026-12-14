<?php
/**
 * Allowed email domains for Google and Microsoft (EO-AUTH-012).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Social;

use InvalidArgumentException;
use Throwable;
use WpOrg\Requests\IdnaEncoder;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are fixed codes or go out as JSON; the pages escape what they show.

/**
 * Exact host match, lower-case punycode; `*.lumen.com` also allows any sub-domain of lumen.com
 * (not lumen.com itself). Public webmail domains need a confirmation when saved.
 */
final class DomainPolicy {

	/**
	 * Most domains in the list.
	 */
	public const MAX = 50;

	/**
	 * Webmail domains that show the warning.
	 *
	 * @var list<string>
	 */
	public const WEBMAIL = array( 'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'yahoo.com', 'icloud.com', 'me.com', 'aol.com', 'proton.me', 'protonmail.com' );

	/**
	 * The domain of an email address, lower-case.
	 *
	 * @param string $email Address.
	 */
	public static function domain_of( string $email ): string {
		$at = strrpos( $email, '@' );

		return false === $at ? '' : strtolower( substr( $email, $at + 1 ) );
	}

	/**
	 * Whether a domain is in the list.
	 *
	 * @param string   $domain  Domain.
	 * @param string[] $allowed List.
	 */
	public static function allows( string $domain, array $allowed ): bool {
		$domain = self::to_ascii( strtolower( trim( $domain ) ) );
		if ( '' === $domain ) {
			return false;
		}
		foreach ( $allowed as $entry ) {
			if ( str_starts_with( $entry, '*.' ) ) {
				if ( str_ends_with( $domain, substr( $entry, 1 ) ) ) {
					return true;
				}
				continue;
			}
			if ( $domain === $entry ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Clean a list from the settings: lower-case, punycode, valid host names, no duplicates.
	 *
	 * @param mixed $value Sent value (array or comma-separated string).
	 * @return list<string>
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function clean_list( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value );
		}
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( __( 'Enter domains like lumen.com, separated by commas.', 'editorialorbit' ) );
		}

		$clean = array();
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) ) {
				throw new InvalidArgumentException( __( 'Enter domains like lumen.com, separated by commas.', 'editorialorbit' ) );
			}
			$item = strtolower( trim( $item ) );
			if ( '' === $item ) {
				continue;
			}
			$wild = str_starts_with( $item, '*.' );
			$host = self::to_ascii( $wild ? substr( $item, 2 ) : $item );
			$item = ( $wild ? '*.' : '' ) . $host;
			if ( 1 !== preg_match( '/^(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)+$/', $item ) ) {
				/* translators: %s: what was typed. */
				throw new InvalidArgumentException( sprintf( __( '"%s" isn\'t a domain. Enter domains like lumen.com.', 'editorialorbit' ), $item ) );
			}
			$clean[ $item ] = $item;
		}
		if ( count( $clean ) > self::MAX ) {
			/* translators: %d: most domains. */
			throw new InvalidArgumentException( sprintf( __( 'Add at most %d domains.', 'editorialorbit' ), self::MAX ) );
		}

		return array_values( $clean );
	}

	/**
	 * Webmail domains in a list.
	 *
	 * @param string[] $domains Domains.
	 * @return list<string>
	 */
	public static function webmail_in( array $domains ): array {
		return array_values( array_intersect( $domains, self::WEBMAIL ) );
	}

	/**
	 * A host in punycode (IDN), or the input when it can't be converted.
	 *
	 * @param string $host Host.
	 */
	public static function to_ascii( string $host ): string {
		if ( '' === $host || 1 === preg_match( '/^[\x00-\x7F]*$/', $host ) ) {
			return $host;
		}
		try {
			if ( class_exists( IdnaEncoder::class ) ) {
				return strtolower( IdnaEncoder::encode( $host ) );
			}
		} catch ( Throwable $error ) {
			return $host;
		}
		if ( function_exists( 'idn_to_ascii' ) ) {
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			return is_string( $ascii ) ? strtolower( $ascii ) : $host;
		}

		return $host;
	}
}
