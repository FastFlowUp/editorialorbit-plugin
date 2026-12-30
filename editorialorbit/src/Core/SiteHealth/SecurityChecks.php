<?php
/**
 * Site Health security checks (EO-SEC-008, security-assurance.md §7) and the headers
 * EditorialOrbit sends on its own admin pages.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\SiteHealth;

defined( 'ABSPATH' ) || exit;

/**
 * Direct tests read constants and settings; the two loopback tests (headers on the front page,
 * export and import folders) run asynchronously and share one 12-hour cache (`eorb_sec_health`),
 * which "Check again" on Site Health clears. Nothing here touches the front end.
 */
final class SecurityChecks {

	public const CACHE = 'eorb_sec_health';
	public const TTL   = 12 * HOUR_IN_SECONDS;

	/**
	 * Options that may hold `eo1:` secrets.
	 */
	private const SECRET_OPTIONS = array( 'eorb_settings_sites', 'eorb_settings_auth', 'eorb_settings_ai', 'eorb_settings_storage', 'eorb_settings_analytics', 'eorb_settings_cloud', 'eorb_settings_notifications' );

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_filter( 'site_status_tests', array( self::class, 'tests' ), 20 );
		add_action( 'wp_ajax_health-check-eo-sec-headers', array( self::class, 'ajax_headers' ) );
		add_action( 'wp_ajax_health-check-eo-sec-protected-dirs', array( self::class, 'ajax_protected_dirs' ) );
		add_action( 'admin_init', array( self::class, 'send_admin_headers' ), 1 );
		add_action( 'load-site-health.php', array( self::class, 'maybe_clear_cache' ) );
	}

	/**
	 * `site_status_tests`.
	 *
	 * @param mixed $tests Tests.
	 * @return array<string, mixed>
	 */
	public static function tests( $tests ): array {
		$tests           = is_array( $tests ) ? $tests : array();
		$tests['direct'] = (array) ( $tests['direct'] ?? array() );
		$tests['async']  = (array) ( $tests['async'] ?? array() );

		$ours = array(
			'direct' => array(
				'eorb_sec_https_admin'    => array(
					'label' => __( 'Admin pages use HTTPS', 'editorialorbit' ),
					'test'  => array( self::class, 'https_admin' ),
				),
				'eorb_sec_file_edit'      => array(
					'label' => __( 'Plugin and theme files can\'t be edited from wp-admin', 'editorialorbit' ),
					'test'  => array( self::class, 'file_edit' ),
				),
				'eorb_sec_debug_display'  => array(
					'label' => __( 'Error messages are hidden from visitors', 'editorialorbit' ),
					'test'  => array( self::class, 'debug_display' ),
				),
				'eorb_sec_encryption_key' => array(
					'label' => __( 'Saved keys have their own encryption key', 'editorialorbit' ),
					'test'  => array( self::class, 'encryption_key' ),
				),
			),
			'async'  => array(
				'eorb_sec_headers'        => array(
					'label'    => __( 'Security headers', 'editorialorbit' ),
					'test'     => 'eo-sec-headers',
					'has_rest' => false,
				),
				'eorb_sec_protected_dirs' => array(
					'label'    => __( 'Export and import files are protected', 'editorialorbit' ),
					'test'     => 'eo-sec-protected-dirs',
					'has_rest' => false,
				),
			),
		);

		/**
		 * Filters EditorialOrbit's Site Health security tests (`direct` and `async`).
		 *
		 * @param array{direct: array<string, mixed>, async: array<string, mixed>} $ours Tests.
		 */
		$filtered = apply_filters( 'eorb_security_health_tests', $ours );
		if ( is_array( $filtered ) ) {
			$tests['direct'] = array_merge( $tests['direct'], (array) $filtered['direct'] );
			$tests['async']  = array_merge( $tests['async'], (array) $filtered['async'] );
		}

		return $tests;
	}

	/**
	 * A Site Health result.
	 *
	 * @param string $test        Test ID.
	 * @param string $status      `good`, `recommended` or `critical`.
	 * @param string $label       Label.
	 * @param string $description Plain description (no HTML).
	 * @param string $fix         How to fix it ('' when it passes).
	 * @return array<string, mixed>
	 */
	public static function result( string $test, string $status, string $label, string $description, string $fix = '' ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'editorialorbit' ),
				'color' => 'good' === $status ? 'blue' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => '<p>' . esc_html( $description ) . '</p>' . ( '' !== $fix ? '<p>' . esc_html( $fix ) . '</p>' : '' ),
			'actions'     => '',
			'test'        => $test,
		);
	}

	/**
	 * `eorb_sec_https_admin`.
	 *
	 * @return array<string, mixed>
	 */
	public static function https_admin(): array {
		$ok = is_ssl() || ( defined( 'FORCE_SSL_ADMIN' ) && FORCE_SSL_ADMIN );
		if ( $ok ) {
			return self::result( 'eorb_sec_https_admin', 'good', __( 'Your admin pages are served over HTTPS', 'editorialorbit' ), __( 'Passwords and sign-in cookies travel encrypted.', 'editorialorbit' ) );
		}

		return self::result(
			'eorb_sec_https_admin',
			'critical',
			__( 'Your admin pages aren\'t served over HTTPS', 'editorialorbit' ),
			__( 'Passwords and sign-in cookies can be read by anyone on the same network.', 'editorialorbit' ),
			__( 'Ask your host for an HTTPS certificate, then add define( \'FORCE_SSL_ADMIN\', true ); to wp-config.php.', 'editorialorbit' )
		);
	}

	/**
	 * `eorb_sec_file_edit`.
	 *
	 * @return array<string, mixed>
	 */
	public static function file_edit(): array {
		if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
			return self::result( 'eorb_sec_file_edit', 'good', __( 'Plugin and theme files can\'t be edited from wp-admin', 'editorialorbit' ), __( 'Someone who gets into an admin account can\'t change your site\'s code from the browser.', 'editorialorbit' ) );
		}

		return self::result(
			'eorb_sec_file_edit',
			'recommended',
			__( 'Plugin and theme files can be edited from wp-admin', 'editorialorbit' ),
			__( 'Someone who gets into an admin account could change your site\'s code from the browser.', 'editorialorbit' ),
			__( 'Add define( \'DISALLOW_FILE_EDIT\', true ); to wp-config.php.', 'editorialorbit' )
		);
	}

	/**
	 * `eorb_sec_debug_display`.
	 *
	 * @return array<string, mixed>
	 */
	public static function debug_display(): array {
		$shown = defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY );
		if ( ! $shown || 'production' !== wp_get_environment_type() ) {
			return self::result( 'eorb_sec_debug_display', 'good', __( 'Error messages are hidden from visitors', 'editorialorbit' ), __( 'PHP errors don\'t show file paths to visitors.', 'editorialorbit' ) );
		}

		return self::result(
			'eorb_sec_debug_display',
			'recommended',
			__( 'Error messages are shown to visitors', 'editorialorbit' ),
			__( 'PHP errors on a live site show file paths and other details to anyone.', 'editorialorbit' ),
			__( 'Add define( \'WP_DEBUG_DISPLAY\', false ); to wp-config.php.', 'editorialorbit' )
		);
	}

	/**
	 * Whether any EditorialOrbit secret (`eo1:`) is saved.
	 */
	public static function has_secrets(): bool {
		foreach ( self::SECRET_OPTIONS as $option ) {
			$value = get_option( $option, null );
			if ( null !== $value && str_contains( (string) wp_json_encode( $value ), 'eo1:' ) ) {
				return true;
			}
		}

		/**
		 * Filters whether EditorialOrbit has secrets saved (modules with their own tables say so).
		 *
		 * @param bool $has Whether secrets are saved.
		 */
		return (bool) apply_filters( 'eorb_security_has_secrets', false );
	}

	/**
	 * `eorb_sec_encryption_key` (only meaningful when a secret is saved).
	 *
	 * @return array<string, mixed>
	 */
	public static function encryption_key(): array {
		$defined = defined( 'EORB_ENCRYPTION_KEY' ) && '' !== (string) constant( 'EORB_ENCRYPTION_KEY' );
		if ( $defined || ! self::has_secrets() ) {
			return self::result( 'eorb_sec_encryption_key', 'good', __( 'Saved keys have their own encryption key', 'editorialorbit' ), __( 'Keys you saved in EditorialOrbit stay readable if your host changes the WordPress security keys.', 'editorialorbit' ) );
		}

		return self::result(
			'eorb_sec_encryption_key',
			'recommended',
			__( 'Saved keys depend on security keys that your host may change', 'editorialorbit' ),
			__( 'If the WordPress security keys change, EditorialOrbit can\'t read the keys you saved and you\'ll have to enter them again.', 'editorialorbit' ),
			__( 'Add define( \'EORB_ENCRYPTION_KEY\', \'…\' ); to wp-config.php with 32 random bytes in base64 (wp eval "echo base64_encode( random_bytes( 32 ) );").', 'editorialorbit' )
		);
	}

	/**
	 * The cached loopback results, or null.
	 *
	 * @param string $key `headers` or `dirs`.
	 * @return array<string, mixed>|null
	 */
	private static function cached( string $key ): ?array {
		$cache = get_transient( self::CACHE );

		return is_array( $cache ) && isset( $cache[ $key ] ) && is_array( $cache[ $key ] ) ? $cache[ $key ] : null;
	}

	/**
	 * Store a loopback result.
	 *
	 * @param string               $key    Key.
	 * @param array<string, mixed> $result Result.
	 */
	private static function cache( string $key, array $result ): void {
		$cache         = get_transient( self::CACHE );
		$cache         = is_array( $cache ) ? $cache : array();
		$cache[ $key ] = $result;
		set_transient( self::CACHE, $cache, self::TTL );
	}

	/**
	 * Missing front-page headers from a response's headers.
	 *
	 * @param array<string, string> $headers Lower-case name => value.
	 * @param bool                  $https   Whether the site is on HTTPS.
	 * @return array<string, string> Header => suggested value.
	 */
	public static function missing_headers( array $headers, bool $https ): array {
		$missing = array();
		if ( 'nosniff' !== strtolower( trim( $headers['x-content-type-options'] ?? '' ) ) ) {
			$missing['X-Content-Type-Options'] = 'nosniff';
		}
		if ( '' === trim( $headers['referrer-policy'] ?? '' ) ) {
			$missing['Referrer-Policy'] = 'strict-origin-when-cross-origin';
		}
		$frame = '' !== trim( $headers['x-frame-options'] ?? '' ) || str_contains( strtolower( $headers['content-security-policy'] ?? '' ), 'frame-ancestors' );
		if ( ! $frame ) {
			$missing['X-Frame-Options'] = 'SAMEORIGIN';
		}
		if ( $https ) {
			$hsts = 0;
			if ( 1 === preg_match( '/max-age=(\d+)/i', $headers['strict-transport-security'] ?? '', $m ) ) {
				$hsts = (int) $m[1];
			}
			if ( $hsts < 15552000 ) {
				$missing['Strict-Transport-Security'] = 'max-age=31536000';
			}
		}

		return $missing;
	}

	/**
	 * `eorb_sec_headers`: one loopback GET of the front page, cached.
	 *
	 * @return array<string, mixed>
	 */
	public static function headers_result(): array {
		$cached = self::cached( 'headers' );
		if ( null !== $cached ) {
			return $cached;
		}
		$response = wp_remote_get(
			home_url( '/' ),
			array(
				'timeout'     => 10,
				'redirection' => 3,
				'sslverify'   => false,
			)
		);
		if ( is_wp_error( $response ) ) {
			$result = self::result( 'eorb_sec_headers', 'recommended', __( 'We couldn\'t check your site\'s security headers', 'editorialorbit' ), __( 'Your site didn\'t answer a request from itself.', 'editorialorbit' ), __( 'Ask your host to allow loopback requests, then check again.', 'editorialorbit' ) );
			self::cache( 'headers', $result );
			return $result;
		}
		$headers = array();
		foreach ( (array) wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}
		$missing = self::missing_headers( $headers, str_starts_with( home_url( '/' ), 'https://' ) );
		if ( array() === $missing ) {
			$result = self::result( 'eorb_sec_headers', 'good', __( 'Your site sends the recommended security headers', 'editorialorbit' ), __( 'Browsers are told not to guess file types, not to frame your pages elsewhere and how much to share when people follow links.', 'editorialorbit' ) );
		} else {
			$lines = array();
			foreach ( $missing as $name => $value ) {
				$lines[] = $name . ': ' . $value;
			}
			$result = self::result(
				'eorb_sec_headers',
				'recommended',
				__( 'Your site is missing some security headers', 'editorialorbit' ),
				/* translators: %s: list of headers with suggested values. */
				sprintf( __( 'Add these headers in your server or host settings: %s.', 'editorialorbit' ), implode( '; ', $lines ) ),
				__( 'Your host can add them for you; EditorialOrbit doesn\'t change your site\'s pages.', 'editorialorbit' )
			);
		}
		self::cache( 'headers', $result );

		return $result;
	}

	/**
	 * `eorb_sec_protected_dirs`: anonymous HEAD requests to the export and import folders.
	 *
	 * @return array<string, mixed>
	 */
	public static function protected_dirs_result(): array {
		$cached = self::cached( 'dirs' );
		if ( null !== $cached ) {
			return $cached;
		}
		$uploads = wp_upload_dir( null, false );
		$open    = array();
		foreach ( array( 'exports', 'imports', 'post-imports', 'tmp' ) as $folder ) {
			$dir = trailingslashit( (string) $uploads['basedir'] ) . 'editorialorbit/' . $folder . '/';
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$probe = null;
			foreach ( (array) glob( $dir . '*' ) as $file ) {
				if ( is_string( $file ) && is_file( $file ) && '.htaccess' !== basename( $file ) && 'index.php' !== basename( $file ) && 'index.html' !== basename( $file ) ) {
					$probe = basename( $file );
					break;
				}
			}
			$url      = trailingslashit( (string) $uploads['baseurl'] ) . 'editorialorbit/' . $folder . '/' . ( null === $probe ? '' : rawurlencode( $probe ) );
			$response = wp_remote_head(
				$url,
				array(
					'timeout'   => 10,
					'sslverify' => false,
				)
			);
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( 200 === $code ) {
				$open[] = 'uploads/editorialorbit/' . $folder . '/';
			}
		}
		if ( array() === $open ) {
			$result = self::result( 'eorb_sec_protected_dirs', 'good', __( 'Export and import files are protected', 'editorialorbit' ), __( 'Nobody can download them without signing in.', 'editorialorbit' ) );
		} else {
			$result = self::result(
				'eorb_sec_protected_dirs',
				'critical',
				__( 'Export and import files can be downloaded directly', 'editorialorbit' ),
				/* translators: %s: folders. */
				sprintf( __( 'Anyone with the address can download files from %s.', 'editorialorbit' ), implode( ', ', $open ) ),
				__( 'Ask your host to deny web access to these folders (on nginx: location ~ /uploads/editorialorbit/ { deny all; }).', 'editorialorbit' )
			);
		}
		self::cache( 'dirs', $result );

		return $result;
	}

	/**
	 * `wp_ajax_health-check-eo-sec-headers`.
	 */
	public static function ajax_headers(): void {
		check_ajax_referer( 'health-check-site-status' );
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error();
		}
		wp_send_json_success( self::headers_result() );
	}

	/**
	 * `wp_ajax_health-check-eo-sec-protected-dirs`.
	 */
	public static function ajax_protected_dirs(): void {
		check_ajax_referer( 'health-check-site-status' );
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error();
		}
		wp_send_json_success( self::protected_dirs_result() );
	}

	/**
	 * Site Health opened fresh (not the Info tab): results older than this visit are cleared
	 * when "Check again" (`?eorb_sec_recheck=1`) is used.
	 */
	public static function maybe_clear_cache(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- clears a cache only.
		if ( isset( $_GET['eorb_sec_recheck'] ) && current_user_can( 'view_site_health_checks' ) ) {
			delete_transient( self::CACHE );
		}
	}

	/**
	 * The headers for an EditorialOrbit admin page (`page=eorb-*`).
	 *
	 * @return array<string, string>
	 */
	public static function admin_headers(): array {
		return array(
			'X-Frame-Options'        => 'SAMEORIGIN',
			'X-Content-Type-Options' => 'nosniff',
			'Referrer-Policy'        => 'strict-origin-when-cross-origin',
		);
	}

	/**
	 * Whether this request is an EditorialOrbit admin page.
	 */
	public static function is_our_admin_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return is_admin() && str_starts_with( $page, 'eorb-' );
	}

	/**
	 * `admin_init`: send the headers on our own pages.
	 */
	public static function send_admin_headers(): void {
		if ( ! self::is_our_admin_page() || headers_sent() || wp_doing_ajax() ) {
			return;
		}
		foreach ( self::admin_headers() as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}
}
