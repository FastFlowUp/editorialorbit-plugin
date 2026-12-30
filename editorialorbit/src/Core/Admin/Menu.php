<?php
/**
 * The EditorialOrbit admin menu (EO-CORE-006, R48): Home · Plan · Campaigns · Library · Reports · Settings.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Rest\UserPreferences;
use EditorialOrbit\Core\Security\ExternalRequests;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Modules\ConnectedSite\SiteMode;
use EditorialOrbit\Plugin;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the top-level menu from the screen registry.
 */
final class Menu {

	/**
	 * Notices from WordPress and other plugins, folded on our screens (R280).
	 *
	 * @var SiteNotices
	 */
	private SiteNotices $notices;

	/**
	 * Build the menu.
	 *
	 * @param ScreenRegistry   $screens Every screen.
	 * @param AssetLoader      $assets  Enqueues each screen's script.
	 * @param SiteNotices|null $notices Collects other plugins' notices.
	 */
	public function __construct( private ScreenRegistry $screens, private AssetLoader $assets, ?SiteNotices $notices = null ) {
		$this->notices = $notices ?? new SiteNotices();
	}

	/**
	 * Hook into wp-admin.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_pages' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
	}

	/**
	 * Add the top-level menu, its items and the hidden pages.
	 * Nothing is added when the user can open none of the items.
	 */
	public function add_pages(): void {
		// A connected site shows EditorialOrbit › Main site (ConnectedSite\MainSiteScreen) and,
		// for what readers see around an article, Settings with only Related posts and Updated
		// date (R946).
		if ( SiteMode::is_connected() ) {
			// After the Main site menu (priority 10), so Settings comes second.
			add_action( 'admin_menu', array( $this, 'add_connected_settings' ), 20 );
			return;
		}

		$items = $this->screens->menu_items_for_current_user();

		if ( array() === $items ) {
			return;
		}

		$top = $items[0];

		add_menu_page(
			__( 'EditorialOrbit', 'editorialorbit' ),
			__( 'EditorialOrbit', 'editorialorbit' ),
			$top->capability, // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- from the screen definition.
			$top->slug,
			$this->callback( $top ),
			self::icon()
			// No position: WordPress puts the item after its own (below Settings), like other plugins'.
		);

		foreach ( $items as $screen ) {
			// The first item shares the top-level page, which already prints the screen.
			$this->add_submenu( $top->slug, $screen, $screen->slug !== $top->slug );
		}

		$hidden = array();
		foreach ( $this->screens->available() as $screen ) {
			if ( $screen->hidden ) {
				$this->add_submenu( $top->slug, $screen );
				$hidden[] = $screen->slug;
			}
		}

		// Hidden pages leave the menu only once WordPress has checked access to them and
		// found their parent: removing them on admin_menu makes WordPress refuse the page
		// ("Sorry, you are not allowed…") because it can no longer find its parent.
		if ( array() !== $hidden ) {
			add_action(
				'admin_head',
				static function () use ( $top, $hidden ): void {
					foreach ( $hidden as $slug ) {
						remove_submenu_page( $top->slug, $slug );
					}
				}
			);
		}
	}

	/**
	 * A connected site's EditorialOrbit › Settings (R946): the Settings screen, which shows only
	 * the Related posts and Updated date cards there (SettingsRegistry::CONNECTED_TABS).
	 */
	public function add_connected_settings(): void {
		$settings = $this->screens->get( 'eorb-settings' );
		if ( null !== $settings ) {
			$this->add_submenu( SiteMode::PAGE, $settings );
		}
	}

	/**
	 * Mark EditorialOrbit screens so their CSS can scope to them.
	 *
	 * @param string $classes Space-separated body classes.
	 */
	public function body_class( string $classes ): string {
		$screen = $this->current_screen();

		return null === $screen ? $classes : $classes . ' editorialorbit-screen';
	}

	/**
	 * The screen being viewed, if it is one of ours.
	 */
	public function current_screen(): ?Screen {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return '' === $page ? null : $this->screens->get( $page );
	}

	/**
	 * Add one submenu page whose load hook enqueues the screen's assets.
	 *
	 * @param string $parent_slug   Parent slug.
	 * @param Screen $screen        Screen to add.
	 * @param bool   $with_callback Whether to attach the render callback.
	 */
	private function add_submenu( string $parent_slug, Screen $screen, bool $with_callback = true ): void {
		$hook = add_submenu_page(
			$parent_slug,
			$screen->label,
			$screen->label,
			$screen->capability, // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- from the screen definition.
			$screen->slug,
			$with_callback ? $this->callback( $screen ) : ''
		);

		if ( is_string( $hook ) ) {
			add_action(
				'load-' . $hook,
				function () use ( $screen ): void {
					$this->assets->enqueue_screen( $screen );
					$this->notices->collect();
					NativeEmoji::keep();
					HelpLinks::add( $screen->slug, $screen->label );
				}
			);
		}
	}

	/**
	 * The page callback that prints the mount node.
	 *
	 * @param Screen $screen Screen to render.
	 */
	private function callback( Screen $screen ): callable {
		return function () use ( $screen ): void {
			$this->screens->render( $screen, $this->boot_data( $screen ), $this->notices->render() );
		};
	}

	/**
	 * Where WordPress serves one of its own scripts.
	 *
	 * @param string $handle Script handle.
	 */
	private static function core_script_url( string $handle ): string {
		$scripts = wp_scripts();
		$script  = $scripts->registered[ $handle ] ?? null;
		if ( null === $script || ! is_string( $script->src ) || '' === $script->src ) {
			return '';
		}
		$src = str_starts_with( $script->src, '/' ) && ! str_starts_with( $script->src, '//' ) ? $scripts->base_url . $script->src : $script->src;

		return esc_url_raw( is_string( $script->ver ) ? add_query_arg( 'ver', $script->ver, $src ) : $src );
	}

