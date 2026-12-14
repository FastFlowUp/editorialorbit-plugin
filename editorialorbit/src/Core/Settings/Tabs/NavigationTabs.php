<?php
/**
 * The Settings side navigation items (information-architecture.md §1.3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Settings\Tabs;

defined( 'ABSPATH' ) || exit;

/**
 * Built-in side-navigation items. Each item: `title`, `group`, `capability`, `module`
 * (a key, a list of keys of which one must be on, or null for always), `order`, `script`
 * (a lazy chunk handle, or null). An item is listed once its feature exists: Brand rules
 * and Import arrive with their milestones, and License is gone (one plugin, ADR-024; the
 * cloud plan gets its own screen in M8). Items whose module isn't built yet stay hidden
 * because their module is off (EO-SET-001).
 *
 * @phpstan-type NavTab array{title: string, group: string, capability: string, module: string|list<string>|null, order: int, script: string|null}
 */
final class NavigationTabs {

	/**
	 * Side-navigation groups, in display order.
	 *
	 * @return array<string, string> key => label
	 */
	public static function groups(): array {
		return array(
			'workspace'    => __( 'Workspace', 'editorialorbit' ),
			'publishing'   => __( 'Publishing', 'editorialorbit' ),
			'intelligence' => __( 'Intelligence', 'editorialorbit' ),
			'admin'        => __( 'Admin', 'editorialorbit' ),
		);
	}

	/**
	 * Old `&tab=` values and where they now live (IA §1.3, overview.md §7).
	 *
	 * @var array<string, string>
	 */
	public const REDIRECTS = array(
		'workflows' => 'steps',
		'metadata'  => 'fields',
		'hubs'      => 'sites',
	);

	/**
	 * Every built-in item, keyed by its `&tab=` value.
	 *
	 * @return array<string, NavTab>
	 */
	public static function all(): array {
		$settings     = 'eorb_manage_settings';
		$integrations = 'eorb_manage_integrations';

		return array(
			'general'     => self::tab( __( 'General', 'editorialorbit' ), 'workspace', $settings, null, 10 ),
			'brand-rules' => self::tab( __( 'Brand rules', 'editorialorbit' ), 'workspace', $settings, 'workflows', 20 ),
			'fields'      => self::tab( __( 'Fields & labels', 'editorialorbit' ), 'workspace', $settings, null, 30 ),
			'templates'   => self::tab( __( 'Templates', 'editorialorbit' ), 'workspace', $settings, array( 'plan_pro', 'briefs' ), 40 ),
			'steps'       => self::tab( __( 'Steps', 'editorialorbit' ), 'workspace', 'eorb_manage_workflows', 'workflows', 50 ),
			'sites'       => self::tab( __( 'Sites & feeds', 'editorialorbit' ), 'publishing', $integrations, array( 'sites', 'feeds' ), 10 ),
			'storage'     => self::tab( __( 'Storage & CDN', 'editorialorbit' ), 'publishing', $integrations, 'storage', 20 ),
			'images'      => self::tab( __( 'Images', 'editorialorbit' ), 'publishing', $settings, 'images', 30 ),
			'ai'          => self::tab( __( 'AI', 'editorialorbit' ), 'intelligence', $integrations, 'ai', 10 ),
			'analytics'   => self::tab( __( 'Analytics connection', 'editorialorbit' ), 'intelligence', $integrations, 'analytics', 20 ),
			'agents'      => self::tab( __( 'Agents', 'editorialorbit' ), 'intelligence', $integrations, 'agents', 30 ),
			'users'       => self::tab( __( 'Users & roles', 'editorialorbit' ), 'admin', $settings, null, 10 ),
			'modules'     => self::tab( __( 'Modules', 'editorialorbit' ), 'admin', $settings, null, 20 ),
			'activity'    => self::tab( __( 'Activity log', 'editorialorbit' ), 'admin', $settings, null, 40 ),
			'sign-in'     => self::tab( __( 'Sign-in', 'editorialorbit' ), 'admin', 'eorb_manage_sign_in', null, 50 ), // Always there: attempt limits stay with module sign_in off (R98).
			'sso'         => self::tab( __( 'Single sign-on', 'editorialorbit' ), 'admin', 'eorb_manage_sso', 'sso', 60 ),
			'branding'    => self::tab( __( 'Branding', 'editorialorbit' ), 'admin', $settings, 'focused_admin', 70 ),
		);
	}

	/**
	 * Build one item.
	 *
	 * @param string                   $title      Label.
	 * @param string                   $group      Group key.
	 * @param string                   $capability Capability.
	 * @param string|list<string>|null $module     Module key(s), null for always.
	 * @param int                      $order      Order inside the group.
	 * @return NavTab
	 */
	private static function tab( string $title, string $group, string $capability, $module, int $order ): array {
		return array(
			'title'      => $title,
			'group'      => $group,
			'capability' => $capability,
			'module'     => $module,
			'order'      => $order,
			'script'     => null,
		);
	}
}
