<?php
/**
 * Reads secret settings: constant → decrypted saved value → empty (security.md §2, SET rule 3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Security;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Secrets live in `eorb_settings_<tab>` as `eo1:` values. They are write-only: REST shows
 * `{set, last4}` only (EO-STO-003).
 */
final class Secrets {

	/**
	 * Constant reader, `fn( string $name ): mixed`.
	 *
	 * @var Closure
	 */
	private Closure $constant;

	/**
	 * Build the resolver.
	 *
	 * @param Crypto       $crypto   Encryption.
	 * @param Closure|null $constant Constant reader (tests).
	 */
	public function __construct( private Crypto $crypto, ?Closure $constant = null ) {
		$this->constant = $constant ?? static fn( string $name ) => defined( $name ) ? constant( $name ) : null;
	}

	/**
	 * The encryption service.
	 */
	public function crypto(): Crypto {
		return $this->crypto;
	}

	/**
	 * Whether a constant holds a non-empty value.
	 *
	 * @param string|null $constant Constant name.
	 */
	public function constant_set( ?string $constant ): bool {
		if ( null === $constant ) {
			return false;
		}
		$value = ( $this->constant )( $constant );

		return is_scalar( $value ) && '' !== (string) $value;
	}

	/**
	 * Resolve one secret.
	 *
	 * @param string      $stored   Saved value (`eo1:…` or empty).
	 * @param string|null $constant wp-config constant that wins.
	 * @throws SecretUnavailable When the saved value can't be decrypted.
	 */
	public function resolve( string $stored, ?string $constant = null ): string {
		if ( null !== $constant && $this->constant_set( $constant ) ) {
			$value = ( $this->constant )( $constant );
			return is_scalar( $value ) ? (string) $value : '';
		}

		if ( '' === $stored ) {
			return '';
		}

		return $this->crypto->decrypt( $stored );
	}

	/**
	 * Masked shape for REST: `{set, last4, locked, unavailable}`. Never the value.
	 *
	 * @param string      $stored   Saved value.
	 * @param string|null $constant Constant name.
	 * @return array{set: bool, last4: string, locked: bool, unavailable: bool}
	 */
	public function mask( string $stored, ?string $constant = null ): array {
		$locked = $this->constant_set( $constant );
		try {
			$value = $this->resolve( $stored, $constant );
		} catch ( SecretUnavailable $e ) {
			return array(
				'set'         => true,
				'last4'       => '',
				'locked'      => $locked,
				'unavailable' => true,
			);
		}

		return array(
			'set'         => '' !== $value,
			'last4'       => strlen( $value ) >= 8 ? substr( $value, -4 ) : '',
			'locked'      => $locked,
			'unavailable' => false,
		);
	}
}
