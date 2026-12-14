<?php
/**
 * The registry of `eorb_*` primitive capabilities and their default role grants.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Every Stage 1 capability, installed by the free plugin whether or not its module
 * is on, so the role grid stays stable when Pro is added or removed
 * (docs/03-architecture/capabilities.md §1 and §2, EO-CORE-005).
 *
 * @phpstan-type CapDefinition array{label: string, module: string, defaults: list<string>}
 */
final class Capabilities {

	/**
	 * The Approver role (R10).
	 */
	public const APPROVER_ROLE = 'eorb_approver';

	/**
	 * Default grants per capability: the roles that get it on a fresh install.
	 * Administrators get every capability whatever this says.
	 *
	 * @var array<string, array{0: string, 1: list<string>}> cap => [module, roles]
	 */
	private const DEFAULTS = array(
		'eorb_view_plan'           => array( 'plan', array( 'administrator', 'editor', self::APPROVER_ROLE, 'author', 'contributor' ) ),
		'eorb_view_timeline'       => array( 'plan_pro', array( 'administrator', 'editor', self::APPROVER_ROLE, 'author' ) ),
		'eorb_create_tasks'        => array( 'plan', array( 'administrator', 'editor', 'author', 'contributor' ) ),
		'eorb_edit_all_tasks'      => array( 'plan', array( 'administrator', 'editor' ) ),
		'eorb_manage_campaigns'    => array( 'plan_pro', array( 'administrator', 'editor' ) ),
		'eorb_approve'             => array( 'workflows', array( 'administrator', self::APPROVER_ROLE ) ),
		'eorb_publish'             => array( 'workflows', array( 'administrator', 'editor' ) ),
		'eorb_override_gate'       => array( 'workflows', array( 'administrator' ) ),
		'eorb_detach_post'         => array( 'workflows', array( 'administrator' ) ),
		'eorb_manage_workflows'    => array( 'workflows', array( 'administrator' ) ),
		'eorb_delete_comments'     => array( 'workflows', array( 'administrator', 'editor' ) ),
		'eorb_manage_library'      => array( 'library', array( 'administrator', 'editor' ) ),
		'eorb_manage_collections'  => array( 'library', array( 'administrator', 'editor' ) ),
		'eorb_archive_assets'      => array( 'library', array( 'administrator', 'editor' ) ),
		'eorb_view_analytics'      => array( 'plan', array( 'administrator', 'editor', self::APPROVER_ROLE, 'author' ) ),
		'eorb_use_ai'              => array( 'ai', array( 'administrator', 'editor', 'author' ) ),
		'eorb_view_activity'       => array( 'core', array( 'administrator', 'editor', self::APPROVER_ROLE, 'author', 'contributor' ) ),
		'eorb_manage_settings'     => array( 'core', array( 'administrator' ) ),
		'eorb_manage_integrations' => array( 'core', array( 'administrator' ) ),
		'eorb_manage_sso'          => array( 'sso', array( 'administrator' ) ),
		'eorb_manage_sign_in'      => array( 'sign_in', array( 'administrator' ) ),
		'eorb_use_agents'          => array( 'agents', array( 'administrator', 'editor', self::APPROVER_ROLE, 'author' ) ),
		'eorb_manage_redirects'    => array( 'core', array( 'administrator', 'editor' ) ),
	);

	/**
	 * Filtered definitions, built on first use.
	 *
	 * @var array<string, CapDefinition>|null
	 */
	private ?array $definitions = null;

	/**
	 * Filtered default grants, built on first use.
	 *
	 * @var array<string, list<string>>|null
	 */
	private ?array $grants = null;

