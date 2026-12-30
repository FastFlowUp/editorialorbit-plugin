<?php
/**
 * The onboarding wizard's state (SCR-CORE-01, EO-CORE-012): which steps are done or skipped,
 * whether setup finished, the Home setup checklist and the one redirect after activation.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Onboarding;

use Closure;
use EditorialOrbit\Modules\ConnectedSite\SiteMode;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the site-wide state in the option `eorb_onboarding`
 * (`{completed_at, steps:{key:{done,skipped}}, checklist_dismissed}`, settings-schema §1) and
 * where each admin left the wizard in the user option `eorb_onboarding_state` (`{current}`,
 * data-model §5). The wizard saves the settings themselves through the Settings routes
 * (`PUT /modules`, `PUT /settings/{tab}`, `PUT /workflows/{id}`, `POST /tasks`), so the same
 * validation and activity entries apply (EO-CORE-012); this class only keeps the progress.
 */
final class OnboardingService {

	public const OPTION = 'eorb_onboarding';

	public const USER_KEY = 'eorb_onboarding_state';

	/**
	 * One-shot flag set on a first single-site activation (Activator): the next admin page an
	 * administrator opens goes to the wizard.
	 */
	public const REDIRECT_TRANSIENT = 'eorb_onboarding_redirect';

	public const PAGE = 'eorb-welcome';

	/**
	 * Wizard steps in order (rest-api.md `GET /onboarding`). `team` is "Invite your team"
	 * (R258), after Review steps.
	 */
	public const STEPS = array( 'site_mode', 'modules', 'statuses_roles', 'workflow', 'team', 'service_keys', 'first_task' );

	/**
	 * User meta naming who invited a person. The same key the sign-in invite flow writes
	 * (`InviteFlow::META_INVITED_BY`); TeamInvites writes it too, so it holds with Sign-in off.
	 */
	public const INVITED_META = 'eorb_invited_by';

	/**
	 * `( string $module ): bool`: whether a module is running.
	 *
	 * @var Closure
	 */
	private Closure $is_effective;

	/**
	 * `(): bool`: whether the current person may create accounts (the Invite step).
	 *
	 * @var Closure
	 */
	private Closure $can_invite;

	/**
	 * `(): bool`: whether anyone was invited to the site (Home's "Invite your team").
	 *
	 * @var Closure
	 */
	private Closure $has_invited;

	/**
	 * Build the service.
	 *
	 * @param Closure      $is_effective `( string $module ): bool`.
	 * @param Closure|null $can_invite   `(): bool`; defaults to `current_user_can( 'create_users' )`.
	 * @param Closure|null $has_invited  `(): bool`; defaults to someone having INVITED_META.
	 */
	public function __construct( Closure $is_effective, ?Closure $can_invite = null, ?Closure $has_invited = null ) {
		$this->is_effective = $is_effective;
		$this->can_invite   = $can_invite ?? static fn(): bool => current_user_can( 'create_users' );
		$this->has_invited  = $has_invited ?? Closure::fromCallable( array( self::class, 'someone_invited' ) );
	}

	/**
	 * Whether at least one person on this site was invited (wizard or Users › Add New).
	 */
	public static function someone_invited(): bool {
		$found = get_users(
			array(
				'meta_key'    => self::INVITED_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one row, only for Home's checklist.
				'number'      => 1,
				'fields'      => 'ID',
				'count_total' => false,
			)
		);

		return array() !== $found;
	}

	/**
	 * Whether a step can be used on this site: the keys step only when a module that takes
	 * keys (storage, AI, analytics) is on; the steps of modules that are off are unavailable.
	 *
	 * @param string $key Step key.
	 */
	public function is_available( string $key ): bool {
		switch ( $key ) {
			case 'site_mode':
				// "This is the main site" / "Connect this site to a main site" (EO-HUB-007).
				return current_user_can( 'manage_options' );
			case 'workflow':
				return (bool) ( $this->is_effective )( 'workflows' );
			case 'team':
				return (bool) ( $this->can_invite )();
			case 'service_keys':
				foreach ( array( 'storage', 'ai', 'analytics' ) as $module ) {
					if ( ( $this->is_effective )( $module ) ) {
						return true;
					}
				}
				return false;
			case 'first_task':
				return (bool) ( $this->is_effective )( 'plan' );
			default:
				return in_array( $key, self::STEPS, true );
		}
	}

