<?php
/**
 * Locale and translation group of tasks and their content (R54d, EO-CORE-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Locale;

use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * The fields are data only in Stage 1 (R54d): no screen shows them and nothing branches on
 * them except these defaults. A new task without a locale gets the site's locale
 * (`get_locale()`) whatever created it (UI, REST, the editor, a template or an import), because
 * `TaskRepository::insert()` runs every new row through with_default(); its content row copies
 * the task's values (`ContentService::create()`). `translation_group` is the ID of the first
 * task of a group of translations and only an identifier: deleting that task changes nothing.
 */
final class LocaleDefaults {

	/**
	 * A WordPress locale such as `en_US`, `de_DE` or `pt_BR_formal` (data-model.md).
	 */
	public const PATTERN = '/^[a-z]{2,3}(_[A-Z]{2})?(_[a-z0-9]+)?$/';

	/**
	 * Column width of `locale` on `eorb_tasks` and `eorb_contents`.
	 */
	public const MAX_LENGTH = 20;

	/**
	 * The site's locale, used for new tasks.
	 */
	public static function site_locale(): string {
		return get_locale();
	}

	/**
	 * Whether a value is a WordPress locale code that fits the column.
	 *
	 * @param mixed $value Value.
	 */
	public static function is_valid_locale( $value ): bool {
		return is_string( $value )
			&& strlen( $value ) <= self::MAX_LENGTH
			&& 1 === preg_match( self::PATTERN, $value );
	}

	/**
	 * New task columns with the locale filled in when it's missing or empty.
	 *
	 * @param array<string, string|int|null> $data Column => value.
	 * @return array<string, string|int|null>
	 */
	public static function with_default( array $data ): array {
		if ( ! isset( $data['locale'] ) || '' === $data['locale'] ) {
			$data['locale'] = self::site_locale();
		}

		return $data;
	}

	/**
	 * A locale sent by a client.
	 *
	 * @param mixed $value Raw value.
	 * @throws RestError `400 eorb_invalid_locale`.
	 */
	public static function valid_locale( $value ): string {
		if ( ! self::is_valid_locale( $value ) ) {
			throw new RestError( 'eorb_invalid_locale', __( 'Use a WordPress locale such as en_US or de_DE.', 'editorialorbit' ), 400, array( 'field' => 'locale' ) );
		}

		return (string) $value;
	}

	/**
	 * A translation group sent by a client: null (no group) or a task the current user can view.
	 *
	 * @param mixed $value Raw value.
	 * @throws RestError `400 eorb_invalid_translation_group`.
	 */
	public static function valid_translation_group( $value ): ?int {
		if ( null === $value ) {
			return null;
		}

		$id = is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ? (int) $value : 0;
		if ( $id <= 0 || ! current_user_can( 'eorb_view_task', $id ) ) {
			throw new RestError( 'eorb_invalid_translation_group', __( 'Choose a task you can see as the translation group.', 'editorialorbit' ), 400, array( 'field' => 'translation_group' ) );
		}

		return $id;
	}
}
