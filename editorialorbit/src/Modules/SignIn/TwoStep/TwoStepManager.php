<?php
/**
 * Two-step verification for one account: set-up, check, backup codes, turn off and reset.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\TwoStep;

use EditorialOrbit\Core\Auth\AuthEvents;
use EditorialOrbit\Core\Auth\AuthSettings;
use EditorialOrbit\Core\Auth\Conflicts\ConflictDetector;
use EditorialOrbit\Modules\SignIn\Mail\AccountNotice;
use EditorialOrbit\Modules\SignIn\Mail\AuthEmail;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_Session_Tokens;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * One place for the rules shared by the profile REST routes, the sign-in pages, the Users row
 * action and WP-CLI (EO-AUTH-016…019). While Wordfence, Two Factor or another two-step plugin is
 * active, EditorialOrbit's two-step is off: no set-up, no check and no role rule (EO-AUTH-020).
 */
class TwoStepManager {

	/**
	 * User meta: backup codes left after the last backup-code sign-in (wp-admin banner).
	 */
	public const META_BACKUP_NOTICE = 'eorb_two_step_backup_notice';

	/**
	 * Two-step data.
	 *
	 * @var TwoStepStore
	 */
	private TwoStepStore $store;

	/**
	 * Remembered devices.
	 *
	 * @var DeviceTrust
	 */
	private DeviceTrust $devices;

	/**
	 * Role rule.
	 *
	 * @var RoleRequirement
	 */
	private RoleRequirement $roles;

	/**
	 * Other sign-in plugins.
	 *
	 * @var ConflictDetector
	 */
	private ConflictDetector $conflicts;

	/**
	 * Settings.
	 *
	 * @var AuthSettings
	 */
	private AuthSettings $settings;

	/**
	 * Activity log events.
	 *
	 * @var AuthEvents
	 */
	private AuthEvents $events;

	/**
	 * Build it.
	 *
	 * @param TwoStepStore     $store     Two-step data.
	 * @param DeviceTrust      $devices   Remembered devices.
	 * @param RoleRequirement  $roles     Role rule.
	 * @param ConflictDetector $conflicts Other sign-in plugins.
	 * @param AuthSettings     $settings  Settings.
	 * @param AuthEvents       $events    Activity log events.
	 */
	public function __construct( TwoStepStore $store, DeviceTrust $devices, RoleRequirement $roles, ConflictDetector $conflicts, AuthSettings $settings, AuthEvents $events ) {
		$this->store     = $store;
		$this->devices   = $devices;
		$this->roles     = $roles;
		$this->conflicts = $conflicts;
		$this->settings  = $settings;
		$this->events    = $events;
	}

	/**
	 * The data store.
	 */
	public function store(): TwoStepStore {
		return $this->store;
	}

	/**
	 * Remembered devices.
	 */
	public function devices(): DeviceTrust {
		return $this->devices;
	}

	/**
	 * The role rule.
	 */
	public function roles(): RoleRequirement {
		return $this->roles;
	}

	/**
	 * The plugin that handles two-step instead, or null.
	 */
	public function deferred_to(): ?string {
		return $this->conflicts->handled_by( 'two_step' );
	}

	/**
	 * Whether EditorialOrbit's two-step runs on this site.
	 */
	public function active(): bool {
		return null === $this->deferred_to();
	}

	/**
	 * Whether two-step is on for an account (and EditorialOrbit handles it).
	 *
	 * @param int $user_id User ID.
	 */
	public function enabled( int $user_id ): bool {
		return $this->active() && $this->store->is_enabled( $user_id );
	}

	/**
	 * Whether a sign-in by this method needs the code now (EO-AUTH-017).
	 *
	 * @param WP_User $user   The person.
	 * @param string  $method `password`, `link`, `google`, `microsoft`, `emergency`.
	 */
	public function needs_challenge( WP_User $user, string $method ): bool {
		if ( ! $this->active() || ! $this->store->is_enabled( $user->ID ) ) {
			return false;
		}
		if ( in_array( $method, array( 'google', 'microsoft' ), true ) && ! $this->settings->two_step_after_provider() ) {
			return false;
		}

		/**
		 * Force or skip two-step for a user (auth.md §14). Forcing only works for people who set it up.
		 *
		 * @param bool    $required Whether to ask for the code.
		 * @param WP_User $user     The person.
		 */
		if ( ! apply_filters( 'eorb_auth_two_step_required', true, $user ) ) {
			return false;
		}

		return ! ( $this->settings->two_step_remember_devices() && $this->devices->is_trusted( $user->ID ) );
	}

	/**
	 * A refusal while another plugin handles two-step (`409 eorb_two_step_deferred`).
	 */
	public function deferred_error(): ?WP_Error {
		$plugin = $this->deferred_to();
		if ( null === $plugin ) {
			return null;
		}

		return new WP_Error(
			'eorb_two_step_deferred',
			/* translators: %s: plugin name. */
			sprintf( __( 'Two-step verification is handled by %s.', 'editorialorbit' ), $plugin ),
			array(
				'status'     => 409,
				'handled_by' => $plugin,
			)
		);
	}

