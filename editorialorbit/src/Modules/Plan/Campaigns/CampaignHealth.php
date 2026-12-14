<?php
/**
 * Campaign health: worked out from the tasks, or set by hand with a note (EO-PLAN-027).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use DateTimeImmutable;
use DateTimeZone;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Watchers\WatcherRepository;
use Exception;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * The rule (EO-PLAN-027, thresholds from `eorb_campaign_health_rules`), over the roll-up of
 * the campaign and its sub-campaigns (EO-PLAN-020), done = published, late = overdue:
 *
 * - **Off track**: the end date has passed with tasks not done, or more than 25% of the tasks
 *   are overdue.
 * - **At risk**: any task overdue, or the end date is within 7 days with less than 75% done.
 * - **On track**: otherwise (also a campaign with no tasks).
 *
 * Dates are calendar days in the site timezone. The end date is the campaign's own, or the
 * latest end across its sub-campaigns when it has none.
 *
 * Set by hand (`PATCH /campaigns/{id}` `health` + `health_note`), the value wins until the
 * next change of tasks in the campaign or its sub-campaigns: recalculate() with
 * `$tasks_changed` clears the override; the daily run and date changes leave it alone.
 *
 * Every change of the value or of the override writes `campaign.health_changed` (before and
 * after `{health, manual}`, `meta.reason` and `meta.reason_text`, `meta.note`); a change of the
 * value also fires `eorb_campaign_health_changed` and sends `campaign_health_changed` to the
 * owner and followers who can see the campaign (never to whoever made the change).
 * Completed campaigns are not recalculated.
 *
 * @phpstan-import-type Stats from CampaignProgress
 * @phpstan-type Rules array{at_risk_days: int, at_risk_done_pct: int, off_track_overdue_pct: int}
 * @phpstan-type Verdict array{health: string, reason: string, reason_text: string}
 */
class CampaignHealth {

	public const ON_TRACK  = 'on_track';
	public const AT_RISK   = 'at_risk';
	public const OFF_TRACK = 'off_track';

	public const VALUES = array( self::ON_TRACK, self::AT_RISK, self::OFF_TRACK );

	/**
	 * Longest note kept with a manual setting.
	 */
	public const NOTE_MAX = 500;

	/**
	 * Default thresholds (hooks.md `eorb_campaign_health_rules`).
	 *
	 * @var Rules
	 */
	public const DEFAULT_RULES = array(
		'at_risk_days'          => 7,
		'at_risk_done_pct'      => 75,
		'off_track_overdue_pct' => 25,
	);

	/**
	 * Storage.
	 *
	 * @var CampaignRepository
	 */
	private CampaignRepository $campaigns;

	/**
	 * Roll-ups.
	 *
	 * @var Rollup
	 */
	private Rollup $rollup;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Notifications (null when the core notifier is missing).
	 *
	 * @var Notifier|null
	 */
	private ?Notifier $notifier;

	/**
	 * Followers (null when the Plan module's watchers are missing).
	 *
	 * @var WatcherRepository|null
	 */
	private ?WatcherRepository $watchers;

	/**
	 * Build the service.
	 *
	 * @param CampaignRepository     $campaigns Storage.
	 * @param Rollup                 $rollup    Roll-ups.
	 * @param ActivityLogger         $activity  Activity log.
	 * @param Notifier|null          $notifier  Notifications.
	 * @param WatcherRepository|null $watchers  Followers.
	 */
	public function __construct( CampaignRepository $campaigns, Rollup $rollup, ActivityLogger $activity, ?Notifier $notifier = null, ?WatcherRepository $watchers = null ) {
		$this->campaigns = $campaigns;
		$this->rollup    = $rollup;
		$this->activity  = $activity;
		$this->notifier  = $notifier;
		$this->watchers  = $watchers;
	}

	/**
	 * The thresholds, after `eorb_campaign_health_rules`.
	 *
	 * @return Rules
	 */
	public static function rules(): array {
		/**
		 * Filters the campaign health thresholds (EO-PLAN-027).
		 *
		 * @param array $thresholds `at_risk_days` (7), `at_risk_done_pct` (75), `off_track_overdue_pct` (25).
		 */
		$filtered = (array) apply_filters( 'eorb_campaign_health_rules', self::DEFAULT_RULES );

		$rules = self::DEFAULT_RULES;
		foreach ( array_keys( $rules ) as $key ) {
			if ( isset( $filtered[ $key ] ) && is_numeric( $filtered[ $key ] ) ) {
				$rules[ $key ] = max( 0, (int) $filtered[ $key ] );
			}
		}

		return $rules;
	}