	/**
	 * Every capability with its UI label, module key and default roles.
	 * Filtered through `eorb_capabilities`.
	 *
	 * @return array<string, CapDefinition>
	 */
	public function definitions(): array {
		if ( null !== $this->definitions ) {
			return $this->definitions;
		}

		// Translations may only load from `init` on. Capability checks run earlier
		// (e.g. the lock-out guard on `user_has_cap`), so before `init` the labels are
		// the keys and nothing is cached: translating here would recurse through
		// `_load_textdomain_just_in_time()` back into capability checks.
		$translated  = did_action( 'init' ) > 0;
		$labels      = $translated ? self::labels() : array();
		$definitions = array();

		foreach ( self::DEFAULTS as $cap => $default ) {
			$definitions[ $cap ] = array(
				'label'    => $labels[ $cap ] ?? $cap,
				'module'   => $default[0],
				'defaults' => $default[1],
			);
		}

		/**
		 * Filters the `eorb_*` capability registry (cap => [label, module, defaults]).
		 *
		 * @param array<string, array{label: string, module: string, defaults: list<string>}> $definitions Registry.
		 */
		$filtered = self::untrusted( apply_filters( 'eorb_capabilities', $definitions ) );

		$definitions = is_array( $filtered ) ? self::clean( $filtered ) : $definitions;

		if ( $translated ) {
			$this->definitions = $definitions;
		}

		return $definitions;
	}

	/**
	 * Capability names only.
	 *
	 * @return list<string>
	 */
	public function keys(): array {
		return array_keys( $this->definitions() );
	}

	/**
	 * Whether a capability is one of ours.
	 *
	 * @param string $cap Capability name.
	 */
	public function has( string $cap ): bool {
		return isset( $this->definitions()[ $cap ] );
	}

	/**
	 * Default grants by role: role => capabilities. Administrators always hold every capability.
	 * Filtered through `eorb_default_role_grants`.
	 *
	 * @return array<string, list<string>>
	 */
	public function default_grants(): array {
		if ( null !== $this->grants ) {
			return $this->grants;
		}

		$grants = array();
		foreach ( $this->definitions() as $cap => $definition ) {
			foreach ( $definition['defaults'] as $role ) {
				$grants[ $role ][] = $cap;
			}
		}
		$grants['administrator'] = $this->keys();

		/**
		 * Filters the default role grants (role => list of `eorb_*` capabilities).
		 *
		 * @param array<string, list<string>> $grants Grants.
		 */
		$filtered = self::untrusted( apply_filters( 'eorb_default_role_grants', $grants ) );

		$clean = array();
		foreach ( is_array( $filtered ) ? $filtered : $grants as $role => $caps ) {
			if ( ! is_string( $role ) || ! is_array( $caps ) ) {
				continue;
			}
			$clean[ $role ] = array_values( array_intersect( $this->keys(), array_map( 'strval', $caps ) ) );
		}
		$clean['administrator'] = $this->keys();

		$this->grants = $clean;

		return $this->grants;
	}

	/**
	 * Roles that get a capability by default.
	 *
	 * @param string $cap Capability name.
	 * @return list<string>
	 */
	public function roles_for( string $cap ): array {
		$roles = array();
		foreach ( $this->default_grants() as $role => $caps ) {
			if ( in_array( $cap, $caps, true ) ) {
				$roles[] = $role;
			}
		}

		return $roles;
	}

	/**
	 * Core WordPress capabilities the Approver role is created with (R10). No `publish_posts`.
	 *
	 * @return array<string, bool>
	 */
	public static function approver_base_caps(): array {
		return array(
			'read'               => true,
			'edit_posts'         => true,
			'edit_others_posts'  => true,
			'read_private_posts' => true,
			// No `upload_files` key at all: an explicit false would take the right away from an
			// administrator who also holds this role, because WordPress merges role caps (R176).
		);
	}

	/**
	 * Lock-out guard on `user_has_cap`: anyone with `manage_options` holds every `eorb_*`
	 * capability, so an edited role can never lock the site out (capabilities.md §2, EO-SET-003).
	 *
	 * @param array<string, bool> $allcaps The user's capabilities.
	 * @return array<string, bool>
	 */
	public function grant_all_to_site_admins( array $allcaps ): array {
		if ( empty( $allcaps['manage_options'] ) ) {
			return $allcaps;
		}

		foreach ( $this->keys() as $cap ) {
			$allcaps[ $cap ] = true;
		}

		return $allcaps;
	}

