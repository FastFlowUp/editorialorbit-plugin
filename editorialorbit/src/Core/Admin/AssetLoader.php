<?php
/**
 * Registers the shared Orbit UI assets and enqueues each screen's bundle.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Every screen loads only its own entry (EO-CORE-006), on top of `editorialorbit-ui`.
 */
final class AssetLoader {

	public const UI_HANDLE     = 'editorialorbit-ui';
	public const SHIELD_HANDLE = 'editorialorbit-ui-shield';
	public const FONTS_HANDLE  = 'editorialorbit-fonts';
	public const CHROME_ENTRY  = 'screen-chrome';

	/**
	 * The roman Inter file preloaded on EditorialOrbit screens (tokens.md §3.1).
	 */
	private const PRELOAD_FONT = 'inter-latin-400-normal.woff2';

	/**
	 * Lazy chunks per script handle, for their translations (R253): the text domain, the
	 * plugin's languages folder and each chunk's path relative to the plugin folder.
	 *
	 * @var array<string, array{domain: string, dir: string, files: array<int, string>}>
	 */
	private static array $chunk_translations = array();

	/**
	 * Build the loader.
	 *
	 * @param string $build_dir Absolute path of the build folder, with a trailing slash.
	 * @param string $build_url URL of the build folder, with a trailing slash.
	 */
	public function __construct( private string $build_dir, private string $build_url ) {}

	/**
	 * Hook into wp-admin.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'register_shared' ), 5 );
	}

	/**
	 * Register the shared Orbit UI handles so any screen or other surface can depend on them.
	 */
	public function register_shared(): void {
		$this->register_fonts();
		$this->register_entry( 'orbit-ui', self::UI_HANDLE );
		$this->register_entry( 'orbit-ui-chart', self::UI_HANDLE . '-chart' );
		$this->register_entry( 'orbit-ui-dnd', self::UI_HANDLE . '-dnd' );
		$this->register_entry( 'orbit-ui-calendar', self::UI_HANDLE . '-calendar' );
		$this->register_entry( 'orbit-ui-board', self::UI_HANDLE . '-board' );
		$this->register_entry( 'orbit-ui-timeline', self::UI_HANDLE . '-timeline' );
		$this->register_entry( 'orbit-ui-editor', self::UI_HANDLE . '-editor' );
		$this->register_entry( 'orbit-ui-table', self::UI_HANDLE . '-table' );
		$this->register_entry( 'orbit-ui-date', self::UI_HANDLE . '-date' );
		$this->register_entry( 'orbit-ui-palette', self::UI_HANDLE . '-palette' );
		$this->register_entry( 'orbit-ui-filters', self::UI_HANDLE . '-filters' );
		$this->register_entry( 'orbit-ui-comments', self::UI_HANDLE . '-comments' );

		if ( wp_style_is( self::UI_HANDLE, 'registered' ) ) {
			wp_style_add_data( self::UI_HANDLE, 'rtl', 'replace' );
		}

		// Unlayered shield: loads after core's forms.css so wp-admin rules can't reach inside .eo-root.
		if ( is_readable( $this->build_dir . 'orbit-shield.css' ) ) {
			wp_register_style( self::SHIELD_HANDLE, $this->build_url . 'orbit-shield.css', array( 'forms', 'common' ), $this->version_of( 'orbit-ui' ) );
		}
	}

	/**
	 * Enqueue a screen's script and style, with Orbit UI's styles and the shield.
	 *
	 * @param Screen $screen Screen being loaded.
	 */
	public function enqueue_screen( Screen $screen ): void {
		$this->register_shared();

		$handle = 'editorialorbit-' . $screen->entry;

		if ( $this->register_entry( $screen->entry, $handle, array( self::UI_HANDLE ) ) ) {
			wp_enqueue_script( $handle );
			wp_enqueue_style( $handle );
			$this->enqueue_chunk_styles( $handle );
		}

		wp_enqueue_style( self::UI_HANDLE );
		wp_enqueue_style( self::SHIELD_HANDLE );
		$this->enqueue_chrome();

		if ( false === has_action( 'admin_head', array( $this, 'preload_fonts' ) ) ) {
			add_action( 'admin_head', array( $this, 'preload_fonts' ), 1 );
		}
	}

