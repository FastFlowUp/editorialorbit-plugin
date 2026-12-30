<?php
/**
 * Old admin slugs keep working: 302 to the new page (overview.md §7, R43, R44, R48, R51b).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Redirects legacy page slugs and old Settings tab values. The target page
 * runs its own capability check, so a redirect never grants access.
 */
final class LegacyRedirects {

	/**
	 * Legacy slug => [new slug, extra query args].
	 *
	 * @var array<string, array{0: string, 1: array<string, string>}>
	 */
	private const SLUGS = array(
		'eorb-calendar'      => array( 'eorb-plan', array( 'view' => 'calendar' ) ),
		'eorb-board'         => array( 'eorb-plan', array( 'view' => 'board' ) ),
		'eorb-list'          => array( 'eorb-plan', array( 'view' => 'list' ) ),
		'eorb-timeline'      => array( 'eorb-plan', array( 'view' => 'timeline' ) ),
		'eorb-views'         => array( 'eorb-plan', array() ),
		'eorb-my-tasks'      => array( 'eorb-home', array() ),
		'eorb-notifications' => array( 'eorb-home', array() ),
		'eorb-sites'         => array( 'eorb-settings', array( 'tab' => 'sites' ) ),
		'eorb-templates'     => array( 'eorb-settings', array( 'tab' => 'templates' ) ),
		'eorb-import'        => array( 'eorb-settings', array( 'tab' => 'import' ) ),
		'eorb-activity'      => array( 'eorb-settings', array( 'tab' => 'activity' ) ),
	);

	/**
	 * Old Settings `tab` values => new ones (IA §1.3).
	 *
	 * @var array<string, string>
	 */
	private const SETTINGS_TABS = array(
		'workflows' => 'steps',
		'metadata'  => 'fields',
		'hubs'      => 'sites',
	);

	/**
	 * Address arguments a redirect may carry; every other name is dropped.
	 *
	 * @var list<string>
	 */
	private const ARGS = array( 'page', 'tab', 'section', 'view', 'search', 'saved', 'id', 'task', 'post', 'workflow', 'site', 'connection' );

	/**
	 * Plan filter names (`f[status]`, assets/src/common/plan-filters.js). Labels and custom
	 * fields are named by type: `f[label:audience]`, `f[field:target_market]`.
	 *
	 * @var list<string>
	 */
	private const FILTERS = array( 'status', 'post_type', 'assignee', 'author', 'mine', 'created_by_me', 'watched', 'assignee_current_step_only', 'category', 'workflow', 'step', 'site', 'campaign', 'include_sub_campaigns', 'no_campaign', 'dates', 'overdue', 'no_post', 'waiting', 'ai_assisted' );

	/**
	 * Hook into wp-admin. WordPress refuses an unknown page slug while it builds the menu,
	 * before admin_init, so the redirect also runs just before that refusal: on
	 * `wp_admin_page_not_found` (WordPress 7.2+, which answers `404` for a slug nobody
	 * registered) and on `admin_page_access_denied` (earlier versions, `403`).
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_redirect' ), 1 );
		add_action( 'wp_admin_page_not_found', array( $this, 'maybe_redirect' ), 1 );
		add_action( 'admin_page_access_denied', array( $this, 'maybe_redirect' ), 1 );
	}

	/**
	 * Redirect the current request when it uses a legacy slug or tab.
	 */
	public function maybe_redirect(): void {
		$get = array();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect of a GET URL.
		foreach ( self::ARGS as $name ) {
			if ( isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ) {
				$get[ $name ] = sanitize_text_field( wp_unslash( $_GET[ $name ] ) );
			}
		}
		if ( isset( $_GET['f'] ) && is_array( $_GET['f'] ) ) {
			$get['f'] = map_deep( wp_unslash( $_GET['f'] ), 'sanitize_text_field' );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$target = self::target( self::query( $get ) );

		if ( null !== $target ) {
			wp_safe_redirect( $target, 302 );
			exit;
		}
	}

	/**
	 * The query arguments a redirect carries: known names only, with sanitised values. Plan
	 * filters are nested (`f[status]=draft`, R43), so the string values of known filters under
	 * `f` are kept too; any other name or array, and anything deeper, is dropped.
	 *
	 * @param array<mixed> $get Unslashed `$_GET`.
	 * @return array<string, string|array<array-key, string>>
	 */
	public static function query( array $get ): array {
		$query = array();
		foreach ( self::ARGS as $name ) {
			if ( is_string( $get[ $name ] ?? null ) ) {
				$query[ $name ] = sanitize_text_field( $get[ $name ] );
			}
		}
		$filters = array();
		foreach ( is_array( $get['f'] ?? null ) ? $get['f'] : array() as $name => $value ) {
			if ( is_string( $value ) && self::is_filter( (string) $name ) ) {
				$filters[ (string) $name ] = sanitize_text_field( $value );
			}
		}
		if ( array() !== $filters ) {
			$query['f'] = $filters;
		}
		return $query;
	}

	/**
	 * Whether a name is a Plan filter.
	 *
	 * @param string $name Name under `f`.
	 */
	private static function is_filter( string $name ): bool {
		return in_array( $name, self::FILTERS, true ) || 1 === preg_match( '/^(label|field):[a-z0-9_-]{1,64}$/D', $name );
	}

	/**
	 * Where a legacy request should go, or null when it isn't legacy.
	 *
	 * @param array<string, string|array<array-key, string>> $query Current query arguments (see query()).
	 */
	public static function target( array $query ): ?string {
		$page = is_string( $query['page'] ?? null ) ? $query['page'] : '';
		$tab  = is_string( $query['tab'] ?? null ) ? $query['tab'] : '';

		if ( 'eorb-editor' === $page ) {
			return self::editor_target( $query );
		}

		// The roles grid moved from General to its own page (R51d, EO-SET-017).
		if ( 'eorb-settings' === $page && 'general' === $tab && 'roles' === ( $query['section'] ?? '' ) ) {
			$query['tab'] = 'users';
			unset( $query['section'] );
			return add_query_arg( $query, admin_url( 'admin.php' ) );
		}

		if ( 'eorb-settings' === $page && isset( self::SETTINGS_TABS[ $tab ] ) ) {
			$query['tab'] = self::SETTINGS_TABS[ $tab ];
			return add_query_arg( $query, admin_url( 'admin.php' ) );
		}

		if ( ! isset( self::SLUGS[ $page ] ) ) {
			return null;
		}

		list( $slug, $args ) = self::SLUGS[ $page ];

		return add_query_arg( array_merge( $query, $args, array( 'page' => $slug ) ), admin_url( 'admin.php' ) );
	}

	/**
	 * `eorb-editor` → the task page. A `post` link is resolved to its task once
	 * tasks exist (M1-T23); until then it lands on Home with the "not managed" notice.
	 *
	 * @param array<string, string|array<array-key, string>> $query Current query arguments.
	 */
	private static function editor_target( array $query ): string {
		$task = isset( $query['task'] ) ? absint( $query['task'] ) : 0;

		if ( $task > 0 ) {
			return add_query_arg(
				array(
					'page' => 'eorb-task',
					'id'   => $task,
					'tab'  => 'write',
				),
				admin_url( 'admin.php' )
			);
		}

		return add_query_arg(
			array(
				'page'   => 'eorb-home',
				'notice' => 'not-managed',
			),
			admin_url( 'admin.php' )
		);
	}
}