	/**
	 * Forget the built registry, so filters are read again. Tests and Pro use this.
	 */
	public function flush(): void {
		$this->definitions = null;
		$this->grants      = null;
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
	 * Keep only well-formed `eorb_*` entries from a filtered registry.
	 *
	 * @param array<mixed> $definitions Filtered registry.
	 * @return array<string, CapDefinition>
	 */
	private static function clean( array $definitions ): array {
		$clean = array();
		foreach ( $definitions as $cap => $definition ) {
			if ( ! is_string( $cap ) || ! str_starts_with( $cap, 'eorb_' ) || ! is_array( $definition ) ) {
				continue;
			}
			$defaults      = isset( $definition['defaults'] ) && is_array( $definition['defaults'] ) ? $definition['defaults'] : array();
			$clean[ $cap ] = array(
				'label'    => isset( $definition['label'] ) ? (string) $definition['label'] : $cap,
				'module'   => isset( $definition['module'] ) ? (string) $definition['module'] : 'core',
				'defaults' => array_values( array_map( 'strval', $defaults ) ),
			);
		}

		return $clean;
	}

	/**
	 * UI labels (capabilities.md §1, R561): the one source for every screen that names a
	 * capability (Settings › Users & roles via `GET /roles`, error messages). Plain words
	 * from ux-guidelines.md §3: no "gate", "detach", "workflow" or "module".
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'eorb_view_plan'           => __( 'See the plan and tasks', 'editorialorbit' ),
			'eorb_view_timeline'       => __( 'See the timeline', 'editorialorbit' ),
			'eorb_create_tasks'        => __( 'Create and write tasks', 'editorialorbit' ),
			'eorb_edit_all_tasks'      => __( 'Edit anyone’s tasks', 'editorialorbit' ),
			'eorb_manage_campaigns'    => __( 'Create and edit campaigns', 'editorialorbit' ),
			'eorb_approve'             => __( 'Approve tasks or ask for changes', 'editorialorbit' ),
			'eorb_publish'             => __( 'Schedule and publish approved tasks', 'editorialorbit' ),
			'eorb_override_gate'       => __( 'Publish without approval (emergencies)', 'editorialorbit' ),
			'eorb_detach_post'         => __( 'Move a post out of EditorialOrbit (Edit in WordPress instead)', 'editorialorbit' ),
			'eorb_manage_workflows'    => __( 'Set up steps', 'editorialorbit' ),
			'eorb_delete_comments'     => __( 'Delete anyone’s comments', 'editorialorbit' ),
			'eorb_manage_library'      => __( 'Manage the library', 'editorialorbit' ),
			'eorb_manage_collections'  => __( 'Manage library collections', 'editorialorbit' ),
			'eorb_archive_assets'      => __( 'Archive library files', 'editorialorbit' ),
			'eorb_view_analytics'      => __( 'See reports', 'editorialorbit' ),
			'eorb_use_ai'              => __( 'Use AI', 'editorialorbit' ),
			'eorb_view_activity'       => __( 'See history', 'editorialorbit' ),
			'eorb_manage_settings'     => __( 'Change settings', 'editorialorbit' ),
			'eorb_manage_integrations' => __( 'Connect sites, storage and other services', 'editorialorbit' ),
			'eorb_manage_sso'          => __( 'Set up single sign-on', 'editorialorbit' ),
			'eorb_manage_sign_in'      => __( 'Change sign-in rules', 'editorialorbit' ),
			'eorb_use_agents'          => __( 'Connect AI agents', 'editorialorbit' ),
			'eorb_manage_redirects'    => __( 'Manage redirects', 'editorialorbit' ),
		);
	}
}