	/**
	 * The account's two-step state (`GET /me/two-step`).
	 *
	 * @param WP_User $user The person.
	 * @return array<string, mixed>
	 */
	public function status( WP_User $user ): array {
		$enabled  = $this->store->is_enabled( $user->ID );
		$required = $this->roles->applies( $user );

		return array(
			'handled_by'       => $this->deferred_to(),
			'enabled'          => $enabled && $this->active(),
			'enabled_at'       => $enabled ? Dates::to_iso( $this->store->enabled_at( $user->ID ) ) : null,
			'backup_left'      => $enabled ? $this->store->backup_left( $user->ID ) : 0,
			'backup_total'     => BackupCodes::COUNT,
			'devices'          => $enabled ? array_map(
				static fn( array $device ): array => array(
					'label'   => $device['label'],
					'created' => gmdate( 'Y-m-d\TH:i:s\Z', $device['created'] ),
					'expires' => gmdate( 'Y-m-d\TH:i:s\Z', $device['expires'] ),
				),
				$this->devices->list( $user->ID )
			) : array(),
			'required'         => $required,
			'can_turn_off'     => $enabled && ! $required,
			'grace_days_left'  => $required && ! $enabled ? $this->roles->days_left( $user ) : null,
			'remember_devices' => $this->settings->two_step_remember_devices(),
		);
	}

	/**
	 * Start the set-up: QR code (inline SVG) and the key in groups of four (EO-AUTH-016).
	 *
	 * @param WP_User $user The person.
	 * @return array{qr_svg: string, key_groups: list<string>, account: string, expires_at: string}|WP_Error
	 */
	public function start_setup( WP_User $user ) {
		$deferred = $this->deferred_error();
		if ( null !== $deferred ) {
			return $deferred;
		}
		if ( $this->store->is_enabled( $user->ID ) ) {
			return new WP_Error( 'eorb_two_step_already_on', __( 'Two-step verification is already on.', 'editorialorbit' ), array( 'status' => 409 ) );
		}

		$started = $this->store->start_setup( $user->ID );

		return self::setup_view( $user, $started['key'], $started['expires'] );
	}

	/**
	 * The set-up for the pending key (after a wrong first code), or a new one.
	 *
	 * @param WP_User $user The person.
	 * @return array{qr_svg: string, key_groups: list<string>, account: string, expires_at: string}|WP_Error
	 */
	public function pending_setup( WP_User $user ) {
		$pending = $this->store->pending( $user->ID );
		$data    = $this->store->get( $user->ID );
		if ( null === $pending['key'] || ! isset( $data['pending']['expires'] ) ) {
			return $this->start_setup( $user );
		}

		return self::setup_view( $user, $pending['key'], (int) $data['pending']['expires'] );
	}

	/**
	 * QR code, grouped key and account name for a key.
	 *
	 * @param WP_User $user    The person.
	 * @param string  $key     Raw key.
	 * @param int     $expires Unix time the set-up ends.
	 * @return array{qr_svg: string, key_groups: list<string>, account: string, expires_at: string}
	 */
	private static function setup_view( WP_User $user, string $key, int $expires ): array {
		$encoded = Base32::encode( $key );
		$site    = AuthEmail::site_name();
		$account = (string) $user->user_email;
		$qr      = new QrSvg( Totp::uri( $site, $account, $encoded ) );

		return array(
			'qr_svg'     => $qr->svg( __( 'QR code for your authenticator app', 'editorialorbit' ) ),
			'key_groups' => Base32::groups( $encoded ),
			/* translators: 1: site name, 2: email address. */
			'account'    => sprintf( __( '%1$s: %2$s', 'editorialorbit' ), $site, $account ),
			'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $expires ),
		);
	}

	/**
	 * Turn on with the first code; returns the 10 backup codes (shown once).
	 *
	 * @param WP_User $user  The person.
	 * @param string  $typed The code.
	 * @return list<string>|WP_Error `400 eorb_code_wrong`, `410 eorb_setup_expired`, `409 eorb_setup_missing`.
	 */
	public function confirm( WP_User $user, string $typed ) {
		$deferred = $this->deferred_error();
		if ( null !== $deferred ) {
			return $deferred;
		}

		$pending = $this->store->pending( $user->ID );
		if ( $pending['expired'] ) {
			return new WP_Error( 'eorb_setup_expired', __( 'This set-up took too long. Start again to get a new QR code.', 'editorialorbit' ), array( 'status' => 410 ) );
		}
		if ( null === $pending['key'] ) {
			return new WP_Error( 'eorb_setup_missing', __( 'Start the set-up first.', 'editorialorbit' ), array( 'status' => 409 ) );
		}

		$check = Totp::verify( $pending['key'], $typed, $this->store->now() );
		if ( null === $check['step'] ) {
			return new WP_Error( 'eorb_code_wrong', self::wrong_code_setup(), array( 'status' => 400 ) );
		}

		$codes = $this->store->enable( $user->ID, $pending['key'], $check['step'] );
		$this->events->log( 'auth.two_step_enabled', array(), $user->ID, $user->ID );

		return $codes;
	}