	/**
	 * Work out the health from the counts (pure).
	 *
	 * @param array<string, mixed> $stats    Roll-up counts (`tasks_total`, `published`, `overdue`).
	 * @param string|null          $end_date End date, `Y-m-d`.
	 * @param string               $today    Today, `Y-m-d` (site timezone).
	 * @param array<string, int>   $rules    Thresholds.
	 * @phpstan-param Rules $rules
	 * @return Verdict
	 */
	public static function evaluate( array $stats, ?string $end_date, string $today, array $rules = self::DEFAULT_RULES ): array {
		$total   = isset( $stats['tasks_total'] ) ? (int) $stats['tasks_total'] : 0;
		$done    = isset( $stats['published'] ) ? (int) $stats['published'] : 0;
		$overdue = isset( $stats['overdue'] ) ? (int) $stats['overdue'] : 0;
		$open    = max( 0, $total - $done );

		if ( 0 === $total ) {
			return self::verdict( self::ON_TRACK, 'no_tasks', __( 'there are no tasks yet', 'editorialorbit' ) );
		}

		if ( null !== $end_date && $end_date < $today && $open > 0 ) {
			return self::verdict(
				self::OFF_TRACK,
				'ended_open',
				/* translators: %d: number of tasks not done. */
				sprintf( _n( 'the end date has passed with %d task not done', 'the end date has passed with %d tasks not done', $open, 'editorialorbit' ), $open )
			);
		}

		$overdue_pct = 100 * $overdue / $total;
		if ( $overdue_pct > $rules['off_track_overdue_pct'] ) {
			return self::verdict(
				self::OFF_TRACK,
				'overdue_share',
				/* translators: %d: percent of tasks overdue. */
				sprintf( __( '%d%% of the tasks are overdue', 'editorialorbit' ), (int) round( $overdue_pct ) )
			);
		}

		if ( $overdue > 0 ) {
			return self::verdict(
				self::AT_RISK,
				'overdue',
				/* translators: %d: number of overdue tasks. */
				sprintf( _n( '%d task is overdue', '%d tasks are overdue', $overdue, 'editorialorbit' ), $overdue )
			);
		}

		$done_pct = 100 * $done / $total;
		$days     = null === $end_date ? null : self::days_between( $today, $end_date );
		if ( null !== $days && $days >= 0 && $days <= $rules['at_risk_days'] && $done_pct < $rules['at_risk_done_pct'] ) {
			return self::verdict(
				self::AT_RISK,
				'ending_soon',
				sprintf(
					/* translators: 1: days until the end date, 2: percent of tasks done. */
					_n( 'it ends in %1$d day with %2$d%% done', 'it ends in %1$d days with %2$d%% done', $days, 'editorialorbit' ),
					$days,
					(int) floor( $done_pct )
				)
			);
		}

		return self::verdict( self::ON_TRACK, 'on_track', __( 'nothing is overdue', 'editorialorbit' ) );
	}

	/**
	 * Today in the site timezone, `Y-m-d`.
	 *
	 * @param DateTimeZone|null $timezone Timezone (the site's when null).
	 */
	public static function today( ?DateTimeZone $timezone = null ): string {
		return ( new DateTimeImmutable( 'now', $timezone ?? wp_timezone() ) )->format( 'Y-m-d' );
	}

	/**
	 * The plain word for a health value.
	 *
	 * @param string $health `on_track`, `at_risk` or `off_track`.
	 */
	public static function label( string $health ): string {
		switch ( $health ) {
			case self::AT_RISK:
				return __( 'At risk', 'editorialorbit' );
			case self::OFF_TRACK:
				return __( 'Off track', 'editorialorbit' );
			default:
				return __( 'On track', 'editorialorbit' );
		}
	}

	/**
	 * Recalculate a campaign and its ancestors (`eorb_campaign_health_recalc` with a
	 * `campaign_id`, or a change of the campaign's dates).
	 *
	 * @param int  $campaign_id   Campaign.
	 * @param bool $tasks_changed The tasks changed: clears a manual setting on every level.
	 * @return array<int, string> Campaign ID => new health, for the campaigns whose value changed.
	 */
	public function recalculate( int $campaign_id, bool $tasks_changed ): array {
		$campaign = $this->campaigns->get( $campaign_id );
		if ( null === $campaign ) {
			return array();
		}

		$ids = array_merge( array( $campaign->id ), array_reverse( $campaign->ancestor_ids() ) );

		return $this->apply( $this->campaigns->get_many( $ids ), $tasks_changed );
	}

	/**
	 * Recalculate every live, active campaign (the daily run). Manual settings stay.
	 *
	 * @return array<int, string> Campaign ID => new health, for the campaigns whose value changed.
	 */
	public function recalculate_all(): array {
		return $this->apply( $this->campaigns->all_live(), false );
	}