	/**
	 * The frame around our screens inside wp-admin (R855): page padding, the Help button and
	 * the footer. A stylesheet-only entry; its script is never enqueued.
	 */
	private function enqueue_chrome(): void {
		$handle = 'editorialorbit-' . self::CHROME_ENTRY;

		if ( ! wp_style_is( $handle, 'registered' ) && is_readable( $this->build_dir . self::CHROME_ENTRY . '.css' ) ) {
			wp_register_style( $handle, $this->build_url . self::CHROME_ENTRY . '.css', array(), EORB_VERSION );
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}

		wp_enqueue_style( $handle );
	}

	/**
	 * Enqueue an extra entry on top of the screen's, such as the "+ New" button in the admin
	 * bar (`new-button`). Its handle is `editorialorbit-<entry>`.
	 *
	 * @param string $entry Entry name (a folder in assets/src).
	 * @return bool Whether the entry was built and enqueued.
	 */
	public function enqueue_entry( string $entry ): bool {
		$this->register_shared();

		$handle = 'editorialorbit-' . $entry;
		if ( ! $this->register_entry( $entry, $handle, array( self::UI_HANDLE ) ) ) {
			return false;
		}

		wp_enqueue_script( $handle );
		wp_enqueue_style( $handle );
		$this->enqueue_chunk_styles( $handle );
		wp_enqueue_style( self::UI_HANDLE );
		wp_enqueue_style( self::SHIELD_HANDLE );

		return true;
	}

	/**
	 * Register the bundled Inter and JetBrains Mono (R27): no font CDN, only on our screens,
	 * because the Orbit UI style depends on this handle.
	 */
	private function register_fonts(): void {
		if ( wp_style_is( self::FONTS_HANDLE, 'registered' ) || ! is_readable( $this->fonts_dir() . 'fonts.css' ) ) {
			return;
		}

		wp_register_style( self::FONTS_HANDLE, $this->fonts_url() . 'fonts.css', array(), EORB_VERSION );
	}

	/**
	 * `admin_head`: preload the roman Inter file so text doesn't swap fonts after paint.
	 */
	public function preload_fonts(): void {
		if ( ! wp_style_is( self::FONTS_HANDLE, 'enqueued' ) && ! wp_style_is( self::FONTS_HANDLE, 'done' ) && ! wp_style_is( self::UI_HANDLE, 'enqueued' ) ) {
			return;
		}

		printf(
			'<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin>' . "\n",
			esc_url( $this->fonts_url() . self::PRELOAD_FONT )
		);
	}

	/**
	 * The fonts folder (assets/fonts/, next to the build folder's parent).
	 */
	private function fonts_dir(): string {
		return dirname( $this->build_dir ) . '/assets/fonts/';
	}

	/**
	 * The fonts folder URL.
	 */
	private function fonts_url(): string {
		return dirname( $this->build_url ) . '/assets/fonts/';
	}

	/**
	 * WordPress doesn't enqueue a script dependency's stylesheet, so enqueue the
	 * styles of the Orbit UI chunks (chart, dnd, calendar, board, timeline, editor, table, date,
	 * palette, filters, comments) a screen
	 * script depends on.
	 *
	 * @param string $handle Screen script handle.
	 */
	private function enqueue_chunk_styles( string $handle ): void {
		$script = wp_scripts()->query( $handle, 'registered' );

		if ( ! $script instanceof \_WP_Dependency ) {
			return;
		}

		foreach ( $script->deps as $dep ) {
			if ( is_string( $dep ) && 0 === strpos( $dep, self::UI_HANDLE . '-' ) && wp_style_is( $dep, 'registered' ) ) {
				wp_enqueue_style( $dep );
			}
		}
	}

	/**
	 * The content-hash version of a built entry.
	 *
	 * @param string $entry Entry name.
	 */
	private function version_of( string $entry ): string {
		$asset_file = $this->build_dir . $entry . '.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array();

		return is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION;
	}

