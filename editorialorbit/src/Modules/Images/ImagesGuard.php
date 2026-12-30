<?php
/**
 * Always loaded: refuses Image optimisation without image tools or beside another optimiser,
 * and turns it off when one appears (EO-IMG-001, EO-IMG-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\ServiceProvider;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A Core extension (it loads whether `images` is on or off), so Settings › Modules can explain
 * why the switch is locked and an `admin_init` check can turn the module off when ShortPixel,
 * Imagify, Smush or EWWW is activated (images.md §9). Nothing is ever deleted.
 */
final class ImagesGuard implements ServiceProvider {

	public const MODULE = 'images';

	/**
	 * User meta: the Media Library conflict banner was dismissed (value: the conflict's `at`).
	 */
	public const DISMISSED_META = 'eorb_img_conflict_dismissed';

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Keep the container for the activity logger.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;
	}

	/**
	 * Add the hooks.
	 */
	public function boot(): void {
		add_filter( 'eorb_module_enable_error', array( $this, 'enable_error' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'check_conflict' ) );
		add_action( 'eorb_module_toggled', array( $this, 'module_toggled' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'media_library_notice' ) );
		add_action( 'wp_ajax_eorb_img_dismiss_conflict', array( $this, 'dismiss_notice' ) );
		add_filter( 'eorb_settings_tabs', array( $this, 'settings_tab' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_settings' ), 20 );
	}

	/**
	 * `eorb_settings_tabs`: with another optimiser active (or after it turned the module off),
	 * Settings › Images stays in the side nav and shows why (SCR-IMG-06).
	 *
	 * @param mixed $tabs Items.
	 * @return mixed
	 */
	public function settings_tab( $tabs ) {
		if ( ! is_array( $tabs ) || ! isset( $tabs['images'] ) || ! is_array( $tabs['images'] ) ) {
			return $tabs;
		}
		if ( ! self::switched_on() && ( null !== self::conflict() || null !== ConflictDetector::active() ) ) {
			$tabs['images']['module'] = null;
		}

		return $tabs;
	}

	/**
	 * Settings screen: the Images section script and what it starts from.
	 */
	public function enqueue_settings(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'eorb-settings' !== $page || ! current_user_can( 'eorb_manage_settings' ) || null === $this->container || ! $this->container->has( AssetLoader::class ) ) {
			return;
		}
		$loader = $this->container->get( AssetLoader::class );
		if ( ! $loader->enqueue_entry( 'settings-images' ) ) {
			return;
		}
		$handle = 'editorialorbit-settings-images';
		$script = wp_scripts()->query( $handle, 'registered' );
		if ( false !== $script && ! in_array( 'editorialorbit-settings', $script->deps, true ) ) {
			$script->deps[] = 'editorialorbit-settings';
		}

		$conflict = self::conflict();
		$roles    = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$roles[] = array(
				'slug' => (string) $slug,
				'name' => translate_user_role( (string) $name ),
			);
		}
		$boot = array(
			'moduleOn'     => self::switched_on(),
			'activePlugin' => ConflictDetector::active(),
			'conflict'     => null === $conflict ? null : array(
				'plugin'  => $conflict['plugin'],
				'at'      => $conflict['at'],
				'message' => self::turned_off_message( $conflict ),
			),
			'pluginsUrl'   => admin_url( 'plugins.php' ),
			'roles'        => $roles,
			/**
			 * Filters the help page linked from "Your server can't make AVIF files".
			 *
			 * @param string $url Address.
			 */
			'helpUrl'      => (string) apply_filters( 'eorb_img_help_url', 'https://editorialorbit.com/docs/images/server-support' ),
		);
		wp_add_inline_script( $handle, 'window.eorbImages = ' . wp_json_encode( $boot ) . ';', 'before' );
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

	/**
	 * `eorb_module_enable_error`: `409 eorb_no_image_editor` or `409 eorb_module_conflict`.
	 *
	 * @param mixed  $error Earlier refusal.
	 * @param string $key   Module key.
	 * @return mixed
	 */
	public function enable_error( $error, $key ) {
		if ( self::MODULE !== $key || $error instanceof WP_Error ) {
			return $error;
		}

		return self::refusal();
	}

	/**
	 * Why Image optimisation can't be turned on now, or null.
	 */
	public static function refusal(): ?WP_Error {
		$plugin = ConflictDetector::active();
		if ( null !== $plugin ) {
			return new WP_Error(
				'eorb_module_conflict',
				sprintf(
					/* translators: %s: plugin name, e.g. "Smush". */
					__( 'Image optimisation stays off while %s is active. Two optimisers would compress your images twice.', 'editorialorbit' ),
					$plugin
				),
				array(
					'status' => 409,
					'plugin' => $plugin,
				)
			);
		}

		if ( ! Capabilities::has_editor() ) {
			return new WP_Error(
				'eorb_no_image_editor',
				__( 'This server has no image tools. Ask your host to enable Imagick or GD.', 'editorialorbit' ),
				array( 'status' => 409 )
			);
		}

		return null;
	}

	/**
	 * Whether the `images` switch is saved as on.
	 */
	public static function switched_on(): bool {
		$switches = get_option( ModuleLoader::OPTION, array() );

		return is_array( $switches ) && ! empty( $switches[ self::MODULE ] ) && 'false' !== $switches[ self::MODULE ];
	}

	/**
	 * `admin_init`: turn the module off when another optimiser became active (EO-IMG-008).
	 */
	public function check_conflict(): void {
		if ( ! self::switched_on() ) {
			return;
		}

		$plugin = ConflictDetector::active();
		if ( null === $plugin ) {
			return;
		}

		$this->turn_off_for( $plugin );
	}

	/**
	 * Save the module off, record the conflict and log `images.conflict_off`. Files and settings stay.
	 *
	 * @param string $plugin The other optimiser.
	 */
	public function turn_off_for( string $plugin ): void {
		$switches = get_option( ModuleLoader::OPTION, array() );
		$switches = is_array( $switches ) ? $switches : array();

		$switches[ self::MODULE ] = false;
		update_option( ModuleLoader::OPTION, $switches );

		$settings = get_option( ImagesSettings::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();

		$settings['conflict'] = array(
			'plugin' => $plugin,
			'at'     => gmdate( 'c' ),
		);
		update_option( ImagesSettings::OPTION, $settings );

		$logger = $this->logger();
		if ( null !== $logger ) {
			$logger->log(
				'images.conflict_off',
				'module',
				0,
				array( 'meta' => array( 'plugin' => $plugin ) )
			);
		}

		/** This action is documented in src/Core/Settings/ModuleSwitcher.php */
		do_action( 'eorb_module_toggled', self::MODULE, false, 0, 'system' );
	}

	/**
	 * `eorb_module_toggled`: turning Image optimisation on again clears the conflict note, and
	 * the first time it turns on (the setup offer or Settings › Modules) it saves the Balanced
	 * defaults, logged as `settings.saved` for the `images` tab (EO-CORE-012, R64c).
	 *
	 * @param mixed $key     Module key.
	 * @param mixed $enabled New state.
	 * @param mixed $user_id Who turned it on.
	 */
	public function module_toggled( $key, $enabled, $user_id = 0 ): void {
		if ( self::MODULE !== $key || ! $enabled ) {
			return;
		}

		$settings = get_option( ImagesSettings::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		if ( isset( $settings['conflict'] ) ) {
			unset( $settings['conflict'] );
			update_option( ImagesSettings::OPTION, $settings );
		}

		if ( array() !== $settings ) {
			return;
		}

		$defaults = ( new ImagesSettings( new Capabilities() ) )->defaults();
		update_option( ImagesSettings::OPTION, $defaults );
		$this->logger()?->log(
			'settings.saved',
			'settings',
			0,
			array(
				'actor_id' => is_numeric( $user_id ) ? (int) $user_id : 0,
				'meta'     => array(
					'tab'          => 'images',
					'changed_keys' => array_keys( $defaults ),
				),
			)
		);
	}

	/**
	 * The stored conflict note, or null.
	 *
	 * @return array{plugin: string, at: string}|null
	 */
	public static function conflict(): ?array {
		$settings = get_option( ImagesSettings::OPTION, array() );
		if ( ! is_array( $settings ) || ! isset( $settings['conflict'] ) || ! is_array( $settings['conflict'] ) || ! isset( $settings['conflict']['plugin'] ) ) {
			return null;
		}

		return array(
			'plugin' => (string) $settings['conflict']['plugin'],
			'at'     => (string) ( $settings['conflict']['at'] ?? '' ),
		);
	}

	/**
	 * The "turned itself off" sentence.
	 *
	 * @param array{plugin: string, at: string} $conflict The conflict.
	 */
	public static function turned_off_message( array $conflict ): string {
		$time = strtotime( $conflict['at'] );
		$date = false === $time ? '' : wp_date( (string) get_option( 'date_format', 'j M' ), $time );

		return sprintf(
			/* translators: 1: plugin name, 2: date. */
			__( 'Image optimisation turned itself off because %1$s was activated on %2$s. Nothing was deleted.', 'editorialorbit' ),
			$conflict['plugin'],
			(string) $date
		);
	}

	/**
	 * `admin_notices` on the Media Library: the conflict banner, once per user (SCR-IMG-06).
	 */
	public function media_library_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || 'upload' !== $screen->id || ! current_user_can( 'eorb_manage_settings' ) || self::switched_on() ) {
			return;
		}

		$conflict = self::conflict();
		if ( null === $conflict || get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) === $conflict['at'] ) {
			return;
		}

		$nonce = wp_create_nonce( 'eorb_img_dismiss_conflict' );
		printf(
			'<div class="notice notice-warning is-dismissible eo-img-conflict-notice" data-nonce="%1$s"><p>%2$s</p></div>',
			esc_attr( $nonce ),
			esc_html( self::turned_off_message( $conflict ) )
		);
		// Dismissal is remembered per user; a tiny inline handler avoids a script bundle on upload.php.
		wp_register_script( 'editorialorbit-image-conflict', false, array(), EORB_VERSION, array( 'in_footer' => true ) );
		wp_enqueue_script( 'editorialorbit-image-conflict' );
		wp_add_inline_script(
			'editorialorbit-image-conflict',
			'document.addEventListener("click",function(e){var n=e.target.closest(".eo-img-conflict-notice .notice-dismiss");if(!n){return;}var b=new FormData();b.append("action","eorb_img_dismiss_conflict");b.append("_wpnonce",n.parentNode.getAttribute("data-nonce"));fetch(' . wp_json_encode( admin_url( 'admin-ajax.php' ) ) . ',{method:"POST",body:b,credentials:"same-origin"});});'
		);
	}

	/**
	 * `wp_ajax_eorb_img_dismiss_conflict`: remember the dismissal.
	 */
	public function dismiss_notice(): void {
		check_ajax_referer( 'eorb_img_dismiss_conflict' );
		$conflict = self::conflict();
		if ( null !== $conflict && current_user_can( 'eorb_manage_settings' ) ) {
			update_user_meta( get_current_user_id(), self::DISMISSED_META, $conflict['at'] );
		}
		wp_send_json_success();
	}

	/**
	 * The activity logger, when there is one.
	 */
	private function logger(): ?ActivityLogger {
		try {
			if ( null !== $this->container && $this->container->has( ActivityLogger::class ) ) {
				return $this->container->get( ActivityLogger::class );
			}
		} catch ( Throwable $error ) {
			return null;
		}

		return null;
	}
}
