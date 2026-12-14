<?php
/**
 * `GET|PUT /settings/feeds` → `eorb_settings_feeds` (settings-schema.md §7).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Feeds;

use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Shown as the "Feeds" section of Settings › General; saved through its own tab key so the
 * General option stays as it is.
 *
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class FeedsTab implements TabSchema {

	/**
	 * `feeds`.
	 */
	public function key(): string {
		return 'feeds';
	}

	/**
	 * `eorb_manage_settings`.
	 */
	public function capability(): string {
		return 'eorb_manage_settings';
	}

	/**
	 * The Feeds module.
	 */
	public function module(): ?string {
		return 'feeds';
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		return array(
			'post_types'       => array(
				'type'     => 'custom',
				'default'  => array( 'post' ),
				'validate' => array( self::class, 'validate_post_types' ),
			),
			'discovery_link'   => array(
				'type'    => 'bool',
				'default' => true,
			),
			'expose_campaigns' => array(
				'type'    => 'bool',
				'default' => false,
			),
		);
	}

	/**
	 * Public post types only, at least one.
	 *
	 * @param mixed $value Submitted.
	 * @return list<string>
	 * @throws InvalidArgumentException With a plain message.
	 */
	public static function validate_post_types( $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( esc_html__( 'Choose at least one post type.', 'editorialorbit' ) );
		}
		$out = array();
		foreach ( $value as $type ) {
			$object = is_string( $type ) ? get_post_type_object( $type ) : null;
			if ( null === $object || ! $object->public ) {
				throw new InvalidArgumentException( esc_html__( 'Only public post types can be in the feed.', 'editorialorbit' ) );
			}
			$out[] = (string) $type;
		}
		if ( array() === $out ) {
			throw new InvalidArgumentException( esc_html__( 'Choose at least one post type.', 'editorialorbit' ) );
		}

		return array_values( array_unique( $out ) );
	}
}
