<?php
/**
 * Settings › Sites & feeds: defaults for new sites (M2-T46, EO-SET-013).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites;

use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * `GET|PUT /settings/sites` saves two keys of `eorb_settings_sites`: `defaults`
 * `{default_status, media_mode, canonical}` (what a newly added site starts with; each site can
 * change its own) and `min_connector_core` (the oldest connector-core the main site works with;
 * empty = the bundled version). Everything else in the option is internal and kept as is.
 *
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class SitesTab implements TabSchema {

	/**
	 * `sites`.
	 */
	public function key(): string {
		return 'sites';
	}

	/**
	 * `eorb_manage_integrations`.
	 */
	public function capability(): string {
		return 'eorb_manage_integrations';
	}

	/**
	 * The Sites module.
	 */
	public function module(): ?string {
		return 'sites';
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		return array(
			'defaults'           => array(
				'type'     => 'custom',
				'default'  => static fn(): array => array(
					'default_status' => 'publish',
					'media_mode'     => 'sideload',
					'canonical'      => 'self',
				),
				'validate' => array( self::class, 'validate_defaults' ),
			),
			'min_connector_core' => array(
				'type'    => 'string',
				'default' => '',
				'max'     => 20,
				'pattern' => '/^(\d+\.\d+\.\d+)?$/',
			),
		);
	}

	/**
	 * Check the defaults.
	 *
	 * @param mixed $value Submitted.
	 * @return array{default_status: string, media_mode: string, canonical: string}
	 * @throws InvalidArgumentException With a plain message.
	 */
	public static function validate_defaults( $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( esc_html__( 'Choose the defaults.', 'editorialorbit' ) );
		}
		foreach ( array(
			'default_status' => SitesSettings::STATUSES,
			'media_mode'     => SitesSettings::MEDIA_MODES,
			'canonical'      => SitesSettings::CANONICALS,
		) as $key => $allowed ) {
			if ( ! in_array( $value[ $key ] ?? null, $allowed, true ) ) {
				throw new InvalidArgumentException( esc_html__( 'Choose one of the options.', 'editorialorbit' ) );
			}
		}

		return array(
			'default_status' => (string) $value['default_status'],
			'media_mode'     => (string) $value['media_mode'],
			'canonical'      => (string) $value['canonical'],
		);
	}
}