	/**
	 * Data every screen's script starts from.
	 *
	 * @param Screen $screen Screen being rendered.
	 * @return array<string, mixed>
	 */
	private function boot_data( Screen $screen ): array {
		$user = wp_get_current_user();
		$data = array(
			'screen'    => $screen->entry,
			'page'      => $screen->slug,
			'restRoot'  => esc_url_raw( rest_url( 'editorialorbit/v1' ) ),
			'restNonce' => wp_create_nonce( 'wp_rest' ),
			'adminUrl'  => esc_url_raw( admin_url() ),
			// This site's title, for cards that name it (R953); the screens escape it.
			'siteName'  => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'version'   => EORB_VERSION,
			'user'      => array(
				'id'        => $user->ID,
				'name'      => $user->display_name,
				'firstName' => self::first_name( $user ),
				'avatar'    => (string) get_avatar_url( $user->ID ),
				// Single-key shortcuts, unless turned off in the profile (EO-CORE-006, WCAG 2.1.4).
				'shortcuts' => ShortcutsPreference::enabled( $user->ID ),
			),
			'can'       => self::can( $user ),
			'menu'      => array_map(
				static fn( Screen $item ): array => array(
					'slug'  => $item->slug,
					'label' => $item->label,
					'url'   => esc_url_raw( admin_url( 'admin.php?page=' . $item->slug ) ),
				),
				$this->screens->menu_items_for_current_user()
			),
		);

		// The Settings screen gets the sections this user may open (IA §1.3).
		$container = Plugin::instance()->container();
		if ( 'eorb-settings' === $screen->slug && $container->has( SettingsRegistry::class ) ) {
			$data['settings'] = $container->get( SettingsRegistry::class )->boot_data( $user->ID );
		}

		// The Plan page opens on the remembered view without waiting for a request (M1-T66).
		if ( 'eorb-plan' === $screen->slug ) {
			$data['plan'] = array(
				'prefs'   => ( new UserPreferences() )->plan( $user->ID ),
				// Board swimlanes by Campaign or Site need those modules (R816).
				'modules' => array(
					'campaigns' => ! $container->has( ModuleLoader::class ) || $container->get( ModuleLoader::class )->is_effective( 'plan_pro' ),
					'sites'     => ! $container->has( ModuleLoader::class ) || $container->get( ModuleLoader::class )->is_effective( 'sites' ),
				),
			);
		}

		// The task page opens its right panel as the user left it, before any request (M1-T70).
		if ( 'eorb-task' === $screen->slug ) {
			$data['task'] = array(
				'prefs'     => ( new UserPreferences() )->task_page( $user->ID ),
				// The SEO analysis worker uses WordPress's own lodash, not a second copy (R1003).
				'lodash'    => self::core_script_url( 'lodash' ),
				// The Files panel checks size before uploading (EO-PLAN-035); the route checks again.
				'uploads'   => array(
					'max_size'   => wp_max_upload_size(),
					'can_upload' => current_user_can( 'upload_files' ),
					// From a link says it's turned off before any request (EO-WF-044, M1-T136).
					'from_link'  => ! ( new ExternalRequests() )->disabled(),
				),
				// Workflows off: no Steps panel (EO-WF-005, TC-WF-005h).
				'workflows' => ! $container->has( ModuleLoader::class ) || $container->get( ModuleLoader::class )->is_effective( 'workflows' ),
			);
		}

		return $data;
	}

	/**
	 * Capabilities the screens use to show or hide controls (rest-api.md §1.5): the
	 * `eorb_*` capability names without the prefix, like the Task shape's `can`. The REST
	 * routes still check every capability themselves.
	 */
	public const BOOT_CAPS = array( 'view_plan', 'create_tasks', 'edit_all_tasks', 'approve', 'publish', 'manage_settings', 'manage_workflows', 'manage_campaigns', 'view_analytics', 'view_activity', 'manage_library', 'manage_collections', 'archive_assets' );

	/**
	 * The current user's screen capabilities.
	 *
	 * @param WP_User $user User.
	 * @return array<string, bool>
	 */
	private static function can( WP_User $user ): array {
		$can = array();
		foreach ( self::BOOT_CAPS as $key ) {
			$can[ $key ] = $user->has_cap( 'eorb_' . $key ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- names from BOOT_CAPS.
		}

		return $can;
	}

	/**
	 * The name to greet someone by: their first name, or the first word of their display
	 * name without one.
	 *
	 * @param WP_User $user User.
	 */
	private static function first_name( WP_User $user ): string {
		$first = trim( (string) $user->first_name );
		if ( '' !== $first ) {
			return $first;
		}

		$words = preg_split( '/\s+/u', trim( (string) $user->display_name ) );

		return is_array( $words ) ? (string) $words[0] : '';
	}

	/**
	 * The orbit mark as a data URI, coloured by the admin scheme (core fills `fill="black"` icons).
	 */
	private static function icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M10 6.5a3.5 3.5 0 1 1 0 7 3.5 3.5 0 0 1 0-7Zm0-5c4.7 0 8.5 3.8 8.5 8.5S14.7 18.5 10 18.5 1.5 14.7 1.5 10 5.3 1.5 10 1.5Zm0 1.6a6.9 6.9 0 1 0 0 13.8A6.9 6.9 0 0 0 10 3.1Zm5.6 1.1a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Z"/></svg>';

		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- add_menu_page() takes SVG icons as base64 data URIs.
	}
}
