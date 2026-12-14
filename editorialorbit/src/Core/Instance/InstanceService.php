<?php
/**
 * The recorded identity of this site and the only writer of `eorb_instance` (EO-CORE-017 …
 * EO-CORE-019, instances.md §1, §3, §6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Support\Dates;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Option `eorb_instance` (autoload, never exported or imported):
 *
 *     Keys: install_id, url, environment, environment_pinned, recorded_at, role (original|copy|moved),
 *     copy_of {install_id, url}|null, safe_mode {on, since, reason, seen_url, seen_environment,
 *     held: list of held actions, restored_at, restored_url}, copy_settings {publishing},
 *     history (≤ 20)
 *
 * After activation only mark_copy(), mark_moved(), use_as_staging() (REST and WP-CLI) and
 * CloneGuard (safe mode on and off, the quiet address-form update) write it. Emails on a copy
 * follow `eorb_settings_general.copy_email` (settings-schema.md), reported as
 * `copy_settings.email`.
 *
 * @phpstan-type Instance array{install_id: string, url: string, environment: string, environment_pinned: bool, recorded_at: string, role: string, copy_of: array{install_id: string, url: string}|null, safe_mode: array{on: bool, since: string|null, reason: string|null, seen_url: string|null, seen_environment: string|null, held: list<array<string, mixed>>, restored_at: string|null, restored_url: string|null}, copy_settings: array{publishing: bool}, history: list<array<string, mixed>>}
 */
class InstanceService {

	public const OPTION = 'eorb_instance';

	public const ROLE_ORIGINAL = 'original';
	public const ROLE_COPY     = 'copy';
	public const ROLE_MOVED    = 'moved';

	public const REASON_URL      = 'url_changed';
	public const REASON_ENV      = 'environment_changed';
	public const REASON_BOTH     = 'both';
	public const REASON_RESTORED = 'address_restored';

	/**
	 * At most this many history entries are kept.
	 */
	public const HISTORY_MAX = 20;

	/**
	 * At most this many held actions are remembered for the release.
	 */
	public const HELD_MAX = 500;

	/**
	 * Address and environment rules.
	 *
	 * @var InstanceIdentity
	 */
	private InstanceIdentity $identity;

	/**
	 * `fn(): ?ActivityLogger`.
	 *
	 * @var Closure
	 */
	private Closure $activity;

	/**
	 * `fn(): ?Notifier`.
	 *
	 * @var Closure
	 */
	private Closure $notifier;

	/**
	 * `fn( string $key ): mixed` reads `eorb_settings_general`; `fn( string $key, mixed $value ): void` writes.
	 *
	 * @var Closure|null
	 */
	private ?Closure $settings;

	/**
	 * Build the service.
	 *
	 * @param InstanceIdentity $identity Address and environment rules.
	 * @param Closure|null     $activity `fn(): ?ActivityLogger`.
	 * @param Closure|null     $notifier `fn(): ?Notifier`.
	 * @param Closure|null     $settings `fn( string $key, mixed ...$value ): mixed` General settings.
	 */
	public function __construct( InstanceIdentity $identity, ?Closure $activity = null, ?Closure $notifier = null, ?Closure $settings = null ) {
		$this->identity = $identity;
		$this->activity = $activity ?? static fn(): ?ActivityLogger => null;
		$this->notifier = $notifier ?? static fn(): ?Notifier => null;
		$this->settings = $settings;
	}

	/**
	 * The rules.
	 */
	public function identity(): InstanceIdentity {
		return $this->identity;
	}

	/**
	 * The stored identity, or null before the first activation.
	 *
	 * @return Instance|null
	 */
	public function get(): ?array {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || ! isset( $stored['install_id'] ) || ! is_string( $stored['install_id'] ) || '' === $stored['install_id'] ) {
			return null;
		}

