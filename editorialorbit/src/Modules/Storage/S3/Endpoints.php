<?php
/**
 * Endpoint and default settings per storage service (providers.md §2.1, EO-STO-001).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\S3;

defined( 'ABSPATH' ) || exit;

/**
 * Prefills the form: AWS derives its endpoint from the region; R2 uses region `auto`,
 * path-style addressing and no ACL header; "Other" starts empty.
 */
final class Endpoints {

	/**
	 * Service choices in the Provider menu. `cloud` is listed but can't be chosen (Stage 2).
	 */
	public const CHOICES = array( 'aws', 'r2', 'wasabi', 'b2', 'spaces', 'other', 'cloud' );

	/**
	 * Defaults for a choice.
	 *
	 * @param string $choice  Service.
	 * @param string $region  Region, when known.
	 * @param string $account R2 account ID, when known.
	 * @return array{endpoint: string, region: string, path_style: bool, send_acl: bool}
	 */
	public static function defaults( string $choice, string $region = '', string $account = '' ): array {
		switch ( $choice ) {
			case 'aws':
				$region = '' === $region ? 'us-east-1' : $region;
				return array(
					'endpoint'   => 'https://s3.' . $region . '.amazonaws.com', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- the endpoint of the administrator's own S3 bucket (Storage & CDN, listed in readme External services); no plugin asset is loaded from it.
					'region'     => $region,
					'path_style' => false,
					'send_acl'   => false,
				);
			case 'r2':
				return array(
					'endpoint'   => 'https://' . ( '' === $account ? '<account>' : $account ) . '.r2.cloudflarestorage.com',
					'region'     => 'auto',
					'path_style' => true,
					'send_acl'   => false,
				);
			case 'wasabi':
				$region = '' === $region ? 'us-east-1' : $region;
				return array(
					'endpoint'   => 'https://s3.' . $region . '.wasabisys.com',
					'region'     => $region,
					'path_style' => false,
					'send_acl'   => true,
				);
			case 'b2':
				$region = '' === $region ? 'us-west-004' : $region;
				return array(
					'endpoint'   => 'https://s3.' . $region . '.backblazeb2.com',
					'region'     => $region,
					'path_style' => false,
					'send_acl'   => false,
				);
			case 'spaces':
				$region = '' === $region ? 'fra1' : $region;
				return array(
					'endpoint'   => 'https://' . $region . '.digitaloceanspaces.com',
					'region'     => $region,
					'path_style' => false,
					'send_acl'   => true,
				);
		}

		return array(
			'endpoint'   => '',
			'region'     => '' === $region ? 'us-east-1' : $region,
			'path_style' => true,
			'send_acl'   => false,
		);
	}

	/**
	 * The full table, for the settings screen.
	 *
	 * @return array<string, array{endpoint: string, region: string, path_style: bool, send_acl: bool}>
	 */
	public static function table(): array {
		$out = array();
		foreach ( array_diff( self::CHOICES, array( 'cloud' ) ) as $choice ) {
			$out[ $choice ] = self::defaults( $choice );
		}

		return $out;
	}
}