	/**
	 * The stored state with every key present.
	 *
	 * @return array{completed_at: string|null, steps: array<string, array{done: bool, skipped: bool}>, checklist_dismissed: bool}
	 */
	public function stored(): array {
		$raw   = get_option( self::OPTION, array() );
		$raw   = is_array( $raw ) ? $raw : array();
		$steps = array();
		$saved = isset( $raw['steps'] ) && is_array( $raw['steps'] ) ? $raw['steps'] : array();

		foreach ( self::STEPS as $key ) {
			$step          = isset( $saved[ $key ] ) && is_array( $saved[ $key ] ) ? $saved[ $key ] : array();
			$steps[ $key ] = array(
				'done'    => ! empty( $step['done'] ),
				'skipped' => empty( $step['done'] ) && ! empty( $step['skipped'] ),
			);
		}

		// The site mode counts as done once someone chose it, in the wizard or by upgrading
		// from the old Connector plugin (M7-T09).
		if ( SiteMode::chosen() ) {
			$steps['site_mode'] = array(
				'done'    => true,
				'skipped' => false,
			);
		}

		$completed = isset( $raw['completed_at'] ) && is_string( $raw['completed_at'] ) && '' !== $raw['completed_at'] ? $raw['completed_at'] : null;

		return array(
			'completed_at'        => $completed,
			'steps'               => $steps,
			'checklist_dismissed' => ! empty( $raw['checklist_dismissed'] ),
		);
	}

	/**
	 * Whether setup was finished or closed.
	 */
	public function is_completed(): bool {
		return null !== $this->stored()['completed_at'];
	}

	/**
	 * The `GET /onboarding` shape for a user.
	 *
	 * @param int $user_id User.
	 * @return array{completed: bool, completed_at: string|null, dismissed_checklist: bool, current: string|null, steps: list<array{key: string, done: bool, skipped: bool, available: bool}>}
	 */
	public function state( int $user_id ): array {
		$stored = $this->stored();
		$steps  = array();

		foreach ( self::STEPS as $key ) {
			$steps[] = array(
				'key'       => $key,
				'done'      => $stored['steps'][ $key ]['done'],
				'skipped'   => $stored['steps'][ $key ]['skipped'],
				'available' => $this->is_available( $key ),
			);
		}

		return array(
			'completed'           => null !== $stored['completed_at'],
			'completed_at'        => $stored['completed_at'],
			'dismissed_checklist' => $stored['checklist_dismissed'],
			'current'             => $this->current( $user_id, $stored ),
			'steps'               => $steps,
		);
	}

	/**
	 * Mark one step done or skipped and remember the next step for this user.
	 *
	 * @param string $key     Step key (available).
	 * @param string $status  `done` or `skipped`.
	 * @param int    $user_id User.
	 */
	public function mark( string $key, string $status, int $user_id ): void {
		$stored = $this->stored();

		// A step done once stays done when it is skipped on a later run.
		$done                    = 'done' === $status || $stored['steps'][ $key ]['done'];
		$stored['steps'][ $key ] = array(
			'done'    => $done,
			'skipped' => ! $done,
		);
		$this->save( $stored );

		$this->remember( $user_id, $this->next_after( $key ) );
	}

