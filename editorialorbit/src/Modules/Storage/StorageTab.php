<?php
/**
 * Settings › Storage & CDN: `GET|PUT /settings/storage` into `eorb_settings_storage`
 * (settings-schema.md §8, EO-SET-009, EO-STO-001…003).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage;

use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use EditorialOrbit\Modules\Storage\S3\Endpoints;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (inline errors).

/**
 * Constants in wp-config.php win and lock their field (EO-STO-002). The access key and secret are
 * `secret` fields: encrypted, write-only, shown as the last 4 characters (EO-STO-003). The
 * internal keys `paused`, `paused_reason`, `paused_at`, `auth_errors` and `last_test` live in
 * the same option and are written by StorageService only.
 *
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class StorageTab implements TabSchema {

	public const KEY    = 'storage';
	public const OPTION = 'eorb_settings_storage';

	/**
	 * `storage`.
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * `eorb_manage_integrations`.
	 */
	public function capability(): string {
		return 'eorb_manage_integrations';
	}

	/**
	 * The Storage module.
	 */
	public function module(): ?string {
		return 'storage';
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		return array(
			'provider'        => array(
				'type'     => 'custom',
				'default'  => 'aws',
				'constant' => 'EORB_STORAGE_PROVIDER',
				'validate' => array( self::class, 'validate_provider' ),
			),
			'access_key'      => array(
				'type'     => 'secret',
				'constant' => 'EORB_S3_KEY',
				'min'      => 16,
				'max'      => 128,
			),
			'secret'          => array(
				'type'     => 'secret',
				'constant' => 'EORB_S3_SECRET',
				'min'      => 16,
				'max'      => 128,
			),
			'bucket'          => array(
				'type'     => 'custom',
				'default'  => '',
				'constant' => 'EORB_S3_BUCKET',
				'validate' => array( self::class, 'validate_bucket' ),
			),
			'endpoint'        => array(
				'type'     => 'custom',
				'default'  => '',
				'constant' => 'EORB_S3_ENDPOINT',
				'validate' => array( self::class, 'validate_https' ),
			),
			'region'          => array(
				'type'     => 'custom',
				'default'  => 'us-east-1',
				'constant' => 'EORB_S3_REGION',
				'validate' => array( self::class, 'validate_region' ),
			),
			'path_prefix'     => array(
				'type'     => 'custom',
				'default'  => 'wp-content/uploads/',
				'constant' => 'EORB_S3_PREFIX',
				'validate' => array( self::class, 'validate_prefix' ),
			),
			'path_style'      => array(
				'type'     => 'bool',
				'default'  => false,
				'constant' => 'EORB_S3_PATH_STYLE',
			),
			'send_acl'        => array(
				'type'    => 'bool',
				'default' => false,
			),
			'cdn_url'         => array(
				'type'     => 'custom',
				'default'  => '',
				'constant' => 'EORB_CDN_URL',
				'validate' => array( self::class, 'validate_https' ),
			),
			'offload_enabled' => array(
				'type'     => 'custom',
				'default'  => false,
				'validate' => array( self::class, 'validate_offload_enabled' ),
			),
			'offload_mode'    => array(
				'type'     => 'custom',
				'default'  => 'keep_local',
				'validate' => array( self::class, 'validate_mode' ),
			),
			'cache_control'   => array(
				'type'    => 'string',
				'default' => 'public, max-age=31536000, immutable',
				'max'     => 200,
			),
		);
	}

	/**
	 * Provider choice; EditorialOrbit Cloud is refused until it ships (EO-STO-001).
	 *
	 * @param mixed $value Submitted.
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_provider( $value ): string {
		if ( 'cloud' === $value ) {
			throw new InvalidArgumentException( __( 'Coming in EditorialOrbit Cloud.', 'editorialorbit' ) );
		}
		if ( ! is_string( $value ) || ! in_array( $value, Endpoints::CHOICES, true ) ) {
			throw new InvalidArgumentException( __( 'Choose a storage service.', 'editorialorbit' ) );
		}

		return $value;
	}

	/**
	 * Bucket name: 3–63 lower-case letters, numbers, dots and hyphens; empty allowed while setting up.
	 *
	 * @param mixed $value Submitted.
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_bucket( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : null;
		if ( '' === $value ) {
			return '';
		}
		if ( null === $value || 1 !== preg_match( '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $value ) ) {
			throw new InvalidArgumentException( __( 'Use 3 to 63 lower-case letters, numbers, dots or hyphens.', 'editorialorbit' ) );
		}

		return $value;
	}

	/**
	 * An `https://` URL, or empty.
	 *
	 * @param mixed $value Submitted.
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_https( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : null;
		if ( '' === $value ) {
			return '';
		}
		if ( null === $value || ! str_starts_with( strtolower( $value ), 'https://' ) || false === filter_var( $value, FILTER_VALIDATE_URL ) ) {
			throw new InvalidArgumentException( __( 'Enter an https:// URL.', 'editorialorbit' ) );
		}

		return untrailingslashit( esc_url_raw( $value, array( 'https' ) ) );
	}

	/**
	 * Region, e.g. `eu-west-2` or `auto`.
	 *
	 * @param mixed $value Submitted.
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_region( $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[a-z0-9-]{2,32}$/', $value ) ) {
			throw new InvalidArgumentException( __( 'Enter a region like eu-west-2, or auto for Cloudflare R2.', 'editorialorbit' ) );
		}

		return $value;
	}

	/**
	 * Path prefix: relative, no `..`, ends with `/`; blank means the default.
	 *
	 * @param mixed $value Submitted.
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_prefix( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : null;
		if ( '' === $value ) {
			return 'wp-content/uploads/';
		}
		if ( null === $value || str_starts_with( $value, '/' ) || str_contains( $value, '..' ) || 1 !== preg_match( '#^[A-Za-z0-9._/-]{1,200}$#', $value ) ) {
			throw new InvalidArgumentException( __( 'Use a folder path like wp-content/uploads/.', 'editorialorbit' ) );
		}

		return trailingslashit( $value );
	}

	/**
	 * Offload mode.
	 *
	 * @param mixed $value Submitted.
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_mode( $value ): string {
		if ( ! in_array( $value, array( 'keep_local', 'remove_local' ), true ) ) {
			throw new InvalidArgumentException( __( 'Choose whether to keep a copy on this server.', 'editorialorbit' ) );
		}

		return (string) $value;
	}

	/**
	 * "Move new uploads to storage" turns on only after a passing test (EO-STO-001).
	 *
	 * @param mixed $value Submitted.
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_offload_enabled( $value ): bool {
		if ( ! is_bool( $value ) ) {
			throw new InvalidArgumentException( __( 'Choose on or off.', 'editorialorbit' ) );
		}
		if ( $value && ! StorageService::test_passed() ) {
			throw new InvalidArgumentException( __( 'Run Test connection first.', 'editorialorbit' ) );
		}

		return $value;
	}
}
// phpcs:enable