	/**
	 * Set the health by hand with a note, or go back to automatic (`$health` null).
	 *
	 * @param Campaign    $campaign Campaign.
	 * @param string|null $health   `on_track`, `at_risk`, `off_track`, or null for automatic.
	 * @param string|null $note     Why (required with a value, ≤ 500 characters).
	 * @return Campaign The campaign as it is now.
	 * @throws RestError `400 rest_invalid_param` for an unknown value or a missing note.
	 */
	public function set_by_hand( Campaign $campaign, ?string $health, ?string $note ): Campaign {
		if ( null === $health ) {
			if ( ! $campaign->health_manual ) {
				return $campaign;
			}

			$verdict = $this->verdicts( array( $campaign ) )[ $campaign->id ];
			$this->write( $campaign, $verdict['health'], false, null, $verdict, get_current_user_id() );

			return $this->campaigns->get( $campaign->id ) ?? $campaign;
		}

		$note = self::check( $health, $note );

		if ( $campaign->health_manual && $campaign->health === $health && $campaign->health_note === $note ) {
			return $campaign;
		}

		$this->write(
			$campaign,
			$health,
			true,
			$note,
			self::verdict( $health, 'manual', $note ),
			get_current_user_id()
		);

		return $this->campaigns->get( $campaign->id ) ?? $campaign;
	}

