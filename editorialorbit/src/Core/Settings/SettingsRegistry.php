<?php
/**
 * Settings tabs: the side navigation (IA §1.3) and the stored tabs behind `/settings/{tab}`.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Settings;

use Closure;
use EditorialOrbit\Core\Settings\Tabs\GeneralTab;
use EditorialOrbit\Core\Settings\Tabs\NavigationTabs;
use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use EditorialOrbit\Modules\ConnectedSite\SiteMode;

defined( 'ABSPATH' ) || exit;

/**
 * Knows every Settings tab, which of them a user may see, and the field schema of each stored tab
 * (EO-SET-001). An item shows only when its module is on (one of them, for a list) and the user
 * has its capability; a group with no visible items is hidden.
 *
 * @phpstan-import-type NavTab from NavigationTabs
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class SettingsRegistry {

	/**
	 * Capabilities that open some part of Settings.
	 *
	 * @var list<string>
	 */
	public const SETTINGS_CAPS = array(
		'eorb_manage_settings',
		'eorb_manage_integrations',
		'eorb_manage_workflows',
		'eorb_manage_sign_in',
		'eorb_manage_sso',
		'eorb_manage_redirects',
	);

	/**
	 * Meta capability of the Settings screen: any capability in SETTINGS_CAPS opens it, so
	 * Editors with `eorb_manage_redirects` reach Settings › Redirects (R907).
	 */
	public const OPEN_CAPABILITY = 'eorb_open_settings';

	/**
	 * A connected site's Settings (R946): only General, and in it only the Related posts and
	 * Updated date cards, saved through the `articles` key. Everything else stays with the main
	 * site.
	 */
	public const CONNECTED_TABS = array( 'general' );

	/**
	 * Settings keys a connected site may read and save (R946).
	 */
	public const CONNECTED_SCHEMAS = array( 'articles' );

	/**
	 * `map_meta_cap` for OPEN_CAPABILITY: the first Settings capability the user holds, else
	 * `do_not_allow`.
	 *
	 * @param int $user_id User ID.
	 * @return list<string>
	 */
	public static function open_caps( int $user_id ): array {
		foreach ( self::SETTINGS_CAPS as $cap ) {
			if ( $user_id > 0 && user_can( $user_id, $cap ) ) {
				return array( $cap );
			}
		}

		return array( 'do_not_allow' );
	}

	/**
	 * Stored tabs by key.
	 *
	 * @var array<string, TabSchema>
	 */
	private array $schemas = array();

	/**
	 * `fn( string $module ): bool`, whether a module is on.
	 *
	 * @var Closure
	 */
	private Closure $module_on;

	/**
	 * Build the registry.
	 *
	 * @param Closure $module_on `fn( string $module ): bool`.
	 */
	public function __construct( Closure $module_on ) {
		$this->module_on = $module_on;
	}

	/**
	 * Add a stored tab. A later tab with the same key replaces the earlier one.
	 *
	 * @param TabSchema $schema The tab.
	 */
	public function add_schema( TabSchema $schema ): void {
		$this->schemas[ $schema->key() ] = $schema;
	}

	/**
	 * A stored tab, or null.
	 *
	 * @param string $key Tab key.
	 */
	public function schema( string $key ): ?TabSchema {
		return $this->schemas[ $key ] ?? null;
	}

	/**
	 * Keys of the stored tabs.
	 *
	 * @return list<string>
	 */
	public function schema_keys(): array {
		return array_keys( $this->schemas );
	}

	/**
	 * Field specs of a stored tab, through `eorb_settings_schema_{tab}`.
	 *
	 * @param string $key Tab key.
	 * @return array<string, FieldSpec>
	 */
	public function fields( string $key ): array {
		$schema = $this->schema( $key );
		if ( null === $schema ) {
			return array();
		}

		$fields = $schema->fields();

		/**
		 * Filters a settings tab's field schema (settings-schema.md).
		 *
		 * @param array<string, array<string, mixed>> $fields Field specs by key.
		 */
		$filtered = self::untrusted( apply_filters( 'eorb_settings_schema_' . str_replace( '-', '_', $key ), $fields ) );

		$clean = array();
		foreach ( is_array( $filtered ) ? $filtered : $fields as $field => $spec ) {
			if ( is_string( $field ) && is_array( $spec ) && isset( $spec['type'] ) && is_string( $spec['type'] ) ) {
				/**
				 * The type is a string; the rest is the tab's responsibility.
				 *
				 * @var FieldSpec $spec
				 */
				$clean[ $field ] = $spec;
			}
		}

		return $clean;
	}

	/**
	 * Whether a stored tab's module is on.
	 *
	 * @param TabSchema $schema The tab.
	 */
	public function schema_available( TabSchema $schema ): bool {
		$module = $schema->module();

		return null === $module || $this->module_on( $module );
	}

	/**
	 * Option name of a stored tab: `eorb_settings_<tab>`, hyphens as underscores.
	 *
	 * @param string $key Tab key.
	 */
	public static function option_name( string $key ): string {
		return 'eorb_settings_' . str_replace( '-', '_', $key );
	}

	/**
	 * Every side-navigation item through `eorb_settings_tabs`, sorted by group then order.
	 *
	 * @return array<string, NavTab>
	 */
	public function tabs(): array {
		$tabs = NavigationTabs::all();

		/**
		 * Filters the Settings side-navigation items (key => title, group, capability, module, order, script).
		 *
		 * @param array<string, array<string, mixed>> $tabs Items.
		 */
		$filtered = self::untrusted( apply_filters( 'eorb_settings_tabs', $tabs ) );

		$groups = array_keys( NavigationTabs::groups() );
		$clean  = array();
		foreach ( is_array( $filtered ) ? $filtered : $tabs as $key => $tab ) {
			$tab = self::clean_tab( $key, $tab, $groups );
			if ( null !== $tab ) {
				$clean[ (string) $key ] = $tab;
			}
		}

		uasort(
			$clean,
			static fn( array $a, array $b ): int => array( array_search( $a['group'], $groups, true ), $a['order'] )
				<=> array( array_search( $b['group'], $groups, true ), $b['order'] )
		);

		return $clean;
	}

	/**
	 * Items a user may open, in display order.
	 *
	 * @param int $user_id User ID.
	 * @return array<string, NavTab>
	 */
	public function visible_tabs( int $user_id ): array {
		$visible   = array();
		$connected = self::connected();
		foreach ( $this->tabs() as $key => $tab ) {
			if ( $connected && ! in_array( $key, self::CONNECTED_TABS, true ) ) {
				continue;
			}
			if ( $this->tab_available( $tab ) && user_can( $user_id, $tab['capability'] ) ) {
				$visible[ $key ] = $tab;
			}
		}

		return $visible;
	}

	/**
	 * Whether an item's module is on (capability not checked).
	 *
	 * @param array $tab The item.
	 * @phpstan-param NavTab $tab
	 */
	public function tab_available( array $tab ): bool {
		if ( null === $tab['module'] ) {
			return true;
		}

		foreach ( (array) $tab['module'] as $module ) {
			if ( $this->module_on( $module ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the user can open any part of Settings.
	 *
	 * @param int $user_id User ID.
	 */
	public function user_can_open_settings( int $user_id ): bool {
		foreach ( self::SETTINGS_CAPS as $cap ) {
			if ( user_can( $user_id, $cap ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What the Settings shell starts from: visible groups with their items, the first item
	 * (where the menu item lands), the old `&tab=` values to redirect and, for General, the
	 * admin alerts that apply on this site (always sent, listed under Notifications).
	 *
	 * @param int $user_id User ID.
	 * @return array{groups: list<array{key: string, label: string, tabs: list<array{key: string, label: string, url: string, script: string|null}>}>, first_tab: string|null, redirects: array<string, string>, admin_alerts: list<array{key: string, label: string}>, is_copy: bool, images_on: bool, connected: bool}
	 */
	public function boot_data( int $user_id ): array {
		$visible = $this->visible_tabs( $user_id );
		$groups  = array();

		foreach ( NavigationTabs::groups() as $group => $label ) {
			$items = array();
			foreach ( $visible as $key => $tab ) {
				if ( $group !== $tab['group'] ) {
					continue;
				}
				$items[] = array(
					'key'    => $key,
					'label'  => $tab['title'],
					'url'    => esc_url_raw( admin_url( 'admin.php?page=eorb-settings&tab=' . rawurlencode( $key ) ) ),
					'script' => $tab['script'],
				);
			}
			if ( array() !== $items ) {
				$groups[] = array(
					'key'   => $group,
					'label' => $label,
					'tabs'  => $items,
				);
			}
		}

		return array(
			'groups'       => $groups,
			'first_tab'    => array() === $groups ? null : $groups[0]['tabs'][0]['key'],
			'redirects'    => NavigationTabs::REDIRECTS,
			'admin_alerts' => isset( $visible[ GeneralTab::KEY ] )
				? GeneralTab::admin_alerts( fn( string $module ): bool => $this->module_on( $module ) )
				: array(),
			// "Send emails from this copy" shows only on a copy (EO-CORE-019, settings-schema.md).
			'is_copy'      => self::is_copy(),
			// Sites & feeds asks for the image sizes only while Image optimisation is on (R953).
			'images_on'    => $this->module_on( 'images' ),
			// A connected site shows only the Related posts and Updated date cards (R946).
			'connected'    => self::connected(),
		);
	}

	/**
	 * Whether a settings key may be read and saved on this site: every key on a main site; on a
	 * connected site only CONNECTED_SCHEMAS (R946).
	 *
	 * @param string $key Settings key.
	 */
	public static function open_here( string $key ): bool {
		return ! self::connected() || in_array( $key, self::CONNECTED_SCHEMAS, true );
	}

	/**
	 * Whether this site is a connected site (`eorb_site_mode`).
	 */
	private static function connected(): bool {
		return class_exists( SiteMode::class ) && SiteMode::is_connected();
	}

	/**
	 * Whether this site was marked as a copy (`eorb_instance.role`).
	 */
	private static function is_copy(): bool {
		$instance = function_exists( 'get_option' ) ? get_option( 'eorb_instance' ) : null;

		return is_array( $instance ) && 'copy' === ( $instance['role'] ?? '' );
	}

	/**
	 * Whether a module is on.
	 *
	 * @param string $module Module key.
	 */
	public function module_on( string $module ): bool {
		return 'core' === $module || (bool) ( $this->module_on )( $module );
	}

	/**
	 * Treat a filtered value as untyped: third-party callbacks can return anything.
	 *
	 * @param mixed $value Filtered value.
	 * @return mixed
	 */
	private static function untrusted( $value ) {
		return $value;
	}

	/**
	 * Validate one (possibly filtered) item.
	 *
	 * @param mixed $key    Item key.
	 * @param mixed $tab    Item.
	 * @param array $groups Group keys.
	 * @phpstan-param list<string> $groups
	 * @return NavTab|null
	 */
	private static function clean_tab( $key, $tab, array $groups ): ?array {
		if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z0-9-]{1,40}$/', $key ) || ! is_array( $tab ) ) {
			return null;
		}
		if ( ! isset( $tab['title'], $tab['capability'] ) || ! is_string( $tab['title'] ) || ! is_string( $tab['capability'] ) ) {
			return null;
		}

		$module = $tab['module'] ?? null;
		if ( is_array( $module ) ) {
			$module = array_values( array_filter( $module, 'is_string' ) );
		} elseif ( ! is_string( $module ) ) {
			$module = null;
		}

		$group  = isset( $tab['group'] ) && in_array( $tab['group'], $groups, true ) ? (string) $tab['group'] : 'admin';
		$script = isset( $tab['script'] ) && is_string( $tab['script'] ) && '' !== $tab['script'] ? $tab['script'] : null;

		return array(
			'title'      => $tab['title'],
			'group'      => $group,
			'capability' => $tab['capability'],
			'module'     => $module,
			'order'      => isset( $tab['order'] ) && is_numeric( $tab['order'] ) ? (int) $tab['order'] : 100,
			'script'     => $script,
		);
	}
}
