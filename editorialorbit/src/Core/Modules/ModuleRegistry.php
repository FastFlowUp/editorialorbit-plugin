<?php
/**
 * Every known module and every extension, in table order.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Modules;

defined( 'ABSPATH' ) || exit;

/**
 * Holds module definitions and extensions. Passed to `eorb_register_modules`.
 *
 * Core seeds it with the whole Module switches table (overview.md §2.1,
 * settings-schema.md `eorb_modules`). Modules built in a later milestone are
 * listed without a provider and stay off until their code ships (ADR-024: no
 * tiers, every local module is part of the one plugin).
 */
final class ModuleRegistry {

	/**
	 * Parent key for extensions that belong to Core rather than a module.
	 */
	public const CORE = 'core';

	/**
	 * The Module switches table: key => [provider, depends on, default].
	 *
	 * @var array<string, array{0: string|null, 1: array<int, string>, 2: bool}>
	 */
	private const BUILT_INS = array(
		'plan'          => array( 'EditorialOrbit\\Modules\\Plan\\PlanServiceProvider', array(), true ),
		'workflows'     => array( 'EditorialOrbit\\Modules\\Workflows\\WorkflowsServiceProvider', array( 'plan' ), true ),
		'briefs'        => array( 'EditorialOrbit\\Modules\\Briefs\\BriefsServiceProvider', array( 'workflows' ), true ),
		'plan_pro'      => array( 'EditorialOrbit\\Modules\\Plan\\CampaignsServiceProvider', array( 'plan' ), true ),
		'library'       => array( 'EditorialOrbit\\Modules\\Library\\LibraryServiceProvider', array(), true ),
		'storage'       => array( 'EditorialOrbit\\Modules\\Storage\\StorageServiceProvider', array( 'library' ), false ),
		'ai'            => array( 'EditorialOrbit\\Modules\\Ai\\AiServiceProvider', array(), false ),
		'analytics'     => array( 'EditorialOrbit\\Modules\\Analytics\\AnalyticsServiceProvider', array( 'plan' ), true ),
		'feeds'         => array( 'EditorialOrbit\\Modules\\Feeds\\FeedsServiceProvider', array(), true ),
		'focused_admin' => array( 'EditorialOrbit\\Modules\\FocusedAdmin\\FocusedAdminServiceProvider', array(), false ),
		'sites'         => array( 'EditorialOrbit\\Modules\\Sites\\SitesServiceProvider', array( 'workflows' ), false ),
		'sso'           => array( 'EditorialOrbit\\Modules\\Sso\\SsoServiceProvider', array(), false ),
		'agents'        => array( 'EditorialOrbit\\Modules\\Agents\\AgentsServiceProvider', array( 'plan', 'workflows' ), false ),
		'images'        => array( 'EditorialOrbit\\Modules\\Images\\ImagesServiceProvider', array(), false ),
		'sign_in'       => array( 'EditorialOrbit\\Modules\\SignIn\\SignInServiceProvider', array(), false ),
	);

	/**
	 * Extensions of a module (or of Core) that ship with the plugin, as [parent key, class].
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private const BUILT_IN_EXTENSIONS = array(
		array( self::CORE, 'EditorialOrbit\\Core\\Fields\\FieldsExtension' ),
		array( 'workflows', 'EditorialOrbit\\Modules\\Workflows\\MultiStepExtension' ),
		// Writing with Workflows off: the Write tab's content, versions and suggested edits (R815).
		array( 'plan', 'EditorialOrbit\\Modules\\Plan\\Writing\\WritingServiceProvider' ),
		// Always loaded: connected-site mode and the upgrade from the old plugins (M7-T08, M7-T09).
		array( self::CORE, 'EditorialOrbit\\Modules\\ConnectedSite\\ConnectedSiteServiceProvider' ),
		// Always loaded: refuses Image optimisation beside another optimiser or without image tools (EO-IMG-008).
		array( self::CORE, 'EditorialOrbit\\Modules\\Images\\ImagesGuard' ),
		array( self::CORE, 'EditorialOrbit\\Modules\\Storage\\StorageGuard' ),
		// Always loaded: Settings › EditorialOrbit Cloud; nothing is sent until an administrator connects (M8-T06, ADR-024).
		array( self::CORE, 'EditorialOrbit\\Modules\\Cloud\\CloudServiceProvider' ),
	);

	/**
	 * Definitions by key, in registration order.
	 *
	 * @var array<string, ModuleDefinition>
	 */
	private array $modules = array();

