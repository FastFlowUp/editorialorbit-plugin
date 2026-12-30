<?php
/**
 * Always loaded: refuses Storage & CDN beside WP Offload Media, pauses it when that plugin
 * appears later, and stops it being switched off while files exist only in the bucket
 * (EO-STO-009, EO-STO-010, R16, R34c).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\OwnScreens;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A Core extension, so the checks run whether `storage` is on or off.
 */
final class StorageGuard implements ServiceProvider {

	public const MODULE = 'storage';

	/**
	 * Option that remembers a pause for WP Offload Media (for the activity entry and the resume).
	 */
	public const CONFLICT_OPTION = 'eorb_storage_conflict';

	/**
	 * WP Offload Media plugin files (Lite and Pro).
	 */
	private const PLUGINS = array(
		'amazon-s3-and-cloudfront/wordpress-s3.php',
		'amazon-s3-and-cloudfront-pro/amazon-s3-and-cloudfront-pro.php',
	);

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Keep the container.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;
		if ( ! $container->has( self::class ) ) {
			$container->instance( self::class, $this );
		}
	}

	/**
	 * Add the hooks.
	 */
	public function boot(): void {
		add_filter( 'eorb_module_enable_error', array( $this, 'enable_error' ), 10, 2 );
		add_filter( 'eorb_module_disable_error', array( $this, 'disable_error' ), 10, 3 );
		add_action( 'admin_init', array( $this, 'check_conflict' ) );
		add_action( 'activated_plugin', array( $this, 'check_conflict' ), 20 );
		add_action( 'deactivated_plugin', array( $this, 'check_conflict' ), 20 );
		add_action( 'admin_notices', array( $this, 'conflict_notice' ) );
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
	 * Whether WP Offload Media (Lite or Pro) is active.
	 */
	public function conflict_active(): bool {
		if ( defined( 'AS3CF_PLUGIN_FILE_PATH' ) || class_exists( 'Amazon_S3_And_CloudFront' ) ) {
			return true;
		}
		$active = (array) get_option( 'active_plugins', array() );
		foreach ( self::PLUGINS as $file ) {
			if ( in_array( $file, $active, true ) ) {
				return true;
			}
		}
		$network = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
		foreach ( self::PLUGINS as $file ) {
			if ( isset( $network[ $file ] ) ) {
				return true;
			}
		}

		/**
		 * Whether a plugin that offloads media is active (tests, other offloaders).
		 *
		 * @param bool $active Active.
		 */
		return (bool) apply_filters( 'eorb_storage_conflicting_plugin', false );
	}

	/**
	 * `eorb_module_enable_error`: `409 eorb_conflicting_plugin` (EO-STO-010).
	 *
	 * @param mixed  $error Earlier refusal.
	 * @param string $key   Module key.
	 * @return mixed
	 */
	public function enable_error( $error, $key ) {
		if ( self::MODULE !== $key || $error instanceof WP_Error || ! $this->conflict_active() ) {
			return $error;
		}

		return new WP_Error(
			'eorb_conflicting_plugin',
			__( 'WP Offload Media is active. Deactivate it before turning on Storage & CDN.', 'editorialorbit' ),
			array(
				'status' => 409,
				'plugin' => 'WP Offload Media',
			)
		);
	}

	/**
	 * `eorb_module_disable_error`: files only in the bucket stop the switch-off (R16). Only an
	 * explicit `storage:false` with `confirm` turns it off anyway; `copy_back_first` starts the
	 * copy-back and turns the module off when it finishes (EO-STO-009).
	 *
	 * @param mixed                $error   Earlier refusal.
	 * @param string               $key     Module key being turned off.
	 * @param array<string, mixed> $options `requested`, `confirm`, `copy_back_first`.
	 * @return mixed
	 */
	public function disable_error( $error, $key, $options = array() ) {
		if ( self::MODULE !== $key || $error instanceof WP_Error ) {
			return $error;
		}

		$count = ( new AssetMetaRepository() )->count_local_only();
		if ( 0 === $count ) {
			return $error;
		}

		$options   = is_array( $options ) ? $options : array(); // @phpstan-ignore ternary.elseUnreachable
		$requested = is_array( $options['requested'] ?? null ) ? $options['requested'] : array();
		$explicit  = array_key_exists( self::MODULE, $requested ) && false === $requested[ self::MODULE ];

		if ( $explicit && ! empty( $options['copy_back_first'] ) ) {
			$container = $this->container;
			$copy_back = 'EditorialOrbit\\Modules\\Storage\\Jobs\\CopyBackJob';
			if ( null !== $container && $container->has( $copy_back ) ) {
				$state = $container->get( $copy_back )->start( true );
				return new WP_Error(
					'eorb_copy_back_started',
					__( 'Copy back started. Storage & CDN turns off when every file is back on this server.', 'editorialorbit' ),
					array(
						'status'    => 202,
						'copy_back' => $state,
					)
				);
			}
		}

		if ( $explicit && ! empty( $options['confirm'] ) ) {
			return $error;
		}

		return new WP_Error(
			'eorb_storage_local_only',
			sprintf(
				/* translators: %s: number of files, e.g. 1,284. */
				_n( '%s file exists only in your bucket. Its URL will break.', '%s files exist only in your bucket. Their URLs will break.', $count, 'editorialorbit' ),
				number_format_i18n( $count )
			),
			array(
				'status' => 409,
				'count'  => $count,
			)
		);
	}

	/**
	 * Whether the `storage` switch is saved as on.
	 */
	public static function switched_on(): bool {
		$switches = get_option( ModuleLoader::OPTION, array() );

		return is_array( $switches ) && ! empty( $switches[ self::MODULE ] ) && 'false' !== $switches[ self::MODULE ];
	}

	/**
	 * `admin_init`, `activated_plugin`, `deactivated_plugin`: pause while WP Offload Media is
	 * active, resume when it's gone (EO-STO-010).
	 */
	public function check_conflict(): void {
		if ( ! self::switched_on() ) {
			return;
		}

		$was = (bool) get_option( self::CONFLICT_OPTION, false );
		$now = $this->conflict_active();
		if ( $was === $now ) {
			return;
		}

		update_option( self::CONFLICT_OPTION, $now, false );
		$activity = null !== $this->container && $this->container->has( ActivityLogger::class ) ? $this->container->get( ActivityLogger::class ) : null;
		$activity?->log( $now ? 'storage.paused_conflict' : 'storage.resumed', 'module', 0, array( 'meta' => array( 'plugin' => 'WP Offload Media' ) ) );

		/**
		 * Fires when WP Offload Media pauses or resumes Storage & CDN.
		 *
		 * @param bool $paused Whether it is now paused.
		 */
		do_action( 'eorb_storage_conflict_changed', $now );
	}

	/**
	 * `admin_notices`: explain the pause, on EditorialOrbit screens, Media and Plugins.
	 */
	public function conflict_notice(): void {
		if ( ! OwnScreens::current_or( 'upload', 'plugins' ) || ! self::switched_on() || ! current_user_can( 'eorb_manage_integrations' ) || ! $this->conflict_active() ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'Storage & CDN is paused because WP Offload Media is active. Files are not moved and media addresses are not changed until you deactivate WP Offload Media.', 'editorialorbit' )
		);
	}
}