	/**
	 * Check a manual setting: a known value and a note of 1–500 characters.
	 *
	 * @param string      $health Value.
	 * @param string|null $note   Note.
	 * @return string The cleaned note.
	 * @throws RestError `400 rest_invalid_param` with `params.health` / `params.health_note`.
	 */
	public static function check( string $health, ?string $note ): string {
		$errors = array();
		if ( ! in_array( $health, self::VALUES, true ) ) {
			$errors['health'] = __( 'Choose On track, At risk or Off track.', 'editorialorbit' );
		}
		$note = null === $note ? '' : trim( sanitize_textarea_field( $note ) );
		if ( '' === $note || mb_strlen( $note ) > self::NOTE_MAX ) {
			$errors['health_note'] = __( 'Add a note of up to 500 characters saying why.', 'editorialorbit' );
		}
		if ( array() !== $errors ) {
			throw new RestError(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) ),
				400,
				array( 'params' => $errors )
			);
		}

		return $note;
	}

	/**
	 * Recalculate campaigns and save what changed.
	 *
	 * @param Campaign[] $campaigns     Campaigns.
	 * @param bool       $tasks_changed Clear manual settings.
	 * @return array<int, string> Campaign ID => new health, for the campaigns whose value changed.
	 */
	private function apply( array $campaigns, bool $tasks_changed ): array {
		$campaigns = array_values( array_filter( $campaigns, static fn( Campaign $campaign ): bool => ! $campaign->is_completed() && ( $tasks_changed || ! $campaign->health_manual ) ) );
		if ( array() === $campaigns ) {
			return array();
		}

		$verdicts = $this->verdicts( $campaigns );
		$changed  = array();
		foreach ( $campaigns as $campaign ) {
			$verdict = $verdicts[ $campaign->id ];
			if ( $verdict['health'] === $campaign->health && ! $campaign->health_manual ) {
				continue;
			}

			$this->write( $campaign, $verdict['health'], false, null, $verdict, 0 );
			if ( $verdict['health'] !== $campaign->health ) {
				$changed[ $campaign->id ] = $verdict['health'];
			}
		}

		return $changed;
	}

	/**
	 * The worked-out health of campaigns, from one task read.
	 *
	 * @param Campaign[] $campaigns Campaigns.
	 * @return array<int, Verdict> By campaign ID.
	 */
	private function verdicts( array $campaigns ): array {
		$figures = $this->rollup->for_many( $campaigns, $this->campaigns->all_live() );
		$today   = self::today();
		$rules   = self::rules();

		$out = array();
		foreach ( $campaigns as $campaign ) {
			$rollup               = $figures[ $campaign->id ]['rollup'];
			$range                = isset( $rollup['date_range'] ) && is_array( $rollup['date_range'] ) ? $rollup['date_range'] : array();
			$end                  = $campaign->end_date ?? ( isset( $range['end'] ) && is_string( $range['end'] ) ? $range['end'] : null );
			$out[ $campaign->id ] = self::evaluate( $rollup, $end, $today, $rules );
		}

		return $out;
	}

	/**
	 * Save a health value, log it, and announce a change of value.
	 *
	 * @param Campaign    $campaign Campaign before.
	 * @param string      $health   New value.
	 * @param bool        $manual   Set by hand.
	 * @param string|null $note     Note (manual only).
	 * @param array       $verdict  Why.
	 * @param int         $actor_id Who (0 = worked out by EditorialOrbit).
	 * @phpstan-param Verdict $verdict
	 */
	private function write( Campaign $campaign, string $health, bool $manual, ?string $note, array $verdict, int $actor_id ): void {
		$this->campaigns->update(
			$campaign->id,
			array(
				'health'            => $health,
				'health_manual'     => $manual ? 1 : 0,
				'health_note'       => $manual ? $note : null,
				'health_updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			false
		);
		$updated = $this->campaigns->get( $campaign->id ) ?? $campaign;

		$meta = array(
			'reason'      => $verdict['reason'],
			'reason_text' => $verdict['reason_text'],
		);
		if ( $manual && null !== $note ) {
			$meta['note'] = $note;
		}

		$args = array(
			'before' => array(
				'health' => $campaign->health,
				'manual' => $campaign->health_manual,
			),
			'after'  => array(
				'health' => $health,
				'manual' => $manual,
			),
			'meta'   => $meta,
		);
		if ( 0 === $actor_id ) {
			$args['actor_id'] = 0;
		}
		$this->activity->log( 'campaign.health_changed', 'campaign', $campaign->id, $args );

		if ( $health === $campaign->health ) {
			return;
		}

		/**
		 * Fires after a campaign's health value changes (EO-PLAN-027).
		 *
		 * @param Campaign $campaign The campaign, after the change.
		 * @param string   $old      Health before.
		 * @param string   $new      Health now.
		 * @param bool     $manual   Set by hand.
		 */
		do_action( 'eorb_campaign_health_changed', $updated, $campaign->health, $health, $manual );

		$this->notify( $updated, $campaign->health, $health, $verdict['reason_text'], $actor_id );
	}

	/**
	 * `campaign_health_changed` to the owner and followers who can see the campaign.
	 *
	 * @param Campaign $campaign Campaign.
	 * @param string   $old      Health before.
	 * @param string   $health   Health now.
	 * @param string   $reason   Why, as a phrase.
	 * @param int      $actor_id Who made the change (not notified).
	 */
	private function notify( Campaign $campaign, string $old, string $health, string $reason, int $actor_id ): void {
		if ( null === $this->notifier ) {
			return;
		}

		$recipients = null === $campaign->owner_id ? array() : array( $campaign->owner_id );
		if ( null !== $this->watchers ) {
			$recipients = array_merge( $recipients, array_keys( $this->watchers->watchers( CampaignExtras::OBJECT_TYPE, $campaign->id ) ) );
		}
		$recipients = array_values(
			array_filter(
				array_unique( $recipients ),
				static fn( int $user_id ): bool => user_can( $user_id, MetaCaps::VIEW_CAMPAIGN, $campaign->id )
			)
		);
		if ( array() === $recipients ) {
			return;
		}

		$this->notifier->notify(
			'campaign_health_changed',
			$recipients,
			array(
				'actor_id'    => $actor_id,
				'object_type' => CampaignExtras::OBJECT_TYPE,
				'object_id'   => $campaign->id,
				'capability'  => 'eorb_view_plan',
				'link'        => self::link( $campaign->id ),
				'vars'        => array(
					'campaign'   => $campaign->title,
					'health'     => self::label( $health ),
					'old_health' => self::label( $old ),
					'reason'     => $reason,
				),
			)
		);
	}

	/**
	 * Admin-relative link to the campaign page.
	 *
	 * @param int $campaign_id Campaign.
	 */
	private static function link( int $campaign_id ): string {
		return 'admin.php?page=eorb-campaigns&campaign=' . $campaign_id;
	}

	/**
	 * Whole days from one `Y-m-d` day to another (negative when the second is earlier).
	 *
	 * @param string $from Day.
	 * @param string $to   Day.
	 */
	private static function days_between( string $from, string $to ): ?int {
		try {
			$utc   = new DateTimeZone( 'UTC' );
			$start = new DateTimeImmutable( $from, $utc );
			$end   = new DateTimeImmutable( $to, $utc );
		} catch ( Exception $error ) {
			return null;
		}

		return (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / 86400 );
	}

	/**
	 * One verdict.
	 *
	 * @param string $health      Health.
	 * @param string $reason      Reason code.
	 * @param string $reason_text Reason as a phrase.
	 * @return Verdict
	 */
	private static function verdict( string $health, string $reason, string $reason_text ): array {
		return array(
			'health'      => $health,
			'reason'      => $reason,
			'reason_text' => $reason_text,
		);
	}
}
