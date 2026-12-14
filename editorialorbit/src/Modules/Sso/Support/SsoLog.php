<?php
/**
 * Writes `sso.*` and `scim.*` Activity log rows with a reference code (sso.md §9, EO-SSO-014).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Support;

use EditorialOrbit\Core\Activity\ActivityLogger;

defined( 'ABSPATH' ) || exit;

/**
 * Every row carries `ref` (`SSO-` + 8 characters, shown under "Details for support"), the IP
 * address and user agent. Values that look like credentials (tokens, XML, keys) are dropped
 * before they reach the log.
 */
class SsoLog {

	public const ACTOR_PROVIDER = 'Sign-in provider';
	public const ACTOR_SCIM     = 'Automatic account updates';

	/**
	 * Meta keys that are never stored.
	 */
	private const DROPPED_KEYS = array( 'password', 'secret', 'client_secret', 'token', 'id_token', 'access_token', 'logout_token', 'saml_response', 'samlresponse', 'assertion', 'private_key', 'key', 'authorization' );

	/**
	 * The logger, when the Activity log is available.
	 *
	 * @var ActivityLogger|null
	 */
	private ?ActivityLogger $logger;

	/**
	 * Build.
	 *
	 * @param ActivityLogger|null $logger Logger.
	 */
	public function __construct( ?ActivityLogger $logger ) {
		$this->logger = $logger;
	}

	/**
	 * A new reference code.
	 */
	public static function new_ref(): string {
		return 'SSO-' . strtoupper( bin2hex( random_bytes( 4 ) ) );
	}

	/**
	 * The client's IP address (REMOTE_ADDR only: forwarded headers can be forged).
	 */
	public static function ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * The user agent, cut to 255 characters.
	 */
	public static function user_agent(): string {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
	}

	/**
	 * Write a row and return its reference code.
	 *
	 * @param string               $action    `sso.*` or `scim.*`.
	 * @param int                  $object_id Connection or user ID.
	 * @param array<string, mixed> $meta      Meta (no credentials).
	 * @param array<string, mixed> $args      `actor_id`, `actor_label`, `before`, `after`, `ref`, `object_type`, `source`.
	 */
	public function log( string $action, int $object_id, array $meta = array(), array $args = array() ): string {
		$ref  = isset( $args['ref'] ) && is_string( $args['ref'] ) ? $args['ref'] : self::new_ref();
		$meta = array_merge(
			array(
				'ref'        => $ref,
				'ip'         => self::ip(),
				'user_agent' => self::user_agent(),
			),
			self::redact( $meta )
		);

		if ( null === $this->logger ) {
			return $ref;
		}

		$object_type = isset( $args['object_type'] ) && is_string( $args['object_type'] ) ? $args['object_type'] : ( str_starts_with( $action, 'scim.' ) ? 'scim' : 'sso' );
		$log_args    = array( 'meta' => $meta );
		if ( isset( $args['actor_id'] ) ) {
			$log_args['actor_id'] = (int) $args['actor_id'];
		}
		if ( isset( $args['actor_label'] ) && is_string( $args['actor_label'] ) ) {
			$log_args['actor_label'] = $args['actor_label'];
		}
		if ( isset( $args['source'] ) && is_string( $args['source'] ) ) {
			$log_args['source'] = $args['source'];
		}
		if ( array_key_exists( 'before', $args ) ) {
			$log_args['before'] = self::redact_value( $args['before'] );
		}
		if ( array_key_exists( 'after', $args ) ) {
			$log_args['after'] = self::redact_value( $args['after'] );
		}

		$this->logger->log( $action, $object_type, $object_id, $log_args );

		return $ref;
	}

	/**
	 * Drop credential keys and anything that looks like XML, a JWT or a key.
	 *
	 * @param array<mixed> $meta Meta.
	 * @return array<string, mixed>
	 */
	public static function redact( array $meta ): array {
		$clean = array();
		foreach ( $meta as $key => $value ) {
			if ( in_array( strtolower( (string) $key ), self::DROPPED_KEYS, true ) ) {
				continue;
			}
			$clean[ (string) $key ] = self::redact_value( $value );
		}

		return $clean;
	}

	/**
	 * One value, redacted.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function redact_value( $value ) {
		if ( is_array( $value ) ) {
			return self::redact( $value );
		}
		if ( ! is_string( $value ) ) {
			return $value;
		}
		$looks_secret = ( str_contains( $value, '<' ) && str_contains( $value, '>' ) )
			|| 1 === preg_match( '/^eyJ[\w-]+\.[\w-]+\./', $value )
			|| str_starts_with( $value, 'eorb_scim_' )
			|| str_contains( $value, 'PRIVATE KEY' );

		return $looks_secret ? '(redacted)' : $value;
	}
}