	/**
	 * Register a built entry from `build/<entry>.js` and its `.asset.php`.
	 *
	 * @param string             $entry Entry name.
	 * @param string             $handle Script and style handle.
	 * @param array<int, string> $extra_deps Extra script dependencies.
	 * @return bool Whether the entry was built.
	 */
	private function register_entry( string $entry, string $handle, array $extra_deps = array() ): bool {
		$asset_file = $this->build_dir . $entry . '.asset.php';

		if ( ! is_readable( $asset_file ) ) {
			return false;
		}

		$asset = require $asset_file;
		$deps  = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver   = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION;
		$deps  = array_values( array_unique( array_merge( $deps, $extra_deps ) ) );

		wp_register_script(
			$handle,
			$this->build_url . $entry . '.js',
			array_diff( $deps, array( $handle ) ),
			$ver,
			array( 'in_footer' => true )
		);
		wp_set_script_translations( $handle, 'editorialorbit', EORB_PATH . 'languages' );
		self::translate_chunks( $handle, is_array( $asset ) ? $asset : array(), 'editorialorbit', EORB_PATH . 'languages' );

		if ( is_readable( $this->build_dir . $entry . '.css' ) ) {
			// Screen styles come after orbit-ui.css: its `@layer` statement must be seen
			// first, or a screen's `@layer eo.patterns` would sort below eo.base.
			if ( self::UI_HANDLE === $handle ) {
				$style_deps = wp_style_is( self::FONTS_HANDLE, 'registered' ) ? array( self::FONTS_HANDLE ) : array();
			} else {
				$style_deps = wp_style_is( self::UI_HANDLE, 'registered' ) ? array( self::UI_HANDLE ) : array();
			}
			wp_register_style( $handle, $this->build_url . $entry . '.css', $style_deps, $ver );
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}

		return true;
	}

	/**
	 * Translate the lazy chunks an entry loads on demand (R253).
	 *
	 * WordPress loads one translation file per script file, so the strings in a tab, panel
	 * or dialog that loads later as its own chunk (task-details.js…) would stay in English.
	 * The build lists those chunks in `<entry>.asset.php` under `chunks`; their translation
	 * JSON is merged into the entry's when WordPress prints it. Call this after
	 * `wp_set_script_translations()`. A module uses it for its own entries.
	 *
	 * @param string               $handle        Entry script handle.
	 * @param array<string, mixed> $asset         The entry's `.asset.php` array.
	 * @param string               $domain        Text domain.
	 * @param string               $languages_dir The plugin's languages folder.
	 */
	public static function translate_chunks( string $handle, array $asset, string $domain, string $languages_dir ): void {
		$chunks = isset( $asset['chunks'] ) && is_array( $asset['chunks'] ) ? array_filter( $asset['chunks'], 'is_string' ) : array();

		if ( array() === $chunks ) {
			unset( self::$chunk_translations[ $handle ] );
			return;
		}

		self::$chunk_translations[ $handle ] = array(
			'domain' => $domain,
			'dir'    => untrailingslashit( $languages_dir ),
			'files'  => array_values(
				array_map(
					static fn( string $file ): string => 'build/' . ltrim( $file, '/' ),
					$chunks
				)
			),
		);

		if ( false === has_filter( 'load_script_translations', array( self::class, 'merge_chunk_translations' ) ) ) {
			add_filter( 'load_script_translations', array( self::class, 'merge_chunk_translations' ), 10, 4 );
			add_filter( 'pre_load_script_translations', array( self::class, 'chunk_translations_only' ), 10, 4 );
		}
	}

