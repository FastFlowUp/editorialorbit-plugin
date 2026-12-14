<?php
/**
 * The shortcodes and blocks the active theme and plugins register, for the Write tab
 * (M9-T02, EO-WF-047, EO-WF-048).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor\Elements;

use EditorialOrbit\Core\Articles\ArticlesFrontEnd;
use Closure;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use WP_Block_Type;
use WP_Block_Type_Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Shortcodes come from `$shortcode_tags`; each one's source (the active theme, a plugin,
 * WordPress) is found by reflecting its callback to the file that defines it (R896). Blocks
 * come from the block type registry; a block's source is its render callback's file, else the
 * file of one of its scripts or styles, else a plugin whose folder is the block's namespace.
 *
 * Shortcodes the editor shows another way (`caption`, `wp_caption`, `embed`) are left out of
 * the list, and so are shortcodes that run PHP code (`DENIED`): they stay in the content as
 * they are, but can't be inserted or previewed. `eorb_editor_shortcodes` filters the list.
 *
 * @phpstan-type Source array{type: string, slug: string, name: string}
 * @phpstan-type ShortcodeItem array{tag: string, label: string, source: Source}
 * @phpstan-type BlockItem array{name: string, title: string, source: Source, dynamic: bool}
 */
class ElementCatalog {

	/**
	 * The source type of WordPress itself (a machine name, lower case).
	 */
	public const CORE = 'wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit -- a machine name, not prose.

	/**
	 * Shortcodes the editor shows as its own nodes (image captions, embeds).
	 *
	 * @var list<string>
	 */
	public const HIDDEN = array( 'caption', 'wp_caption', 'embed' );

	/**
	 * Shortcodes that run PHP code or print raw code: never offered or previewed.
	 *
	 * @var list<string>
	 */
	public const DENIED = array( 'php', 'insert_php', 'exec', 'exec_php', 'eval', 'phpcode', 'php_everywhere', 'allow_php', 'xyz-ips', 'xyz-ihs', 'raw' );

	/**
	 * Names of WordPress's own shortcodes.
	 *
	 * @var array<string, string>
	 */
	private const CORE_LABELS = array(
		'audio'    => 'Audio',
		'gallery'  => 'Gallery',
		'playlist' => 'Playlist',
		'video'    => 'Video',
	);

	/**
	 * Installed plugins (`get_plugins()`), read once.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $plugins = null;

	/**
	 * The registered shortcodes that can be inserted, theme first, then plugins by name, then
	 * WordPress; by label within each.
	 *
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<ShortcodeItem>
	 */
	public function shortcodes(): array {
		global $shortcode_tags;

		$items = array();
		foreach ( is_array( $shortcode_tags ) ? $shortcode_tags : array() as $tag => $callback ) {
			$tag = (string) $tag;
			if ( ! self::offered( $tag ) ) {
				continue;
			}
			$source  = $this->source_of_callable( $callback );
			$items[] = array(
				'tag'    => $tag,
				'label'  => self::label( $tag, $source ),
				'source' => $source,
			);
		}
		usort( $items, array( self::class, 'compare' ) );

		/**
		 * Filters the shortcodes the Write tab offers (M9-T02, EO-WF-047).
		 *
		 * @param array $shortcodes `[{tag, label, source: {type: theme|plugin|WordPress|other, slug, name}}]`.
		 */
		$filtered = apply_filters( 'eorb_editor_shortcodes', $items );
		if ( ! is_array( $filtered ) ) {
			return $items;
		}

		$out = array();
		foreach ( $filtered as $item ) {
			if ( is_array( $item ) && is_string( $item['tag'] ?? null ) && '' !== $item['tag'] && ! in_array( $item['tag'], self::DENIED, true ) ) {
				$out[] = array(
					'tag'    => $item['tag'],
					'label'  => is_string( $item['label'] ?? null ) && '' !== $item['label'] ? $item['label'] : self::humanize( $item['tag'] ),
					'source' => self::valid_source( $item['source'] ?? null ),
				);
			}
		}

		return $out;
	}

	/**
	 * Every registered block type: name, title, source and whether it renders on the server.
	 *
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<BlockItem>
	 */
	public function blocks(): array {
		$items = array();
		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			$items[] = array(
				'name'    => (string) $name,
				'title'   => is_string( $type->title ) && '' !== $type->title ? $type->title : self::humanize( (string) preg_replace( '#^.*/#', '', (string) $name ) ),
				'source'  => $this->source_of_block( $type ),
				'dynamic' => $type->is_dynamic(),
			);
		}
		usort( $items, static fn( array $a, array $b ): int => strcmp( $a['name'], $b['name'] ) );