	/**
	 * Finish or close setup (`POST /onboarding/complete`). Steps in `$skipped` that aren't
	 * done are marked skipped; nothing else is saved for them.
	 *
	 * @param array<int, string> $skipped Step keys to mark skipped.
	 * @phpstan-param list<string> $skipped
	 * @param bool|null          $dismiss Dismiss (true) or bring back (false) the Home checklist; null keeps it.
	 * @param int                $user_id User.
	 */
	public function complete( array $skipped, ?bool $dismiss, int $user_id ): void {
		$stored = $this->stored();

		foreach ( $skipped as $key ) {
			if ( isset( $stored['steps'][ $key ] ) && ! $stored['steps'][ $key ]['done'] ) {
				$stored['steps'][ $key ]['skipped'] = true;
			}
		}

		if ( null === $stored['completed_at'] ) {
			$stored['completed_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		if ( null !== $dismiss ) {
			$stored['checklist_dismissed'] = $dismiss;
		}

		$this->save( $stored );
		delete_user_option( $user_id, self::USER_KEY );
		delete_transient( self::REDIRECT_TRANSIENT );
	}

	/**
	 * Run setup again (`POST /onboarding/reset`): the wizard opens at step 1 with the saved
	 * settings prefilled. Done steps stay done; skips and the checklist dismissal are cleared.
	 *
	 * @param int $user_id User.
	 */
	public function reset( int $user_id ): void {
		$stored = $this->stored();

		foreach ( $stored['steps'] as $key => $step ) {
			$stored['steps'][ $key ]['skipped'] = false;
		}
		$stored['completed_at']        = null;
		$stored['checklist_dismissed'] = false;

		$this->save( $stored );
		delete_user_option( $user_id, self::USER_KEY );
	}

	/**
	 * Home's `setup_checklist` (rest-api.md `GET /home`, SCR-CORE-05): the available wizard
	 * steps, each done or not. "Invite your team" (`team`) is always listed and counts as done
	 * once someone is invited, from the wizard or Users › Add New (R258). Null for people who
	 * can't manage settings, so they never see it (TC-CORE-012f).
	 *
	 * @param int $user_id User.
	 * @return array{dismissed: bool, completed: bool, done: int, total: int, items: list<array{key: string, done: bool, skipped: bool}>}|null
	 */
	public function checklist( int $user_id ): ?array {
		if ( ! user_can( $user_id, 'eorb_manage_settings' ) ) {
			return null;
		}

		$stored = $this->stored();
		$items  = array();

		foreach ( self::STEPS as $key ) {
			if ( 'site_mode' === $key ) {
				continue; // Asked once by the wizard, never a Home checklist item.
			}
			if ( 'team' === $key ) {
				$done    = $stored['steps']['team']['done'] || (bool) ( $this->has_invited )();
				$items[] = array(
					'key'     => 'team',
					'done'    => $done,
					'skipped' => ! $done && $stored['steps']['team']['skipped'],
				);
				continue;
			}
			if ( ! $this->is_available( $key ) ) {
				continue;
			}
			$items[] = array(
				'key'     => $key,
				'done'    => $stored['steps'][ $key ]['done'],
				'skipped' => $stored['steps'][ $key ]['skipped'],
			);
		}

		$done = count( array_filter( $items, static fn( array $item ): bool => $item['done'] ) );

		return array(
			'dismissed' => $stored['checklist_dismissed'],
			'completed' => null !== $stored['completed_at'],
			'done'      => $done,
			'total'     => count( $items ),
			'items'     => $items,
		);
	}

	/**
	 * Remember a first activation so the next admin page opens the wizard once. Only when an
	 * administrator activates this plugin alone in wp-admin: never network-wide, in bulk or from
	 * WP-CLI, and never again once the wizard was offered or setup was finished (Guideline 11).
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function remember_activation( bool $network_wide ): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- only whether the Plugins screen activates several; WordPress checked the request.
		$bulk = isset( $_POST['checked'] ) || isset( $_GET['activate-multi'] );
		if ( $network_wide || $bulk || ( defined( 'WP_CLI' ) && WP_CLI ) || false !== get_option( self::OPTION ) ) {
			return;
		}

		set_transient( self::REDIRECT_TRANSIENT, 1, DAY_IN_SECONDS );
	}

	/**
	 * Where the activation redirect goes, or null when it shouldn't happen.
	 *
	 * @param bool                  $pending   The activation flag is set.
	 * @param bool                  $can       The user can manage settings.
	 * @param bool                  $completed Setup already finished.
	 * @param array<string, string> $query     Current `$_GET`.
	 * @param bool                  $special   AJAX, network admin, a cron or a CLI request.
	 */
	public static function redirect_target( bool $pending, bool $can, bool $completed, array $query, bool $special ): ?string {
		if ( ! $pending || ! $can || $completed || $special ) {
			return null;
		}

		// Bulk activation (plugins.php?activate-multi=true) never redirects; the wizard is already open.
		if ( isset( $query['activate-multi'] ) || self::PAGE === ( $query['page'] ?? '' ) ) {
			return null;
		}

		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * `admin_init`: send an administrator to the wizard once after the first activation.
	 * The flag is cleared the first time an administrator opens wp-admin, whether or not
	 * the redirect happens (bulk activation, setup already finished).
	 */
	public function maybe_redirect(): void {
		$pending = (bool) get_transient( self::REDIRECT_TRANSIENT );
		if ( ! $pending ) {
			return;
		}

		// A form post (admin-post.php, or any request that isn't GET) is never sent to the wizard:
		// the redirect would drop what it posted. The flag waits for the next page view (R989).
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$posting = 'GET' !== $method || 'admin-post.php' === ( $GLOBALS['pagenow'] ?? '' );
		$special = $posting || wp_doing_ajax() || wp_doing_cron() || is_network_admin() || ( defined( 'WP_CLI' ) && WP_CLI );
		$can     = current_user_can( 'eorb_manage_settings' );
		if ( $special || ! $can ) {
			return;
		}

		delete_transient( self::REDIRECT_TRANSIENT );
		if ( false === get_option( self::OPTION ) ) {
			$this->save( $this->stored() ); // Offered: activating again doesn't redirect again.
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect of a GET URL.
		$query = array();
		foreach ( array( 'activate-multi', 'page' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$query[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$target = self::redirect_target( $pending, $can, $this->is_completed(), $query, $special );
		if ( null !== $target ) {
			wp_safe_redirect( $target );
			exit;
		}
	}

	/**
	 * Where this user resumes: the remembered step while it is still open and available,
	 * else the first available step that is neither done nor skipped. Null when all are.
	 *
	 * @param int                                                                                      $user_id User.
	 * @param array{steps: array<string, array{done: bool, skipped: bool}>, completed_at: string|null} $stored  State.
	 */
	private function current( int $user_id, array $stored ): ?string {
		$raw    = get_user_option( self::USER_KEY, $user_id );
		$saved  = is_string( $raw ) ? Json::decode_or( $raw, array() ) : array();
		$picked = is_array( $saved ) && isset( $saved['current'] ) && is_string( $saved['current'] ) ? $saved['current'] : '';

		if ( in_array( $picked, self::STEPS, true ) && $this->is_available( $picked ) ) {
			return $picked;
		}

		foreach ( self::STEPS as $key ) {
			if ( $this->is_available( $key ) && ! $stored['steps'][ $key ]['done'] && ! $stored['steps'][ $key ]['skipped'] ) {
				return $key;
			}
		}

		return null;
	}

	/**
	 * The next available step after a key, or null after the last.
	 *
	 * @param string $key Step key.
	 */
	private function next_after( string $key ): ?string {
		$index = array_search( $key, self::STEPS, true );
		if ( false === $index ) {
			return null;
		}

		foreach ( array_slice( self::STEPS, (int) $index + 1 ) as $next ) {
			if ( $this->is_available( $next ) ) {
				return $next;
			}
		}

		return null;
	}

	/**
	 * Remember the step a user is on (null forgets it).
	 *
	 * @param int         $user_id User.
	 * @param string|null $key     Step key.
	 */
	private function remember( int $user_id, ?string $key ): void {
		if ( null === $key ) {
			delete_user_option( $user_id, self::USER_KEY );
			return;
		}

		update_user_option( $user_id, self::USER_KEY, Json::encode( array( 'current' => $key ) ) );
	}

	/**
	 * Save the option (not autoloaded: only the wizard, Home and admin_init's flag read it).
	 *
	 * @param array{completed_at: string|null, steps: array<string, array{done: bool, skipped: bool}>, checklist_dismissed: bool} $state State.
	 */
	private function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}
}
