<?php
/**
 * Loads the sign-in page look: the design tokens, `login.css` and the small `login.js`
 * (auth.md §2, EO-AUTH-001).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Login;

use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;

defined( 'ABSPATH' ) || exit;

/**
 * No React on wp-login.php: one stylesheet built from `assets/src/login/` on top of the
 * generated token variables (`build/orbit-tokens.css`), and about 4 KB of script for Show
 * password, empty-field messages, Copy and the loading state. Skipped when another plugin
 * styles the login page.
 */
final class LoginStyles {

	/**
	 * Script and style handle of the sign-in page.
	 */
	public const HANDLE = 'editorialorbit-login';

	/**
	 * Style handle of the generated token variables.
	 */
	public const TOKENS_HANDLE = 'editorialorbit-tokens';

	/**
	 * Entry name in `build/`.
	 */
	public const ENTRY = 'login';

	/**
	 * Conflict detection.
	 *
	 * @var ConflictDetector
	 */
	private ConflictDetector $conflicts;

	/**
	 * Absolute path of the build folder, with a trailing slash.
	 *
	 * @var string
	 */
	private string $build_dir;

	/**
	 * URL of the build folder, with a trailing slash.
	 *
	 * @var string
	 */
	private string $build_url;

	/**
	 * Build the loader.
	 *
	 * @param ConflictDetector $conflicts Conflict detection.
	 * @param string           $build_dir Absolute path of the build folder, with a trailing slash.
	 * @param string           $build_url URL of the build folder, with a trailing slash.
	 */
	public function __construct( ConflictDetector $conflicts, string $build_dir, string $build_url ) {
		$this->conflicts = $conflicts;
		$this->build_dir = $build_dir;
		$this->build_url = $build_url;
	}

	/**
	 * Hook wp-login.php.
	 */
	public function register(): void {
		add_action( 'login_enqueue_scripts', array( $this, 'enqueue' ), 10 );
	}

	/**
	 * Enqueue the tokens, the stylesheet and the script.
	 */
	public function enqueue(): void {
		if ( $this->conflicts->styles_login() ) {
			return;
		}

		$asset = $this->asset();
		if ( null === $asset ) {
			return;
		}

		$style_deps = array( 'login' );
		if ( is_readable( $this->build_dir . 'orbit-tokens.css' ) ) {
			if ( ! wp_style_is( self::TOKENS_HANDLE, 'registered' ) ) {
				wp_register_style( self::TOKENS_HANDLE, $this->build_url . 'orbit-tokens.css', array(), $asset['version'] );
			}
			$style_deps[] = self::TOKENS_HANDLE;
		}

		if ( is_readable( $this->build_dir . self::ENTRY . '.css' ) ) {
			wp_enqueue_style( self::HANDLE, $this->build_url . self::ENTRY . '.css', $style_deps, $asset['version'] );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}

		if ( is_readable( $this->build_dir . self::ENTRY . '.js' ) ) {
			wp_enqueue_script(
				self::HANDLE,
				$this->build_url . self::ENTRY . '.js',
				$asset['dependencies'],
				$asset['version'],
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);

			wp_localize_script( self::HANDLE, 'eorbLogin', self::strings() );
		}
	}

	/**
	 * The words login.js shows.
	 *
	 * @return array<string, string>
	 */
	public static function strings(): array {
		return array(
			'show'          => __( 'Show', 'editorialorbit' ),
			'hide'          => __( 'Hide', 'editorialorbit' ),
			'showPassword'  => __( 'Show password', 'editorialorbit' ),
			'emptyUser'     => __( 'Enter your email or username', 'editorialorbit' ),
			'emptyPassword' => __( 'Enter your password', 'editorialorbit' ),
			'signingIn'     => __( 'Signing in…', 'editorialorbit' ),
			'copy'          => __( 'Copy', 'editorialorbit' ),
			'copied'        => __( 'Copied', 'editorialorbit' ),
			'weak'          => __( 'Weak', 'editorialorbit' ),
			'fair'          => __( 'Fair', 'editorialorbit' ),
			'strong'        => __( 'Strong', 'editorialorbit' ),
			'veryStrong'    => __( 'Very strong', 'editorialorbit' ),
			/* translators: %s: Weak, Fair, Strong or Very strong. */
			'strength'      => __( 'Password strength: %s', 'editorialorbit' ),
			'tooWeak'       => __( 'Choose a stronger password. Try a few unrelated words.', 'editorialorbit' ),
			'emptyNew'      => __( 'Choose a password', 'editorialorbit' ),
			'saving'        => __( 'Saving…', 'editorialorbit' ),
		);
	}

	/**
	 * The entry's `.asset.php` (dependencies and version), or null when the entry isn't built.
	 *
	 * @return array{dependencies: list<string>, version: string}|null
	 */
	private function asset(): ?array {
		$file = $this->build_dir . self::ENTRY . '.asset.php';
		if ( ! is_readable( $file ) ) {
			return null;
		}

		$asset = require $file;
		if ( ! is_array( $asset ) ) {
			return null;
		}

		$deps = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? array_values( array_filter( $asset['dependencies'], 'is_string' ) ) : array();

		return array(
			'dependencies' => $deps,
			'version'      => isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : (string) EORB_VERSION,
		);
	}
}
