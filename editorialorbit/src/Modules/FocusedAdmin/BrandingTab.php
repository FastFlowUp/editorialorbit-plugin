<?php
/**
 * The stored Branding settings tab: `eorb_settings_branding` through `GET|PUT /settings/branding`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use EditorialOrbit\Core\Security\Kses;
use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST inline errors); the screen escapes them where it shows them.

/**
 * Settings-schema.md §11 (EO-ADM-001…008, EO-SET-012; M5-T07). Saved through the shared
 * SettingsRepository, which logs `settings.saved` with the changed keys (TC-ADM-001e). The tab
 * exists only while module `focused_admin` is on (SCR-SET-08 "Module off").
 *
 * Choices the docs left open (R505): a `PUT` that hides an Administrator's menus or admin bar
 * items, or the locked admin bar items, is saved with those parts removed rather than refused
 * (adm.md open question 1); a landing path is checked when someone signs in, not when it's saved,
 * and anyone who can't open it lands on the Dashboard (open question 2).
 *
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class BrandingTab implements TabSchema {

	/**
	 * The REST tab key (option `eorb_settings_branding`).
	 */
	public const KEY = 'branding';

	/**
	 * Login logo: types and size (EO-ADM-006, EO-SET-012).
	 *
	 * @var list<string>
	 */
	public const LOGO_TYPES = array( 'image/png', 'image/jpeg', 'image/svg+xml', 'image/webp' );
	public const LOGO_BYTES = 1048576;

	/**
	 * Admin favicon: types and size (EO-ADM-007).
	 *
	 * @var list<string>
	 */
	public const FAVICON_TYPES = array( 'image/png', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/svg+xml' );
	public const FAVICON_BYTES = 204800;

	/**
	 * The REST tab key.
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
	 * Only while module `focused_admin` is on.
	 */
	public function module(): ?string {
		return 'focused_admin';
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		$colors = array();
		foreach ( array( 'login_bg_color', 'login_button_color', 'login_button_text_color' ) as $key ) {
			$colors[ $key ] = array(
				'type'     => 'custom',
				'default'  => '',
				'validate' => static fn( $value ): string => self::color( $value ),
			);
		}

		return array_merge(
			array(
				'enabled'              => array(
					'type'    => 'bool',
					'default' => false,
				),
				'hidden_menus'         => array(
					'type'     => 'custom',
					'default'  => static fn(): array => BrandingSettings::default_role_lists( BrandingSettings::DEFAULT_HIDDEN_MENUS ),
					'validate' => static fn( $value ): array => self::role_lists( $value, '#^[A-Za-z0-9_\-./?=&%]{1,200}$#' ),
				),
				'allowed_widgets'      => array(
					'type'     => 'custom',
					'default'  => static fn(): array => BrandingSettings::default_role_lists( array() ),
					'validate' => static fn( $value ): array => self::role_lists( $value, '#^[A-Za-z0-9_\-]{1,200}$#' ),
				),
				'hide_foreign_notices' => array(
					'type'    => 'bool',
					'default' => true,
				),
				'hidden_admin_bar'     => array(
					'type'     => 'custom',
					'default'  => static fn(): array => BrandingSettings::default_role_lists( BrandingSettings::DEFAULT_HIDDEN_ADMIN_BAR ),
					'validate' => static fn( $value ): array => self::admin_bar( $value ),
				),
				'landing'              => array(
					'type'     => 'custom',
					'default'  => static fn(): array => BrandingSettings::default_landing(),
					'validate' => static fn( $value ): array => self::landing( $value ),
				),
				'login_logo_id'        => array(
					'type'     => 'custom',
					'default'  => 0,
					'validate' => static fn( $value ): int => self::attachment( $value, self::LOGO_TYPES, self::LOGO_BYTES, __( 'Use a PNG, JPG, SVG or WebP image up to 1 MB.', 'editorialorbit' ) ),
				),
				'login_logo_url'       => array(
					'type'     => 'custom',
					'default'  => '',
					'validate' => static fn( $value ): string => self::url( $value ),
				),
			),
			$colors,
			array(
				'color_scheme_roles' => array(
					'type'     => 'custom',
					'default'  => array(),
					'validate' => static fn( $value ): array => self::roles( $value ),
				),
				'howdy_text'         => array(
					'type'     => 'custom',
					'default'  => '',
					'validate' => static fn( $value ): string => self::howdy( $value ),
				),
				'footer_text'        => array(
					'type'     => 'custom',
					'default'  => '',
					'validate' => static fn( $value ): string => self::footer( $value ),
				),
				'favicon_id'         => array(
					'type'     => 'custom',
					'default'  => 0,
					'validate' => static fn( $value ): int => self::attachment( $value, self::FAVICON_TYPES, self::FAVICON_BYTES, __( 'Use a PNG, ICO or SVG image up to 200 KB.', 'editorialorbit' ) ),
				),
				'sender_name'        => array(
					'type'    => 'string',
					'default' => '',
					'max'     => 100,
				),
				'sender_email'       => array(
					'type'    => 'email',
					'default' => '',
				),
			)
		);
	}

	/**
	 * Per-role lists. Administrator is dropped: administrators always see everything (rule 3).
	 *
	 * @param mixed  $value   Sent value.
	 * @param string $pattern What each item must look like.
	 * @return array<string, list<string>>
	 * @throws InvalidArgumentException When a role or item isn't valid.
	 */
	public static function role_lists( $value, string $pattern ): array {
		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			throw new InvalidArgumentException( __( 'Choose items for each role.', 'editorialorbit' ) );
		}

		$roles = BrandingSettings::roles();
		$clean = array();
		foreach ( $value as $role => $items ) {
			$role = (string) $role;
			if ( 'administrator' === $role ) {
				continue;
			}
			if ( ! isset( $roles[ $role ] ) ) {
				/* translators: %s: a role key. */
				throw new InvalidArgumentException( sprintf( __( 'There\'s no role called "%s".', 'editorialorbit' ), $role ) );
			}
			if ( ! is_array( $items ) || ! array_is_list( $items ) || count( $items ) > 200 ) {
				throw new InvalidArgumentException( __( 'Choose items for each role.', 'editorialorbit' ) );
			}
			$list = array();
			foreach ( $items as $item ) {
				if ( ! is_string( $item ) || 1 !== preg_match( $pattern, $item ) ) {
					/* translators: %s: the item that isn't valid. */
					throw new InvalidArgumentException( sprintf( __( '"%s" isn\'t allowed here.', 'editorialorbit' ), is_scalar( $item ) ? (string) $item : '' ) );
				}
				$list[] = $item;
			}
			$clean[ $role ] = array_values( array_unique( $list ) );
		}

		return $clean;
	}

	/**
	 * Admin bar items per role, without the items that always stay (EO-ADM-004).
	 *
	 * @param mixed $value Sent value.
	 * @return array<string, list<string>>
	 */
	private static function admin_bar( $value ): array {
		$lists = self::role_lists( $value, '#^[A-Za-z0-9_\-]{1,200}$#' );
		foreach ( $lists as $role => $ids ) {
			$lists[ $role ] = array_values( array_diff( $ids, BrandingSettings::LOCKED_ADMIN_BAR ) );
		}

		return $lists;
	}

	/**
	 * Landing rows in order.
	 *
	 * @param mixed $value Sent value.
	 * @return list<array{role: string, screen: string}>
	 * @throws InvalidArgumentException When a row isn't valid.
	 */
	private static function landing( $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new InvalidArgumentException( __( 'Choose a screen for each role.', 'editorialorbit' ) );
		}

		$roles = BrandingSettings::roles();
		$rows  = array();
		$seen  = array();
		foreach ( $value as $row ) {
			$role   = is_array( $row ) && is_string( $row['role'] ?? null ) ? $row['role'] : '';
			$screen = is_array( $row ) && is_string( $row['screen'] ?? null ) ? trim( $row['screen'] ) : '';
			if ( ! isset( $roles[ $role ] ) || isset( $seen[ $role ] ) ) {
				throw new InvalidArgumentException( __( 'Choose each role once.', 'editorialorbit' ) );
			}
			if ( ! in_array( $screen, BrandingSettings::SCREENS, true ) && ! BrandingSettings::is_admin_path( $screen ) ) {
				throw new InvalidArgumentException( __( 'Choose a screen, or enter a wp-admin page such as edit.php.', 'editorialorbit' ) );
			}
			$seen[ $role ] = true;
			$rows[]        = array(
				'role'   => $role,
				'screen' => $screen,
			);
		}

		return $rows;
	}

	/**
	 * An attachment of an allowed type and size, or 0 for none.
	 *
	 * @param mixed    $value   Sent value.
	 * @param string[] $types   Allowed MIME types.
	 * @param int      $bytes   Largest size.
	 * @param string   $message Inline error.
	 * @throws InvalidArgumentException When the file isn't allowed.
	 */
	public static function attachment( $value, array $types, int $bytes, string $message ): int {
		if ( is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) ) {
			$value = (int) $value;
		}
		if ( 0 === $value || null === $value ) {
			return 0;
		}
		if ( ! is_int( $value ) || $value < 0 || 'attachment' !== get_post_type( $value ) ) {
			throw new InvalidArgumentException( __( 'Choose an image from the Media Library.', 'editorialorbit' ) );
		}

		$mime = (string) get_post_mime_type( $value );
		$file = get_attached_file( $value );
		$size = is_string( $file ) && is_readable( $file ) ? (int) filesize( $file ) : 0;
		if ( 0 === $size ) {
			$size = self::meta_size( wp_get_attachment_metadata( $value ) ); // Offloaded files: the size WordPress recorded.
		}

		if ( ! in_array( $mime, $types, true ) || 0 === $size || $size > $bytes ) {
			throw new InvalidArgumentException( $message );
		}

		return $value;
	}

	/**
	 * The file size in attachment metadata, or 0.
	 *
	 * @param mixed $meta Attachment metadata.
	 */
	private static function meta_size( $meta ): int {
		return is_array( $meta ) && is_numeric( $meta['filesize'] ?? null ) ? (int) $meta['filesize'] : 0;
	}

	/**
	 * `#rrggbb`, or '' for WordPress's own colour (TC-ADM-006c).
	 *
	 * @param mixed $value Sent value.
	 * @throws InvalidArgumentException When it isn't a six-digit hex colour.
	 */
	private static function color( $value ): string {
		if ( '' === $value || null === $value ) {
			return '';
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/^#[0-9a-fA-F]{6}$/', $value ) ) {
			throw new InvalidArgumentException( __( 'Enter a colour like #3346C9.', 'editorialorbit' ) );
		}

		return strtoupper( $value );
	}

	/**
	 * An http(s) address, or '' for the site's home page.
	 *
	 * @param mixed $value Sent value.
	 * @throws InvalidArgumentException When it isn't a web address.
	 */
	private static function url( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : $value;
		if ( '' === $value || null === $value ) {
			return '';
		}
		$clean = is_string( $value ) ? esc_url_raw( $value, array( 'http', 'https' ) ) : '';
		if ( '' === $clean || 1 !== preg_match( '#^https?://[^/\s]+#i', $clean ) ) {
			throw new InvalidArgumentException( __( 'Enter a web address that starts with https://.', 'editorialorbit' ) );
		}

		return $clean;
	}

	/**
	 * Existing roles.
	 *
	 * @param mixed $value Sent value.
	 * @return list<string>
	 * @throws InvalidArgumentException When a role doesn't exist.
	 */
	private static function roles( $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new InvalidArgumentException( __( 'Choose roles.', 'editorialorbit' ) );
		}
		$clean = array();
		foreach ( $value as $role ) {
			if ( ! is_string( $role ) || null === wp_roles()->get_role( $role ) ) {
				/* translators: %s: a role key. */
				throw new InvalidArgumentException( sprintf( __( 'There\'s no role called "%s".', 'editorialorbit' ), is_scalar( $role ) ? (string) $role : '' ) );
			}
			$clean[] = $role;
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * The admin bar greeting: plain text, up to 50 characters, `%s` for the name (TC-ADM-007e).
	 *
	 * @param mixed $value Sent value.
	 * @throws InvalidArgumentException When it's too long or not text.
	 */
	private static function howdy( $value ): string {
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( __( 'Enter text on one line.', 'editorialorbit' ) );
		}
		if ( self::length( $value ) > 50 ) {
			throw new InvalidArgumentException( __( 'Use up to 50 characters.', 'editorialorbit' ) );
		}

		return sanitize_text_field( $value );
	}

	/**
	 * Footer text: up to 500 characters with links and basic formatting only (TC-ADM-007d).
	 *
	 * @param mixed $value Sent value.
	 * @throws InvalidArgumentException When it's too long or not text.
	 */
	private static function footer( $value ): string {
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( __( 'Enter text.', 'editorialorbit' ) );
		}
		if ( self::length( $value ) > 500 ) {
			throw new InvalidArgumentException( __( 'Use up to 500 characters.', 'editorialorbit' ) );
		}

		return trim( Kses::clean_footer( $value ) );
	}

	/**
	 * Characters in a string.
	 *
	 * @param string $value Text.
	 */
	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : (int) preg_match_all( '/./us', $value );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