	/**
	 * `load_script_translations`: add the entry's lazy chunks' strings to its translations.
	 *
	 * @param string|false|mixed $translations JSON translations of the entry script.
	 * @param string|false|mixed $file         Translation file loaded.
	 * @param string|mixed       $handle       Script handle.
	 * @param string|mixed       $domain       Text domain.
	 * @return string|false|mixed JSON translations.
	 */
	public static function merge_chunk_translations( $translations, $file, $handle, $domain ) {
		unset( $file );

		if ( ! is_string( $translations ) || ! is_string( $handle ) || ! is_string( $domain ) ) {
			return $translations;
		}

		$chunks = self::chunk_locale_data( $handle, $domain );
		if ( array() === $chunks ) {
			return $translations;
		}

		$entry = json_decode( $translations, true );
		if ( ! is_array( $entry ) ) {
			return $translations;
		}

		return self::merge_locale_data( $entry, $chunks ) ?? $translations;
	}

	/**
	 * `pre_load_script_translations`: when the entry has no translation file of its own
	 * (WordPress's last try passes `false`), still load its lazy chunks' strings.
	 *
	 * @param string|false|null|mixed $translations Translations, or null to let WordPress load them.
	 * @param string|false|mixed      $file         Translation file WordPress is about to try.
	 * @param string|mixed            $handle       Script handle.
	 * @param string|mixed            $domain       Text domain.
	 * @return string|false|null|mixed JSON translations, or null.
	 */
	public static function chunk_translations_only( $translations, $file, $handle, $domain ) {
		if ( null !== $translations || false !== $file || ! is_string( $handle ) || ! is_string( $domain ) ) {
			return $translations;
		}

		$chunks = self::chunk_locale_data( $handle, $domain );
		if ( array() === $chunks ) {
			return null;
		}

		$first = array_shift( $chunks );

		return self::merge_locale_data( $first, $chunks );
	}

	/**
	 * The decoded translation files of a handle's lazy chunks, for the current locale. Looks
	 * in the plugin's languages folder first, then in wp-content/languages/plugins (language
	 * packs), the same names WordPress uses: `<domain>-<locale>-<md5 of build/chunk.js>.json`.
	 *
	 * @param string $handle Script handle.
	 * @param string $domain Text domain.
	 * @return array<int, array<string, mixed>> Decoded JSON files.
	 */
	private static function chunk_locale_data( string $handle, string $domain ): array {
		$chunks = self::$chunk_translations[ $handle ] ?? null;
		if ( null === $chunks || $chunks['domain'] !== $domain ) {
			return array();
		}

		$locale = determine_locale();
		$dirs   = array( $chunks['dir'], WP_LANG_DIR . '/plugins' );
		$found  = array();

		foreach ( $chunks['files'] as $relative ) {
			$name = $domain . '-' . $locale . '-' . md5( $relative ) . '.json';
			foreach ( $dirs as $dir ) {
				if ( ! is_readable( $dir . '/' . $name ) ) {
					continue;
				}
				$data = wp_json_file_decode( $dir . '/' . $name, array( 'associative' => true ) );
				if ( is_array( $data ) ) {
					$found[] = $data;
					break;
				}
			}
		}

		return $found;
	}

	/**
	 * Merge the messages of several Jed translation files into the first one. Strings the
	 * first already has win.
	 *
	 * @param array<string, mixed>             $base   Decoded JSON the others merge into.
	 * @param array<int, array<string, mixed>> $others Decoded JSON files.
	 * @return string|null JSON, or null when the base can't be encoded.
	 */
	private static function merge_locale_data( array $base, array $others ): ?string {
		$key      = isset( $base['domain'] ) && is_string( $base['domain'] ) ? $base['domain'] : 'messages';
		$messages = isset( $base['locale_data'][ $key ] ) && is_array( $base['locale_data'][ $key ] ) ? $base['locale_data'][ $key ] : array();

		foreach ( $others as $other ) {
			$other_key = isset( $other['domain'] ) && is_string( $other['domain'] ) ? $other['domain'] : 'messages';
			if ( isset( $other['locale_data'][ $other_key ] ) && is_array( $other['locale_data'][ $other_key ] ) ) {
				$messages += $other['locale_data'][ $other_key ];
			}
		}

		if ( ! isset( $base['locale_data'] ) || ! is_array( $base['locale_data'] ) ) {
			$base['locale_data'] = array();
		}
		$base['locale_data'][ $key ] = $messages;

		$json = wp_json_encode( $base );

		return false === $json ? null : $json;
	}
}