		return $items;
	}

	/**
	 * Whether a shortcode tag may be offered and previewed.
	 *
	 * @param string $tag Tag.
	 */
	public static function offered( string $tag ): bool {
		return '' !== $tag && ! str_starts_with( $tag, '_' ) && ! in_array( $tag, self::HIDDEN, true ) && ! self::denied( $tag );
	}

	/**
	 * Whether a shortcode tag is one that runs code (never previewed).
	 *
	 * @param string $tag Tag.
	 */
	public static function denied( string $tag ): bool {
		return in_array( strtolower( $tag ), self::DENIED, true );
	}

	/**
	 * Where a callback is defined.
	 *
	 * @param mixed $callback Shortcode callback.
	 * @phpstan-return Source
	 */
	public function source_of_callable( $callback ): array {
		try {
			if ( $callback instanceof Closure || ( is_string( $callback ) && ! str_contains( $callback, '::' ) && function_exists( $callback ) ) ) {
				$file = ( new ReflectionFunction( $callback ) )->getFileName();
			} elseif ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				// Two arguments: PHP 8.4 deprecates `new ReflectionMethod( 'Class::method' )`.
				$parts = explode( '::', $callback, 2 );
				$file  = ( new ReflectionMethod( $parts[0], $parts[1] ?? '' ) )->getFileName();
			} elseif ( is_array( $callback ) && 2 === count( $callback ) && ( is_object( $callback[0] ) || is_string( $callback[0] ) ) && is_string( $callback[1] ) ) {
				$file = ( new ReflectionMethod( $callback[0], $callback[1] ) )->getFileName();
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$file = ( new ReflectionMethod( $callback, '__invoke' ) )->getFileName();
			} else {
				$file = false;
			}
		} catch ( ReflectionException $error ) {
			$file = false;
		}

		return is_string( $file ) ? $this->source_of_file( $file ) : self::source( 'other', '', '' );
	}

	/**
	 * Which theme, plugin or WordPress a file belongs to.
	 *
	 * @param string $file Absolute path.
	 * @phpstan-return Source
	 */
	public function source_of_file( string $file ): array {
		$file = wp_normalize_path( $file );

		$themes = array( get_stylesheet_directory() => wp_get_theme() );
		if ( get_template_directory() !== get_stylesheet_directory() ) {
			$themes[ get_template_directory() ] = wp_get_theme( get_template() );
		}
		foreach ( $themes as $dir => $theme ) {
			if ( str_starts_with( $file, trailingslashit( wp_normalize_path( $dir ) ) ) ) {
				return self::source( 'theme', $theme->get_stylesheet(), (string) $theme->get( 'Name' ) );
			}
		}

		$plugins = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		if ( str_starts_with( $file, $plugins ) ) {
			$relative = substr( $file, strlen( $plugins ) );
			$slug     = explode( '/', $relative )[0];
			return self::source( 'plugin', (string) preg_replace( '/\.php$/', '', $slug ), $this->plugin_name( $slug ) );
		}

		$mu = trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );
		if ( str_starts_with( $file, $mu ) ) {
			$slug = (string) preg_replace( '/\.php$/', '', explode( '/', substr( $file, strlen( $mu ) ) )[0] );
			return self::source( 'plugin', $slug, self::humanize( $slug ) );
		}

		$core = wp_normalize_path( ABSPATH );
		if ( str_starts_with( $file, $core . 'wp-includes/' ) || str_starts_with( $file, $core . 'wp-admin/' ) ) {
			return self::source( self::CORE, self::CORE, 'WordPress' );
		}

		return self::source( 'other', '', '' );
	}

	/**
	 * Where a block type comes from.
	 *
	 * @param WP_Block_Type $type Block type.
	 * @phpstan-return Source
	 */
	public function source_of_block( WP_Block_Type $type ): array {
		$namespace = (string) strtok( (string) $type->name, '/' );
		if ( 'core' === $namespace ) {
			return self::source( self::CORE, self::CORE, 'WordPress' );
		}

		if ( null !== $type->render_callback ) {
			$source = $this->source_of_callable( $type->render_callback );
			if ( in_array( $source['type'], array( 'theme', 'plugin' ), true ) ) {
				return $source;
			}
		}

		foreach ( self::asset_urls( $type ) as $url ) {
			$source = $this->source_of_url( $url );
			if ( null !== $source ) {
				return $source;
			}
		}

		$name = $this->plugin_name( $namespace );
		if ( '' !== $name && $name !== $namespace ) {
			return self::source( 'plugin', $namespace, $name );
		}

		return self::source( 'other', $namespace, self::humanize( $namespace ) );
	}

	/**
	 * The URLs of a block type's scripts and styles.
	 *
	 * @param WP_Block_Type $type Block type.
	 * @return list<string>
	 */
	private static function asset_urls( WP_Block_Type $type ): array {
		$urls = array();
		foreach ( array( 'editor_script_handles', 'script_handles', 'view_script_handles' ) as $property ) {
			foreach ( is_array( $type->{$property} ?? null ) ? $type->{$property} : array() as $handle ) {
				$src = wp_scripts()->registered[ $handle ]->src ?? null;
				if ( is_string( $src ) && '' !== $src ) {
					$urls[] = $src;
				}
			}
		}
		foreach ( array( 'editor_style_handles', 'style_handles' ) as $property ) {
			foreach ( is_array( $type->{$property} ?? null ) ? $type->{$property} : array() as $handle ) {
				$src = wp_styles()->registered[ $handle ]->src ?? null;
				if ( is_string( $src ) && '' !== $src ) {
					$urls[] = $src;
				}
			}
		}

		return $urls;
	}

	/**
	 * The theme or plugin a file URL belongs to, or null.
	 *
	 * @param string $url URL.
	 * @phpstan-return Source|null
	 */
	private function source_of_url( string $url ): ?array {
		$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
		$plugins = (string) wp_parse_url( plugins_url(), PHP_URL_PATH );
		if ( '' !== $plugins && str_starts_with( $path, trailingslashit( $plugins ) ) ) {
			$slug = explode( '/', substr( $path, strlen( trailingslashit( $plugins ) ) ) )[0];
			return self::source( 'plugin', $slug, $this->plugin_name( $slug ) );
		}
		$themes = (string) wp_parse_url( get_theme_root_uri(), PHP_URL_PATH );
		if ( '' !== $themes && str_starts_with( $path, trailingslashit( $themes ) ) ) {
			$slug  = explode( '/', substr( $path, strlen( trailingslashit( $themes ) ) ) )[0];
			$theme = wp_get_theme( $slug );
			return self::source( 'theme', $slug, $theme->exists() ? (string) $theme->get( 'Name' ) : self::humanize( $slug ) );
		}

		return null;
	}

	/**
	 * A plugin's name from its folder (or single file) name; the folder name made readable when
	 * it isn't installed.
	 *
	 * @param string $slug Folder or file name.
	 */
	private function plugin_name( string $slug ): string {
		if ( null === $this->plugins ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$this->plugins = get_plugins();
		}

		foreach ( $this->plugins as $file => $data ) {
			$file = (string) $file;
			if ( $file === $slug || str_starts_with( $file, $slug . '/' ) ) {
				$name = is_string( $data['Name'] ?? null ) ? $data['Name'] : '';
				return '' === $name ? self::humanize( $slug ) : $name;
			}
		}

		return self::humanize( (string) preg_replace( '/\.php$/', '', $slug ) );
	}

	/**
	 * A shortcode's name for people.
	 *
	 * @param string $tag    Tag.
	 * @param array  $source Its source.
	 * @phpstan-param Source $source
	 */
	private static function label( string $tag, array $source ): string {
		if ( self::CORE === $source['type'] && isset( self::CORE_LABELS[ $tag ] ) ) {
			return self::CORE_LABELS[ $tag ];
		}
		// Our own shortcode reads as its feature, not "Eorb related posts".
		if ( ArticlesFrontEnd::SHORTCODE === $tag ) {
			return __( 'Related posts', 'editorialorbit' );
		}

		return self::humanize( $tag );
	}

	/**
	 * `contact-form-7` → "Contact form 7".
	 *
	 * @param string $name Machine name.
	 */
	public static function humanize( string $name ): string {
		$words = trim( (string) preg_replace( '/[\s_\-]+/', ' ', $name ) );

		return '' === $words ? $name : ucfirst( strtolower( $words ) );
	}

	/**
	 * A source.
	 *
	 * @param string $type `theme`, `plugin`, `wordpress` or `other`.
	 * @param string $slug Folder.
	 * @param string $name Name.
	 * @phpstan-return Source
	 */
	private static function source( string $type, string $slug, string $name ): array {
		return array(
			'type' => $type,
			'slug' => $slug,
			'name' => $name,
		);
	}

	/**
	 * A source from a filter, or `other`.
	 *
	 * @param mixed $source Source.
	 * @phpstan-return Source
	 */
	private static function valid_source( $source ): array {
		if ( ! is_array( $source ) || ! in_array( $source['type'] ?? null, array( 'theme', 'plugin', self::CORE, 'other' ), true ) ) {
			return self::source( 'other', '', '' );
		}

		return self::source( (string) $source['type'], is_string( $source['slug'] ?? null ) ? $source['slug'] : '', is_string( $source['name'] ?? null ) ? $source['name'] : '' );
	}

	/**
	 * Order: theme, plugins (by name), WordPress, other; then by label.
	 *
	 * @param array $a Item.
	 * @param array $b Item.
	 * @phpstan-param ShortcodeItem $a
	 * @phpstan-param ShortcodeItem $b
	 */
	private static function compare( array $a, array $b ): int {
		$rank = array(
			'theme'    => 0,
			'plugin'   => 1,
			self::CORE => 2,
			'other'    => 3,
		);

		return array( $rank[ $a['source']['type'] ] ?? 3, strtolower( $a['source']['name'] ), strtolower( $a['label'] ), $a['tag'] )
			<=> array( $rank[ $b['source']['type'] ] ?? 3, strtolower( $b['source']['name'] ), strtolower( $b['label'] ), $b['tag'] );
	}
}
