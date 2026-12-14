<?php
/**
 * Settings › Branding's context (SCR-SET-08).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Prints `window.eorbBrandingSettings` before the Settings script for people who may open the
 * tab, and loads the Media Library frame for the logo and favicon pickers.
 */
final class BrandingScreen {

	/**
	 * The Settings screen's script.
	 */
	public const SCRIPT_HANDLE = 'editorialorbit-settings';

	/**
	 * Branding settings.
	 *
	 * @var BrandingSettings
	 */
	private BrandingSettings $settings;

	/**
	 * Whether the Plan module (Home, Calendar, Board) is on.
	 *
	 * @var Closure(): bool
	 */
	private Closure $plan_on;

	/**
	 * Build the screen helper.
	 *
	 * @param BrandingSettings $settings Branding settings.
	 * @param Closure          $plan_on  Whether the Plan module is on.
	 * @phpstan-param Closure(): bool $plan_on
	 */
	public function __construct( BrandingSettings $settings, Closure $plan_on ) {
		$this->settings = $settings;
		$this->plan_on  = $plan_on;
	}

	/**
	 * Hook the Settings screen.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'add_context' ), 20 );
	}

	/**
	 * `admin_enqueue_scripts`.
	 */
	public function add_context(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing value compared with a fixed slug.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( 'eorb-settings' !== $page || ! current_user_can( 'eorb_manage_settings' ) || ! wp_script_is( self::SCRIPT_HANDLE, 'registered' ) ) {
			return;
		}

		wp_enqueue_media();
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.eorbBrandingSettings = ' . wp_json_encode( $this->context() ) . ';',
			'before'
		);
	}

	/**
	 * The section's context.
	 *
	 * @return array<string, mixed>
	 */
	public function context(): array {
		$roles = array();
		foreach ( BrandingSettings::roles() as $key => $name ) {
			$roles[] = array(
				'key'  => $key,
				'name' => $name,
			);
		}

		$general = get_option( 'eorb_settings_general', array() );

		return array(
			'roles'         => $roles,
			'planOn'        => (bool) ( $this->plan_on )(),
			'siteName'      => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'siteIconUrl'   => has_site_icon() ? (string) get_site_icon_url( 160 ) : '',
			'homeUrl'       => home_url( '/' ),
			'senderDefault' => is_array( $general ) && is_string( $general['email_sender_name'] ?? null ) && '' !== $general['email_sender_name'] ? $general['email_sender_name'] : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'logo'          => self::attachment( $this->settings->id( 'login_logo_id' ) ),
			'favicon'       => self::attachment( $this->settings->id( 'favicon_id' ) ),
			'lockedBar'     => BrandingSettings::LOCKED_ADMIN_BAR,
		);
	}

	/**
	 * What the pickers show for a chosen image.
	 *
	 * @param int $id Attachment ID.
	 * @return array{id: int, url: string, name: string}|null
	 */
	private static function attachment( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}

		$url  = wp_get_attachment_url( $id );
		$file = get_attached_file( $id );
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}

		return array(
			'id'   => $id,
			'url'  => $url,
			'name' => is_string( $file ) ? wp_basename( $file ) : '',
		);
	}
}