	/**
	 * Extension classes by parent key (`core` or a module key), in registration order.
	 *
	 * @var array<string, array<int, string>>
	 */
	private array $extensions = array();

	/**
	 * A registry holding the Module switches table.
	 */
	public static function with_built_ins(): self {
		$registry = new self();

		foreach ( self::BUILT_INS as $key => $row ) {
			$registry->modules[ $key ] = ModuleDefinition::define( $key, $row[0], $row[1], $row[2] );
		}

		foreach ( self::BUILT_IN_EXTENSIONS as $extension ) {
			$registry->extend( $extension[0], $extension[1] );
		}

		return $registry;
	}

	/**
	 * Add a module, or supply the provider of a known one.
	 *
	 * - A new key is added as given (add-ons may bring their own modules).
	 * - A known key without a provider takes the provider only; its dependencies and default stay as the table says (ADR-006).
	 * - A known key that already has a provider is left alone: first wins.
	 *
	 * @param ModuleDefinition $definition The module.
	 * @return bool Whether the registry changed.
	 */
	public function add( ModuleDefinition $definition ): bool {
		$key      = $definition->key();
		$existing = $this->modules[ $key ] ?? null;

		if ( null === $existing ) {
			$this->modules[ $key ] = $definition;
			return true;
		}

		$provider = $definition->provider();

		if ( null !== $existing->provider() || null === $provider ) {
			return false;
		}

		$this->modules[ $key ] = $existing->with_provider( $provider );
		return true;
	}

	/**
	 * Add an extension to a module (or to Core). It loads only when its parent
	 * loads (overview.md §2.1 "Extensions").
	 *
	 * @param string $parent_key Parent module key, or self::CORE.
	 * @param string $class_name  Extension class; must implement ServiceProvider.
	 */
	public function extend( string $parent_key, string $class_name ): void {
		$class_name = ltrim( $class_name, '\\' );

		if ( '' === $parent_key || '' === $class_name ) {
			return;
		}

		if ( in_array( $class_name, $this->extensions[ $parent_key ] ?? array(), true ) ) {
			return;
		}

		$this->extensions[ $parent_key ][] = $class_name;
	}

	/**
	 * Whether a key is known.
	 *
	 * @param string $key Module key.
	 */
	public function has( string $key ): bool {
		return isset( $this->modules[ $key ] );
	}

	/**
	 * A definition, or null.
	 *
	 * @param string $key Module key.
	 */
	public function get( string $key ): ?ModuleDefinition {
		return $this->modules[ $key ] ?? null;
	}

	/**
	 * Every definition by key, in table order.
	 *
	 * @return array<string, ModuleDefinition>
	 */
	public function all(): array {
		return $this->modules;
	}

	/**
	 * Every key, in table order.
	 *
	 * @return array<int, string>
	 */
	public function keys(): array {
		return array_keys( $this->modules );
	}

	/**
	 * Extension classes for a parent key.
	 *
	 * @param string $parent_key Parent module key, or self::CORE.
	 * @return array<int, string>
	 */
	public function extensions_of( string $parent_key ): array {
		return $this->extensions[ $parent_key ] ?? array();
	}

	/**
	 * Default on/off for every key, before the `eorb_module_defaults` filter.
	 *
	 * @return array<string, bool>
	 */
	public function defaults(): array {
		$defaults = array();

		foreach ( $this->modules as $key => $definition ) {
			$defaults[ $key ] = $definition->default_on();
		}

		return $defaults;
	}
}