		return self::shape( $stored );
	}

	/**
	 * The identity, written now at this address if there is none (activation, a new site on a
	 * network, or a site that updated from a version without it). An existing one is kept
	 * (TC-CORE-017f).
	 *
	 * @return Instance
	 */
	public function ensure(): array {
		$current = $this->get();
		if ( null !== $current ) {
			return $current;
		}

		$now      = Dates::now_utc();
		$instance = self::shape(
			array(
				'install_id'  => wp_generate_uuid4(),
				'url'         => $this->identity->current_url(),
				'environment' => $this->detected_environment(),
				'recorded_at' => $now,
				'role'        => self::ROLE_ORIGINAL,
			)
		);
		$instance = self::with_history( $instance, 'recorded', null, $instance['url'], 0 );
		$this->write( $instance );

		return $instance;
	}

	/**
	 * The environment this site is in now: the detected one, unless "Use as staging" pinned
	 * the recorded one at this address (instances.md §2 step 3); the
	 * `eorb_instance_environment` filter has the last word.
	 */
	public function current_environment(): string {
		$environment = $this->identity->detect();
		$instance    = $this->get();
		if ( null !== $instance && $instance['environment_pinned'] && InstanceIdentity::same( $instance['url'], $this->identity->current_url() ) ) {
			$environment = $instance['environment'];
		}

		return $this->filtered( $environment );
	}

	/**
	 * The environment detected now, without a pinned one (what a choice records).
	 */
	public function detected_environment(): string {
		return $this->filtered( $this->identity->detect() );
	}

	/**
	 * Run `eorb_instance_environment`: the last word (instances.md §2).
	 *
	 * @param string $environment The environment so far.
	 */
	private function filtered( string $environment ): string {
		/**
		 * Filters this site's environment: the last word (instances.md §2).
		 *
		 * @param string $environment `production`, `staging`, `development` or `local`.
		 * @param string $host        This site's host.
		 */
		$filtered = apply_filters( 'eorb_instance_environment', $environment, InstanceIdentity::host( $this->identity->current_url() ) );

		return is_string( $filtered ) && in_array( $filtered, InstanceIdentity::ENVIRONMENTS, true ) ? $filtered : $environment;
	}

	/**
	 * Whether safe mode is on.
	 */
	public function in_safe_mode(): bool {
		$instance = $this->get();

		return null !== $instance && $instance['safe_mode']['on'];
	}

	/**
	 * Whether this site was marked as a copy.
	 */
	public function is_copy(): bool {
		$instance = $this->get();

		return null !== $instance && self::ROLE_COPY === $instance['role'];
	}

	/**
	 * Whether EditorialOrbit's publishing is held: safe mode, or a copy that isn't a staging
	 * copy (instances.md §4).
	 */
	public function publishing_held(): bool {
		$instance = $this->get();
		if ( null === $instance ) {
			return false;
		}

		return $instance['safe_mode']['on'] || ( self::ROLE_COPY === $instance['role'] && ! $instance['copy_settings']['publishing'] );
	}

	/**
	 * Whether notification emails may be queued: not on a copy until an admin switches
	 * "Send emails from this copy" on.
	 */
	public function emails_allowed(): bool {
		return ! $this->is_copy() || $this->copy_email();
	}

	/**
	 * Safe mode on (CloneGuard): records what changed, logs `instance.safe_mode_on`, fires
	 * `eorb_safe_mode_changed` and sends the `instance_changed` alert in-app only, once per
	 * change.
	 *
	 * @param string $reason           `url_changed`, `environment_changed` or `both`.
	 * @param string $seen_url         The current identity key.
	 * @param string $seen_environment The current environment.
	 */
	public function turn_on( string $reason, string $seen_url, string $seen_environment ): void {
		$instance = $this->ensure();
		$safe     = $instance['safe_mode'];
		if ( $safe['on'] && $safe['reason'] === $reason && $safe['seen_url'] === $seen_url && $safe['seen_environment'] === $seen_environment ) {
			return;
		}

		$was_on                                    = $safe['on'];
		$instance['safe_mode']['on']               = true;
		$instance['safe_mode']['since']            = $was_on && null !== $safe['since'] ? $safe['since'] : Dates::now_utc();
		$instance['safe_mode']['reason']           = $reason;
		$instance['safe_mode']['seen_url']         = $seen_url;
		$instance['safe_mode']['seen_environment'] = $seen_environment;
		$instance                                  = self::with_history( $instance, 'safe_mode_on', $instance['url'], $seen_url, 0 );
		$this->write( $instance );

		$this->log(
			'instance.safe_mode_on',
			array(
				'meta' => array(
					'reason'               => $reason,
					'recorded_url'         => $instance['url'],
					'recorded_environment' => $instance['environment'],
					'seen_url'             => $seen_url,
					'seen_environment'     => $seen_environment,
				),
			)
		);

		/**
		 * Fires when safe mode turns on or off (instances.md §9).
		 *
		 * @param bool   $on     Whether safe mode is on now.
		 * @param string $reason Why: `url_changed`, `environment_changed`, `both`, `address_restored`, `marked_copy`, `moved`.
		 */
		do_action( 'eorb_safe_mode_changed', true, $reason );

		$this->alert( self::changed_title( $instance, $seen_url, $seen_environment ), true );
	}

	/**
	 * Safe mode off because the address and environment came back by themselves: held work
	 * is released and `instance.safe_mode_off` logged (TC-CORE-018m).
	 */
	public function restore(): void {
		$instance = $this->get();
		if ( null === $instance || ! $instance['safe_mode']['on'] ) {
			return;
		}

		$instance['safe_mode'] = array(
			'held'         => $instance['safe_mode']['held'],
			'restored_at'  => Dates::now_utc(),
			'restored_url' => $instance['url'],
		) + self::safe_off();
		$instance['url']       = $this->identity->current_url();
		$instance              = self::with_history( $instance, 'address_restored', null, $instance['url'], 0 );
		$this->write( $instance );

		$this->log( 'instance.safe_mode_off', array( 'meta' => array( 'reason' => self::REASON_RESTORED ) ) );
		do_action( 'eorb_safe_mode_changed', false, self::REASON_RESTORED );
		ReleaseJob::queue();
	}

	/**
	 * Only the ignored parts of the address changed (scheme, a leading `www.`, a trailing
	 * slash): the recorded address quietly takes the current form (R64d, TC-CORE-018e). An
	 * identity without `url_b64` (recorded before R355) gets it here (R977).
	 */
	public function update_address_form(): void {
		$instance = $this->get();
		$current  = $this->identity->current_url();
		if ( null === $instance ) {
			return;
		}
		if ( $instance['url'] === $current || ! InstanceIdentity::same( $instance['url'], $current ) ) {
			// An identity recorded before R355 has no `url_b64`, so a search-replace copy would
			// rewrite its only address and go unnoticed: add it now, at the original (R977).
			$stored = get_option( self::OPTION, null );
			if ( is_array( $stored ) && ! isset( $stored['url_b64'] ) && InstanceIdentity::same( $instance['url'], $current ) ) {
				$this->write( $instance );
			}
			return;
		}

		$from            = $instance['url'];
		$instance['url'] = $current;
		$this->write( self::with_history( $instance, 'address_form_changed', $from, $current, 0 ) );
	}

	/**
	 * "This is a copy" (EO-CORE-019): a new install ID at this address, the original's
	 * connections removed on this copy only (`eorb_instance_marked`), held publishing and
	 * email jobs cancelled, emails off, publishing paused unless it is a staging copy.
	 *
	 * @param bool   $staging Also "Use it as a staging site".
	 * @param string $source  `rest` or `cli`.
	 * @return Instance
	 * @throws RestError `409 eorb_not_in_safe_mode` when there's nothing to choose; `500` when it couldn't save.
	 */
	public function mark_copy( bool $staging = false, string $source = 'rest' ): array {
		$old = $this->get();
		if ( null === $old || ( ! $old['safe_mode']['on'] && self::ROLE_COPY !== $old['role'] ) ) {
			throw self::not_in_safe_mode( $old ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON.
		}

		$user    = get_current_user_id();
		$current = $this->identity->current_url();
		$env     = $staging ? 'staging' : $this->detected_environment();
		$copy_of = self::ROLE_COPY === $old['role'] && null !== $old['copy_of'] ? $old['copy_of'] : array(
			'install_id' => $old['install_id'],
			'url'        => $old['url'],
		);

		$new                       = $old;
		$new['install_id']         = wp_generate_uuid4();
		$new['url']                = $current;
		$new['environment']        = $env;
		$new['environment_pinned'] = $staging;
		$new['recorded_at']        = Dates::now_utc();
		$new['role']               = self::ROLE_COPY;
		$new['copy_of']            = $copy_of;
		$new['safe_mode']          = self::safe_off();
		$new['copy_settings']      = array( 'publishing' => $staging );
		$new                       = self::with_history( $new, 'marked_copy', $old['url'], $current, $user );

		$this->write_or_fail( $new );

		$cancelled = JobGate::cancel_for_copy();
		$this->set_copy_email( NetworkDefaults::get()['copies_send_email'] );

		$this->log(
			'instance.marked_copy',
			array(
				'source' => $source,
				'before' => array(
					'url'         => $old['url'],
					'environment' => $old['environment'],
				),
				'after'  => array(
					'url'         => $current,
					'environment' => $env,
				),
				'meta'   => array(
					'staging'   => $staging,
					'cancelled' => $cancelled,
				),
			)
		);

		/**
		 * Fires after "This is a copy" or "This is the new home" (instances.md §9). Pro removes
		 * this copy's pairings, keys and license activation on `copy`, and asks connected sites
		 * to approve the new address on `moved`.
		 *
		 * @param string $role `copy` or `moved`.
		 * @param array  $old  The identity before.
		 * @param array  $new  The identity after.
		 */
		do_action( 'eorb_instance_marked', self::ROLE_COPY, $old, $new );
		if ( $old['safe_mode']['on'] ) {
			do_action( 'eorb_safe_mode_changed', false, 'marked_copy' );
		}
		if ( $staging ) {
			ReleaseJob::queue();
		}

		$this->alert(
			sprintf(
				/* translators: 1: the original address, 2: this site's address. */
				__( 'This site was marked as a copy of %1$s. Publishing from %2$s is paused.', 'editorialorbit' ),
				InstanceIdentity::short( $copy_of['url'] ),
				InstanceIdentity::short( $current )
			),
			false
		);

		return $this->get() ?? $new;
	}

	/**
	 * "Use as staging" on a copy: publishing on this site works again, held jobs that stay on
	 * this site run, emails stay as they are (TC-CORE-019e).
	 *
	 * @param string $source `rest` or `cli`.
	 * @return Instance
	 * @throws RestError `409 eorb_not_a_copy`.
	 */
	public function use_as_staging( string $source = 'rest' ): array {
		$old = $this->get();
		if ( null === $old || self::ROLE_COPY !== $old['role'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON.
			throw new RestError( 'eorb_not_a_copy', __( 'This site isn\'t a copy, so there\'s nothing to change.', 'editorialorbit' ), 409 );
		}

		$new                                = $old;
		$new['environment']                 = 'staging';
		$new['environment_pinned']          = true;
		$new['recorded_at']                 = Dates::now_utc();
		$new['copy_settings']['publishing'] = true;
		$new                                = self::with_history( $new, 'use_as_staging', $old['environment'], 'staging', get_current_user_id() );
		$this->write_or_fail( $new );

		$this->log(
			'instance.use_as_staging',
			array(
				'source' => $source,
				'before' => array( 'environment' => $old['environment'] ),
				'after'  => array( 'environment' => 'staging' ),
			)
		);
		ReleaseJob::queue();

		return $this->get() ?? $new;
	}

	/**
	 * "This is the new home" (EO-CORE-019): the recorded address and environment move here,
	 * the install ID stays, safe mode ends and held work runs; Pro asks connected sites to
	 * approve the new address and moves the license (`eorb_instance_marked`).
	 *
	 * @param string $source `rest` or `cli`.
	 * @return array{instance: Instance, sites_notified: int}
	 * @throws RestError `409 eorb_not_in_safe_mode`; `500` when it couldn't save.
	 */
	public function mark_moved( string $source = 'rest' ): array {
		$old = $this->get();
		if ( null === $old || ! $old['safe_mode']['on'] ) {
			throw self::not_in_safe_mode( $old ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON.
		}

		$current = $this->identity->current_url();
		$env     = $this->detected_environment();

		$new                       = $old;
		$new['url']                = $current;
		$new['environment']        = $env;
		$new['environment_pinned'] = false;
		$new['recorded_at']        = Dates::now_utc();
		$new['role']               = self::ROLE_MOVED;
		$new['safe_mode']          = array( 'held' => $old['safe_mode']['held'] ) + self::safe_off();
		$new                       = self::with_history( $new, 'moved', $old['url'], $current, get_current_user_id() );
		$this->write_or_fail( $new );

		$this->log(
			'instance.moved',
			array(
				'source' => $source,
				'before' => array(
					'url'         => $old['url'],
					'environment' => $old['environment'],
				),
				'after'  => array(
					'url'         => $current,
					'environment' => $env,
				),
			)
		);

		do_action( 'eorb_instance_marked', self::ROLE_MOVED, $old, $new );
		do_action( 'eorb_safe_mode_changed', false, 'moved' );
		ReleaseJob::queue();

		/**
		 * Filters how many connected sites were asked to approve the new address (Pro, EO-HUB-020).
		 *
		 * @param int   $count Sites asked.
		 * @param array $old   The identity before.
		 * @param array $new   The identity after.
		 */
		$notified = max( 0, (int) apply_filters( 'eorb_instance_sites_notified', 0, $old, $new ) );

		$this->alert(
			sprintf(
				/* translators: 1: the old address, 2: the new address. */
				__( '%1$s now lives at %2$s. Publishing is on again.', 'editorialorbit' ),
				InstanceIdentity::short( $old['url'] ),
				InstanceIdentity::short( $current )
			),
			false
		);

		return array(
			'instance'       => $this->get() ?? $new,
			'sites_notified' => $notified,
		);
	}

	/**
	 * Remember a held action for the release (JobGate). A held copy of an action already
	 * held replaces it in place, so the original order is kept.
	 *
	 * @param string               $key    Stable key of the work (hook, group and args).
	 * @param int                  $id     The rescheduled action's ID.
	 * @param string               $hook   Hook.
	 * @param string               $group  Group.
	 * @param array<string, mixed> $record Extra details.
	 */
	public function remember_held( string $key, int $id, string $hook, string $group, array $record = array() ): void {
		$instance = $this->get();
		if ( null === $instance ) {
			return;
		}

		$held = $instance['safe_mode']['held'];
		foreach ( $held as $index => $entry ) {
			if ( ( $entry['key'] ?? '' ) === $key ) {
				$held[ $index ]['id']          = $id;
				$instance['safe_mode']['held'] = $held;
				$this->write( $instance );
				return;
			}
		}

		if ( count( $held ) >= self::HELD_MAX ) {
			return;
		}

		$held[] = array(
			'key'   => $key,
			'id'    => $id,
			'hook'  => $hook,
			'group' => $group,
			'at'    => Dates::now_utc(),
		) + $record;

		$instance['safe_mode']['held'] = $held;
		$this->write( $instance );
	}

	/**
	 * The held actions, oldest first, and forget them (ReleaseJob).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function take_held(): array {
		$instance = $this->get();
		if ( null === $instance || array() === $instance['safe_mode']['held'] ) {
			return array();
		}

		$held                          = $instance['safe_mode']['held'];
		$instance['safe_mode']['held'] = array();
		$this->write( $instance );

		return $held;
	}

	/**
	 * Drop the restored-toast marker once it has been shown.
	 */
	public function forget_restored(): void {
		$instance = $this->get();
		if ( null === $instance || null === $instance['safe_mode']['restored_at'] ) {
			return;
		}
		$instance['safe_mode']['restored_at']  = null;
		$instance['safe_mode']['restored_url'] = null;
		$this->write( $instance );
	}

	/**
	 * `GET /instance` and `wp editorialorbit instance status`: the full shape for
	 * `eorb_manage_settings`, `{safe_mode:{on}, role}` for everyone else (instances.md §6).
	 *
	 * @param bool                 $full   Whether to include everything.
	 * @param array<string, mixed> $counts Paused-work counts (PausedWork).
	 * @return array<string, mixed>
	 */
	public function view( bool $full, array $counts = array() ): array {
		$instance = $this->ensure();
		if ( ! $full ) {
			return array(
				'safe_mode' => array( 'on' => $instance['safe_mode']['on'] ),
				'role'      => $instance['role'],
			);
		}

		return array(
			'install_id'    => $instance['install_id'],
			'url'           => $instance['url'],
			'environment'   => $instance['environment'],
			'role'          => $instance['role'],
			'copy_of'       => $instance['copy_of'],
			'safe_mode'     => array(
				'on'               => $instance['safe_mode']['on'],
				'since'            => Dates::to_iso( $instance['safe_mode']['since'] ),
				'reason'           => $instance['safe_mode']['reason'],
				'seen_url'         => $instance['safe_mode']['seen_url'],
				'seen_environment' => $instance['safe_mode']['seen_environment'],
				'held'             => array( 'count' => count( $instance['safe_mode']['held'] ) ) + $counts,
			),
			'copy_settings' => array(
				'email'      => self::ROLE_COPY === $instance['role'] ? $this->copy_email() : true,
				'publishing' => $instance['copy_settings']['publishing'],
			),
			'recorded_at'   => Dates::to_iso( $instance['recorded_at'] ),
			'current'       => array(
				'url'         => $this->identity->current_url(),
				'environment' => $this->current_environment(),
			),
		);
	}

	/**
	 * The banner and alert title for a change (SCR-CORE-06).
	 *
	 * @param array<string, mixed> $instance         The identity.
	 * @param string               $seen_url         The current identity key.
	 * @param string               $seen_environment The current environment.
	 */
	public static function changed_title( array $instance, string $seen_url, string $seen_environment ): string {
		$labels = NetworkDefaults::environment_labels();
		if ( InstanceIdentity::normalise( (string) $instance['url'] ) === $seen_url ) {
			return sprintf(
				/* translators: 1: recorded environment, 2: current environment (Production, Staging, …). */
				__( 'This site changed from %1$s to %2$s. Publishing is paused until you tell us what this site is.', 'editorialorbit' ),
				$labels[ (string) $instance['environment'] ] ?? (string) $instance['environment'],
				$labels[ $seen_environment ] ?? $seen_environment
			);
		}

		return sprintf(
			/* translators: 1: recorded address, 2: current address (hosts, e.g. lumen.com). */
			__( 'This site\'s address changed from %1$s to %2$s. Publishing is paused until you tell us what this site is.', 'editorialorbit' ),
			InstanceIdentity::short( (string) $instance['url'] ),
			$seen_url
		);
	}

	/**
	 * Fill in every key with its default.
	 *
	 * @param array<mixed> $stored Stored value.
	 * @return Instance
	 */
	public static function shape( array $stored ): array {
		$safe   = isset( $stored['safe_mode'] ) && is_array( $stored['safe_mode'] ) ? $stored['safe_mode'] : array();
		$copy   = isset( $stored['copy_settings'] ) && is_array( $stored['copy_settings'] ) ? $stored['copy_settings'] : array();
		$of     = isset( $stored['copy_of'] ) && is_array( $stored['copy_of'] ) ? $stored['copy_of'] : null;
		$role   = isset( $stored['role'] ) && in_array( $stored['role'], array( self::ROLE_ORIGINAL, self::ROLE_COPY, self::ROLE_MOVED ), true ) ? (string) $stored['role'] : self::ROLE_ORIGINAL;
		$env    = isset( $stored['environment'] ) && in_array( $stored['environment'], InstanceIdentity::ENVIRONMENTS, true ) ? (string) $stored['environment'] : 'production';
		$string = static fn( array $from, string $key ): ?string => isset( $from[ $key ] ) && is_string( $from[ $key ] ) && '' !== $from[ $key ] ? $from[ $key ] : null;

		// A host's "refresh staging" runs search-replace over the database, which rewrites the
		// plain `url` to the copy's address; the base64 copy survives it (R355).
		$url     = (string) ( $stored['url'] ?? '' );
		$encoded = isset( $stored['url_b64'] ) && is_string( $stored['url_b64'] ) ? base64_decode( $stored['url_b64'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a copy of the address that search-replace can't rewrite, not obfuscated code.
		if ( is_string( $encoded ) && '' !== $encoded ) {
			$url = $encoded;
		}

		return array(
			'install_id'         => (string) ( $stored['install_id'] ?? '' ),
			'url'                => $url,
			'environment'        => $env,
			'environment_pinned' => ! empty( $stored['environment_pinned'] ),
			'recorded_at'        => (string) ( $stored['recorded_at'] ?? '' ),
			'role'               => $role,
			'copy_of'            => null === $of ? null : array(
				'install_id' => (string) ( $of['install_id'] ?? '' ),
				'url'        => (string) ( $of['url'] ?? '' ),
			),
			'safe_mode'          => array(
				'on'               => ! empty( $safe['on'] ),
				'since'            => $string( $safe, 'since' ),
				'reason'           => $string( $safe, 'reason' ),
				'seen_url'         => $string( $safe, 'seen_url' ),
				'seen_environment' => $string( $safe, 'seen_environment' ),
				'held'             => isset( $safe['held'] ) && is_array( $safe['held'] ) ? array_values( array_filter( $safe['held'], 'is_array' ) ) : array(),
				'restored_at'      => $string( $safe, 'restored_at' ),
				'restored_url'     => $string( $safe, 'restored_url' ),
			),
			'copy_settings'      => array( 'publishing' => ! empty( $copy['publishing'] ) ),
			'history'            => isset( $stored['history'] ) && is_array( $stored['history'] ) ? array_values( array_filter( $stored['history'], 'is_array' ) ) : array(),
		);
	}

	/**
	 * Safe mode, off.
	 *
	 * @return array{on: false, since: null, reason: null, seen_url: null, seen_environment: null, held: list<array<string, mixed>>, restored_at: null, restored_url: null}
	 */
	private static function safe_off(): array {
		return array(
			'on'               => false,
			'since'            => null,
			'reason'           => null,
			'seen_url'         => null,
			'seen_environment' => null,
			'held'             => array(),
			'restored_at'      => null,
			'restored_url'     => null,
		);
	}

	/**
	 * Add a history entry (newest last, at most 20).
	 *
	 * @param array<string, mixed> $instance The identity.
	 * @param string               $event    Event.
	 * @param string|null          $from     From.
	 * @param string|null          $to       To.
	 * @param int                  $by       User ID (0 = system).
	 * @return Instance
	 */
	private static function with_history( array $instance, string $event, ?string $from, ?string $to, int $by ): array {
		$history             = isset( $instance['history'] ) && is_array( $instance['history'] ) ? $instance['history'] : array();
		$history[]           = array(
			'at'    => Dates::now_utc(),
			'event' => $event,
			'from'  => $from,
			'to'    => $to,
			'by'    => $by,
		);
		$instance['history'] = array_slice( $history, -self::HISTORY_MAX );

		return self::shape( $instance );
	}

	/**
	 * Store the identity (autoload, never exported).
	 *
	 * @param array<string, mixed> $instance The identity.
	 */
	private function write( array $instance ): bool {
		unset( $instance['url_b64'] );
		$instance['url_b64'] = base64_encode( (string) ( $instance['url'] ?? '' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- survives search-replace (R355).
		$stored              = get_option( self::OPTION, null );
		if ( $stored === $instance ) {
			return true;
		}

		return update_option( self::OPTION, $instance, true );
	}

	/**
	 * Store the identity for a choice, or fail with nothing changed (TC-CORE-019o).
	 *
	 * @param array<string, mixed> $instance The identity.
	 * @throws RestError `500 eorb_instance_not_saved`.
	 */
	private function write_or_fail( array $instance ): void {
		$saved = false;
		try {
			$saved = $this->write( $instance ) && self::shape( (array) get_option( self::OPTION ) ) === self::shape( $instance );
		} catch ( Throwable $error ) {
			$saved = false;
		}
		if ( ! $saved ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON.
			throw new RestError( 'eorb_instance_not_saved', __( 'Couldn\'t save. Nothing changed. Try again.', 'editorialorbit' ), 500 );
		}
	}

	/**
	 * `409 eorb_not_in_safe_mode`, naming the recorded address.
	 *
	 * @param array<string, mixed>|null $instance The identity.
	 */
	private static function not_in_safe_mode( ?array $instance ): RestError {
		return new RestError(
			'eorb_not_in_safe_mode',
			sprintf(
				/* translators: %s: this site's address. */
				__( 'This site is back at %s. There\'s nothing to choose.', 'editorialorbit' ),
				InstanceIdentity::short( (string) ( $instance['url'] ?? '' ) )
			),
			409
		);
	}

	/**
	 * Write an activity entry about this instance.
	 *
	 * @param string               $action Action.
	 * @param array<string, mixed> $args   Log args.
	 */
	private function log( string $action, array $args ): void {
		$activity = ( $this->activity )();
		if ( $activity instanceof ActivityLogger ) {
			$activity->log( $action, 'instance', 0, $args );
		}
	}

	/**
	 * The `instance_changed` admin alert to everyone with `eorb_manage_settings`.
	 *
	 * @param string $title       What happened.
	 * @param bool   $in_app_only In safe mode the email would be held anyway (instances.md §3).
	 */
	private function alert( string $title, bool $in_app_only ): void {
		$notifier = ( $this->notifier )();
		if ( ! $notifier instanceof Notifier ) {
			return;
		}

		$notifier->notify(
			'instance_changed',
			$notifier->users_with_capability( 'eorb_manage_settings' ),
			array(
				'actor_id'    => 0,
				'capability'  => 'eorb_manage_settings',
				'object_type' => 'instance',
				'object_id'   => 0,
				'link'        => 'admin.php?page=eorb-home&eorb_dialog=instance',
				'in_app_only' => $in_app_only,
				'vars'        => array(
					'title'   => $title,
					'details' => $title,
				),
			)
		);
	}

	/**
	 * "Send emails from this copy" (`eorb_settings_general.copy_email`).
	 */
	private function copy_email(): bool {
		return null !== $this->settings && true === ( $this->settings )( 'copy_email' );
	}

	/**
	 * Set "Send emails from this copy" (the network default when marking a copy).
	 *
	 * @param bool $on Whether a copy sends emails.
	 */
	private function set_copy_email( bool $on ): void {
		if ( null !== $this->settings ) {
			( $this->settings )( 'copy_email', $on );
		}
	}
}
