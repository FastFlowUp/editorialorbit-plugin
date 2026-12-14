<?php
/**
 * `GET|PUT /settings/articles` → `eorb_settings_articles` (settings-schema.md §7a).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Articles;

use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST inline errors); the screens escape them where they show them.

/**
 * Related posts and the "Updated" date (EO-CORE-023, EO-CORE-024, R915). Shown as the
 * **Related posts** and **Updated date** cards of Settings › General, saved through their own
 * tab key so the General option stays as it is (like the Site feed card, R490).
 *
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class ArticlesTab implements TabSchema {

	public const KEY = 'articles';

	/**
	 * Layouts of the related posts list.
	 *
	 * @var list<string>
	 */
	public const LAYOUTS = array( 'grid', 'list' );

	/**
	 * `articles`.
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * `eorb_manage_settings`.
	 */
	public function capability(): string {
		return 'eorb_manage_settings';
	}

	/**
	 * Core: always there.
	 */
	public function module(): ?string {
		return null;
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		return array(
			'related_auto'            => array(
				'type'    => 'bool',
				'default' => false,
			),
			'related_post_types'      => array(
				'type'     => 'custom',
				'default'  => array( 'post' ),
				'validate' => array( self::class, 'validate_post_types' ),
			),
			'related_count'           => array(
				'type'    => 'int',
				'default' => 3,
				'min'     => 1,
				'max'     => 12,
			),
			'related_layout'          => array(
				'type'     => 'custom',
				'default'  => 'grid',
				'validate' => array( self::class, 'validate_layout' ),
			),
			'related_show_image'      => array(
				'type'    => 'bool',
				'default' => true,
			),
			'related_show_date'       => array(
				'type'    => 'bool',
				'default' => true,
			),
			'related_show_excerpt'    => array(
				'type'    => 'bool',
				'default' => false,
			),
			'related_heading'         => array(
				'type'    => 'string',
				'default' => static fn(): string => __( 'Related posts', 'editorialorbit' ),
				'min'     => 0,
				'max'     => 100,
			),
			'related_same_campaign'   => array(
				'type'    => 'bool',
				'default' => false,
			),
			'updated_auto'            => array(
				'type'    => 'bool',
				'default' => false,
			),
			'updated_post_types'      => array(
				'type'     => 'custom',
				'default'  => array( 'post' ),
				'validate' => array( self::class, 'validate_post_types' ),
			),
			'updated_threshold_hours' => array(
				'type'    => 'int',
				'default' => 24,
				'min'     => 0,
				'max'     => 8760,
			),
			'updated_schema'          => array(
				'type'    => 'bool',
				'default' => true,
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
		if ( ! is_array( $value ) || array() === $value ) {
			throw new InvalidArgumentException( __( 'Choose at least one post type.', 'editorialorbit' ) );
		}
		$out = array();
		foreach ( $value as $type ) {
			$object = is_string( $type ) ? get_post_type_object( $type ) : null;
			if ( null === $object || ! $object->public || 'attachment' === $object->name ) {
				throw new InvalidArgumentException( __( 'Only public post types can be chosen.', 'editorialorbit' ) );
			}
			$out[] = (string) $type;
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * `grid` or `list`.
	 *
	 * @param mixed $value Submitted.
	 * @throws InvalidArgumentException With a plain message.
	 */
	public static function validate_layout( $value ): string {
		if ( ! is_string( $value ) || ! in_array( $value, self::LAYOUTS, true ) ) {
			throw new InvalidArgumentException( __( 'Choose Grid or List.', 'editorialorbit' ) );
		}

		return $value;
	}
}