	/**
	 * Check a code at sign-in or before a sensitive change.
	 *
	 * @param WP_User $user   The person.
	 * @param string  $typed  What was typed.
	 * @param bool    $backup Whether a backup code was typed.
	 * @return string `ok`, `code_wrong` or `code_reused`.
	 */
	public function verify( WP_User $user, string $typed, bool $backup ): string {
		if ( $backup || ( BackupCodes::looks_like( $typed ) && 6 !== strlen( Totp::clean( $typed ) ) ) ) {
			if ( ! $this->store->use_backup( $user->ID, $typed ) ) {
				return 'code_wrong';
			}
			$left = $this->store->backup_left( $user->ID );
			update_user_meta( $user->ID, self::META_BACKUP_NOTICE, $left );
			$this->events->log( 'auth.backup_code_used', array( 'left' => $left ), $user->ID, $user->ID );

			return 'ok';
		}

		return $this->store->check_code( $user->ID, $typed );
	}

	/**
	 * Turn off with a current code or a backup code (EO-AUTH-016).
	 *
	 * @param WP_User $user  The person.
	 * @param string  $typed Code.
	 * @return true|WP_Error `403 eorb_two_step_required_for_role`, `400 eorb_code_wrong`.
	 */
	public function turn_off( WP_User $user, string $typed ) {
		$deferred = $this->deferred_error();
		if ( null !== $deferred ) {
			return $deferred;
		}
		if ( ! $this->store->is_enabled( $user->ID ) ) {
			return true;
		}
		if ( $this->roles->applies( $user ) ) {
			return new WP_Error( 'eorb_two_step_required_for_role', __( 'Two-step verification is required for your role, so it can\'t be turned off.', 'editorialorbit' ), array( 'status' => 403 ) );
		}
		if ( 'ok' !== $this->verify( $user, $typed, false ) ) {
			return new WP_Error( 'eorb_code_wrong', __( 'That code didn\'t work. Try the newest code or a backup code.', 'editorialorbit' ), array( 'status' => 400 ) );
		}

		$this->wipe( $user->ID );
		$this->events->log( 'auth.two_step_disabled', array( 'by' => $user->ID ), $user->ID, $user->ID );
		AccountNotice::two_step_off( $user, null );

		return true;
	}

	/**
	 * An administrator's reset (EO-AUTH-018), or WP-CLI (`$by` 0, actor "WP-CLI").
	 *
	 * @param WP_User $user The person.
	 * @param int     $by   Administrator's user ID, or 0 for WP-CLI.
	 */
	public function reset( WP_User $user, int $by ): void {
		$this->wipe( $user->ID );
		WP_Session_Tokens::get_instance( $user->ID )->destroy_all();

		$admin = $by > 0 ? get_userdata( $by ) : false;
		$meta  = array( 'by' => $by > 0 ? $by : 'WP-CLI' );
		$this->events->log( 'auth.two_step_reset', $meta, $by, $user->ID );

		AccountNotice::two_step_off( $user, $admin instanceof WP_User ? $admin : new WP_User( (object) array( 'display_name' => 'WP-CLI' ) ) );
	}

	/**
	 * New backup codes (the old ones stop working).
	 *
	 * @param WP_User $user The person.
	 * @return list<string>|WP_Error
	 */
	public function new_backup_codes( WP_User $user ) {
		$deferred = $this->deferred_error();
		if ( null !== $deferred ) {
			return $deferred;
		}
		if ( ! $this->store->is_enabled( $user->ID ) ) {
			return new WP_Error( 'eorb_two_step_off', __( 'Turn on two-step verification first.', 'editorialorbit' ), array( 'status' => 409 ) );
		}
		$codes = $this->store->new_backup_codes( $user->ID );
		delete_user_meta( $user->ID, self::META_BACKUP_NOTICE );
		$this->events->log( 'auth.backup_codes_regenerated', array(), $user->ID, $user->ID );

		return $codes;
	}

	/**
	 * Forget every remembered device.
	 *
	 * @param WP_User $user The person.
	 * @param int     $by   Who asked.
	 */
	public function forget_devices( WP_User $user, int $by ): void {
		$this->devices->forget_all( $user->ID );
		$this->events->log( 'auth.devices_forgotten', array( 'by' => $by ), $by, $user->ID );
	}

	/**
	 * Delete the key, codes and devices.
	 *
	 * @param int $user_id User ID.
	 */
	private function wipe( int $user_id ): void {
		$this->store->disable( $user_id );
		$this->devices->forget_all( $user_id );
		delete_user_meta( $user_id, self::META_BACKUP_NOTICE );
	}

	/**
	 * The set-up's wrong-code message.
	 */
	public static function wrong_code_setup(): string {
		return __( 'That code didn\'t work. Check the time on your phone and try the newest code.', 'editorialorbit' );
	}
}
