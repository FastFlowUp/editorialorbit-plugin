<?php
/**
 * The sender of EditorialOrbit's own emails (`eorb_email_from`, hooks.md §1.4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps one `wp_mail()` call of EditorialOrbit with its sender: the General tab's sender name
 * (EO-SET-004, else the site name), passed through `eorb_email_from` so Branding can replace
 * the name and address (EO-ADM-008). The `wp_mail_from` / `wp_mail_from_name` filters are added
 * only around that call, so emails from WordPress core and other plugins never change
 * (TC-ADM-008c). Line breaks are removed so a name can't add mail headers (TC-ADM-008d).
 */
final class EmailFrom {

	/**
	 * Priority of the sender filters: after other plugins' defaults (SMTP plugins usually use 10).
	 */
	private const PRIORITY = 99;

	/**
	 * The sender for EditorialOrbit's emails.
	 *
	 * @return array{name: string, email: string} An empty email keeps WordPress's address.
	 */
	public static function sender(): array {
		$general = get_option( 'eorb_settings_general', array() );
		$name    = is_array( $general ) && is_string( $general['email_sender_name'] ?? null ) ? trim( $general['email_sender_name'] ) : '';
		if ( '' === $name ) {
			$name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		}

		/**
		 * Filters the sender of EditorialOrbit's own emails (Branding replaces it, EO-ADM-008).
		 *
		 * @param array{name: string, email: string} $from Name and address; an empty address keeps WordPress's.
		 */
		$from  = apply_filters(
			'eorb_email_from',
			array(
				'name'  => $name,
				'email' => '',
			)
		);
		$name  = self::one_line( self::field( $from, 'name', $name ) );
		$email = sanitize_email( self::one_line( self::field( $from, 'email', '' ) ) );

		return array(
			'name'  => $name,
			'email' => '' !== $email && is_email( $email ) ? $email : '',
		);
	}

	/**
	 * Run one send with EditorialOrbit's sender applied, then remove the filters again.
	 *
	 * @template T
	 * @param callable(): T $send The `wp_mail()` call.
	 * @return T
	 */
	public static function around( callable $send ) {
		$from      = self::sender();
		$from_name = static fn( $name ) => '' !== $from['name'] ? $from['name'] : $name;
		$from_mail = static fn( $email ) => '' !== $from['email'] ? $from['email'] : $email;

		add_filter( 'wp_mail_from_name', $from_name, self::PRIORITY );
		add_filter( 'wp_mail_from', $from_mail, self::PRIORITY );
		try {
			return $send();
		} finally {
			remove_filter( 'wp_mail_from_name', $from_name, self::PRIORITY );
			remove_filter( 'wp_mail_from', $from_mail, self::PRIORITY );
		}
	}

	/**
	 * A string field of a filtered value, or the fallback.
	 *
	 * @param mixed  $from     Filtered value.
	 * @param string $key      Field.
	 * @param string $fallback Fallback.
	 */
	private static function field( $from, string $key, string $fallback ): string {
		return is_array( $from ) && is_string( $from[ $key ] ?? null ) ? $from[ $key ] : $fallback;
	}

	/**
	 * A value without line breaks or control characters.
	 *
	 * @param string $value Value.
	 */
	private static function one_line( string $value ): string {
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $value ) );
	}
}
