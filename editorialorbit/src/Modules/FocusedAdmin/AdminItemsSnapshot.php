<?php
/**
 * What wp-admin holds, as an administrator last saw it: `eorb_admin_items_snapshot`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

use WP_Admin_Bar;

defined( 'ABSPATH' ) || exit;

/**
 * Settings › Branding lists every top-level menu (other plugins' included), dashboard widget and
 * admin bar item (EO-ADM-002…004). Those only exist while a page is built, so each admin page an
 * administrator loads records them (`GET /branding/admin-items` returns the record). The option
 * is written only when something changed, and never autoloaded.
 *
 * Menus also keep their capability and their sub-pages' capabilities, so a landing page can be
 * checked against what someone may open (EO-ADM-005).
 */
final class AdminItemsSnapshot {

	/**
	 * The option.
	 */
	public const OPTION = 'eorb_admin_items_snapshot';

	/**
	 * Hook the three places where the items exist.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'capture_menus' ), PHP_INT_MAX - 1 );
		add_action( 'wp_dashboard_setup', array( $this, 'capture_widgets' ), PHP_INT_MAX - 1 );
		add_action( 'wp_before_admin_bar_render', array( $this, 'capture_admin_bar' ), PHP_INT_MAX - 1 );
	}

	/**
	 * The stored snapshot.
	 *
	 * @return array{menus: list<array<string, string>>, pages: array<string, string>, dashboard_widgets: list<array<string, string>>, admin_bar_nodes: list<array<string, string>>, captured_at: string|null}
	 */
	public function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'menus'             => self::rows( $stored['menus'] ?? array(), array( 'slug', 'title', 'capability' ) ),
			'pages'             => self::pages( $stored['pages'] ?? array() ),
			'dashboard_widgets' => self::rows( $stored['dashboard_widgets'] ?? array(), array( 'id', 'title' ) ),
			'admin_bar_nodes'   => self::rows( $stored['admin_bar_nodes'] ?? array(), array( 'id', 'title' ) ),
			'captured_at'       => is_string( $stored['captured_at'] ?? null ) ? $stored['captured_at'] : null,
		);
	}

	/**
	 * `admin_menu` (late): the top-level menus and the capability of every page.
	 */
	public function capture_menus(): void {
		global $menu, $submenu;

		if ( ! $this->by_admin() || ! is_array( $menu ) ) {
			return;
		}

		$menus = array();
		$pages = array();
		foreach ( $menu as $item ) {
			if ( ! is_array( $item ) || ! isset( $item[2] ) || ! is_string( $item[2] ) || str_starts_with( $item[2], 'separator' ) ) {
				continue;
			}
			$title = self::title( (string) ( $item[0] ?? '' ) );
			if ( '' === $title ) {
				continue;
			}
			$menus[]                             = array(
				'slug'       => $item[2],
				'title'      => $title,
				'capability' => is_string( $item[1] ?? null ) ? $item[1] : '',
			);
			$pages[ self::path( $item[2], '' ) ] = is_string( $item[1] ?? null ) ? $item[1] : '';
		}

		if ( is_array( $submenu ) ) {
			foreach ( $submenu as $parent => $items ) {
				foreach ( is_array( $items ) ? $items : array() as $item ) {
					if ( is_array( $item ) && is_string( $item[2] ?? null ) && is_string( $item[1] ?? null ) ) {
						$pages[ self::path( $item[2], (string) $parent ) ] = $item[1];
					}
				}
			}
		}

		$this->store(
			array(
				'menus' => $menus,
				'pages' => $pages,
			)
		);
	}

	/**
	 * `wp_dashboard_setup` (late): every dashboard widget.
	 */
	public function capture_widgets(): void {
		global $wp_meta_boxes;

		if ( ! $this->by_admin() ) {
			return;
		}

		$widgets = array();
		foreach ( self::dashboard_boxes( $wp_meta_boxes ) as $id => $title ) {
			$widgets[] = array(
				'id'    => $id,
				'title' => '' !== $title ? $title : $id,
			);
		}

		$this->store( array( 'dashboard_widgets' => $widgets ) );
	}

	/**
	 * `wp_before_admin_bar_render`: the admin bar's top-level items (the locked ones aren't offered).
	 */
	public function capture_admin_bar(): void {
		global $wp_admin_bar;

		if ( ! $this->by_admin() || ! $wp_admin_bar instanceof WP_Admin_Bar ) {
			return;
		}

		$nodes = array();
		foreach ( (array) $wp_admin_bar->get_nodes() as $node ) {
			$parent = is_object( $node ) ? ( $node->parent ?? false ) : false;
			$id     = is_object( $node ) && is_string( $node->id ?? null ) ? $node->id : '';
			if ( '' === $id || ( false !== $parent && 'top-secondary' !== $parent ) || in_array( $id, BrandingSettings::LOCKED_ADMIN_BAR, true ) || ! empty( $node->group ) ) {
				continue;
			}
			$title   = self::title( is_string( $node->title ?? null ) ? $node->title : '' );
			$nodes[] = array(
				'id'    => $id,
				'title' => '' !== $title ? $title : $id,
			);
		}

		$this->store( array( 'admin_bar_nodes' => $nodes ) );
	}

	/**
	 * The dashboard's widgets by ID, from `$wp_meta_boxes`.
	 *
	 * @param mixed $boxes `$wp_meta_boxes`.
	 * @return array<string, string> id => title
	 */
	public static function dashboard_boxes( $boxes ): array {
		$found = array();
		if ( ! is_array( $boxes ) || ! is_array( $boxes['dashboard'] ?? null ) ) {
			return $found;
		}

		foreach ( $boxes['dashboard'] as $priorities ) {
			foreach ( is_array( $priorities ) ? $priorities : array() as $widgets ) {
				foreach ( is_array( $widgets ) ? $widgets : array() as $id => $widget ) {
					if ( is_array( $widget ) && is_string( $id ) ) {
						$found[ $id ] = self::title( is_string( $widget['title'] ?? null ) ? $widget['title'] : '' );
					}
				}
			}
		}

		return $found;
	}

	/**
	 * The wp-admin path a menu slug opens (`tools.php`, `admin.php?page=eorb-home`, `tools.php?page=x`).
	 *
	 * @param string $slug   Menu slug.
	 * @param string $parent_slug Parent menu slug, '' for a top-level menu.
	 */
	public static function path( string $slug, string $parent_slug ): string {
		if ( str_contains( $slug, '.php' ) ) {
			return $slug;
		}

		$base = '' !== $parent_slug && str_contains( $parent_slug, '.php' ) && ! str_contains( $parent_slug, '?' ) ? $parent_slug : 'admin.php';

		return $base . '?page=' . $slug;
	}

	/**
	 * Merge part of the snapshot in and write it when it changed.
	 *
	 * @param array<string, mixed> $part New values.
	 */
	private function store( array $part ): void {
		$current = $this->get();
		$next    = array_merge( $current, $part );
		unset( $current['captured_at'], $next['captured_at'] );

		if ( $current === $next && false !== get_option( self::OPTION ) ) {
			return;
		}

		$next['captured_at'] = gmdate( 'c' );
		update_option( self::OPTION, $next, false );
	}

	/**
	 * Whether an administrator is looking (only they see every item).
	 */
	private function by_admin(): bool {
		$user = wp_get_current_user();

		return $user->exists() && BrandingSettings::is_admin_user( $user ) && ! wp_doing_ajax();
	}

	/**
	 * A menu or widget title as plain text, without counters ("Comments 3" → "Comments").
	 *
	 * @param string $html Title HTML.
	 */
	private static function title( string $html ): string {
		$html = (string) preg_replace( '#<span[^>]*class="[^"]*(count|update-plugins|awaiting-mod|menu-counter|screen-reader-text)[^"]*"[^>]*>.*?</span>(\s*</span>)?#is', '', $html );

		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Page path => capability.
	 *
	 * @param mixed $pages Stored pages.
	 * @return array<string, string>
	 */
	private static function pages( $pages ): array {
		$clean = array();
		foreach ( is_array( $pages ) ? $pages : array() as $path => $capability ) {
			if ( is_string( $path ) && is_string( $capability ) ) {
				$clean[ $path ] = $capability;
			}
		}

		return $clean;
	}

	/**
	 * Clean rows with string fields.
	 *
	 * @param mixed    $rows   Stored rows.
	 * @param string[] $fields Field names.
	 * @return list<array<string, string>>
	 */
	private static function rows( $rows, array $fields ): array {
		$clean = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$item = array();
			foreach ( $fields as $field ) {
				$item[ $field ] = is_string( $row[ $field ] ?? null ) ? $row[ $field ] : '';
			}
			$clean[] = $item;
		}

		return $clean;
	}
}
