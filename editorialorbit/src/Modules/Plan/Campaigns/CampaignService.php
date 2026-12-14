<?php
/**
 * Campaign rules: create, change and complete (EO-PLAN-011, EO-PLAN-012, EO-PLAN-019).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Support\Json;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Validation follows rest-api.md §3 (Plan Pro): `400 rest_invalid_param` per field,
 * `400 eorb_dates_invalid` when the end is before the start, `400 eorb_campaign_depth` past
 * 5 levels. The parent is chosen only on create; moves are `POST /campaigns/{id}/move`
 * (Hierarchy), so PATCH ignores `parent_id` (TC-PLAN-012b). Deleting is Hierarchy::delete().
 * A new sub-campaign writes `campaign.created` on itself and `campaign.updated` on its parent
 * (TC-PLAN-019b).
 *
 * Inheritance (EO-PLAN-024, Inheritance): a new sub-campaign inherits unless
 * `inherit_from_parent` is false, and while it inherits any `members` and `labels` sent with it
 * are not used. Created with inheritance off, it starts from its parent's members and labels
 * where the request leaves them out. PATCH refuses `members` and `labels` on a sub-campaign
 * that inherits (`400 rest_invalid_param`) unless the same request switches inheritance off;
 * switching off copies the parent's values first.
 */
class CampaignService {

	public const COLOR_PATTERN = '/^#[0-9a-fA-F]{6}$/';

	/**
	 * Fields a PATCH may change (`parent_id` is not one: moves have their own route).
	 *
	 * @var list<string>
	 */
	public const PATCHABLE = array( 'title', 'description', 'color', 'start_date', 'end_date', 'owner_id', 'labels', 'inherit_from_parent', 'members', 'status' );

	/**
	 * Fields a POST may set.
	 *
	 * @var list<string>
	 */
	public const CREATABLE = array( 'title', 'description', 'color', 'start_date', 'end_date', 'owner_id', 'parent_id', 'labels', 'inherit_from_parent', 'members' );

	/**
	 * Storage.
	 *
	 * @var CampaignRepository
	 */
	private CampaignRepository $campaigns;

	/**
	 * Labels.
	 *
	 * @var CampaignLabels
	 */
	private CampaignLabels $labels;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Inheritance from the parent.
	 *
	 * @var Inheritance
	 */
	private Inheritance $inheritance;

	/**
	 * Build the service.
	 *
	 * @param CampaignRepository $campaigns   Storage.
	 * @param CampaignLabels     $labels      Labels.
	 * @param ActivityLogger     $activity    Activity log.
	 * @param Inheritance|null   $inheritance Inheritance from the parent.
	 */
	public function __construct( CampaignRepository $campaigns, CampaignLabels $labels, ActivityLogger $activity, ?Inheritance $inheritance = null ) {
		$this->campaigns   = $campaigns;
		$this->labels      = $labels;
		$this->activity    = $activity;
		$this->inheritance = $inheritance ?? new Inheritance( $campaigns, $labels );
	}

	/**
	 * Create a campaign (`POST /campaigns`). A sub-campaign's dates default from its parent.
	 *
	 * @param array<string, mixed> $input Fields (see CREATABLE).
	 * @return array{campaign: Campaign, warnings: list<string>}
	 * @throws RestError On invalid input.
	 */
	public function create( array $input ): array {
		$errors = array();

		$parent = null;
		if ( isset( $input['parent_id'] ) && null !== $input['parent_id'] && 0 !== (int) $input['parent_id'] ) {
			$parent = is_numeric( $input['parent_id'] ) ? $this->campaigns->get( (int) $input['parent_id'] ) : null;
			if ( null === $parent || ! current_user_can( 'eorb_view_campaign', $parent->id ) ) {
				$errors['parent_id'] = __( 'Choose a campaign that exists.', 'editorialorbit' );
				$parent              = null;
			}
		}

		if ( null !== $parent ) {
			foreach ( array( 'start_date', 'end_date' ) as $key ) {
				if ( ! array_key_exists( $key, $input ) ) {
					$input[ $key ] = $parent->{$key};
				}
			}
		}

		// A sub-campaign that inherits doesn't use its own members and labels (EO-PLAN-024).
		$inherits = null !== $parent && ( ! array_key_exists( 'inherit_from_parent', $input ) || self::truthy( $input['inherit_from_parent'] ) );
		if ( $inherits ) {
			unset( $input['members'], $input['labels'] );
		}

		$columns          = $this->columns( $input, $errors, true );
		$columns['title'] = $columns['title'] ?? '';
		$resolved_labels  = array_key_exists( 'labels', $input ) && null !== $input['labels'] ? $this->labels_or_error( $input['labels'], $errors ) : array();

		if ( array() !== $errors ) {
			self::fail_invalid( $errors );
		}

		self::check_dates( $columns['start_date'] ?? null, $columns['end_date'] ?? null );

		if ( null !== $parent && $parent->depth + 1 > Campaign::MAX_DEPTH ) {
			throw new RestError(
				'eorb_campaign_depth',
				__( 'Campaigns can be nested 5 levels deep.', 'editorialorbit' ),
				400,
				array( 'deepest' => $parent->id )
			);
		}

		$columns['created_by'] = get_current_user_id();
		$id                    = $this->campaigns->insert( $columns, $parent );

		if ( null !== $parent && ! $inherits ) {
			// Its own values start from the parent's, then the request's apply.
			$this->inheritance->copy_from_parent( $this->require_campaign( $id ), ! array_key_exists( 'members', $input ), true );
		}
		$this->labels->save( $id, $resolved_labels );

		$campaign = $this->require_campaign( $id );

		$this->activity->log(
			'campaign.created',
			'campaign',
			$campaign->id,
			array(
				'after' => array(
					'title'     => $campaign->title,
					'parent_id' => $campaign->parent_id,
				),
			)
		);

		if ( null !== $parent ) {
			$this->activity->log(
				'campaign.updated',
				'campaign',
				$parent->id,
				array(
					'after' => array( 'sub_campaign_added' => $campaign->id ),
					'meta'  => array(
						'sub_campaign' => array(
							'id'    => $campaign->id,
							'title' => $campaign->title,
						),
					),
				)
			);
		}

		/**
		 * Fires after a campaign is created or changed.
		 *
		 * @param Campaign $campaign The campaign.
		 * @param bool     $created  Whether it was just created.
		 */
		do_action( 'eorb_campaign_saved', $campaign, true );

		return array(
			'campaign' => $campaign,
			'warnings' => $this->outside_parent_dates( $campaign ) ? array( 'outside_parent_dates' ) : array(),
		);
	}

	/**
	 * Change a campaign (`PATCH /campaigns/{id}`). Only keys present change.
	 *
	 * @param Campaign             $campaign Campaign.
	 * @param array<string, mixed> $input    Changes (see PATCHABLE).
	 * @return array{campaign: Campaign, warnings: list<string>}
	 * @throws RestError On invalid input.
	 */
	public function update( Campaign $campaign, array $input ): array {
		$errors = array();
		$input  = array_intersect_key( $input, array_flip( self::PATCHABLE ) );

		$inherits_after = array_key_exists( 'inherit_from_parent', $input ) ? self::truthy( $input['inherit_from_parent'] ) : $campaign->inherit_from_parent;
		if ( null !== $campaign->parent_id && $inherits_after ) {
			foreach ( array( 'members', 'labels' ) as $key ) {
				if ( array_key_exists( $key, $input ) && null !== $input[ $key ] ) {
					$errors[ $key ] = __( 'This sub-campaign takes its members and labels from its parent. Switch off “Inherit from parent” to set its own.', 'editorialorbit' );
				}
			}
			if ( array() !== $errors ) {
				self::fail_invalid( $errors );
			}
		}

		$columns = $this->columns( $input, $errors, false );

		$resolved_labels = null;
		if ( array_key_exists( 'labels', $input ) && null !== $input['labels'] ) {
			$resolved_labels = $this->labels_or_error( $input['labels'], $errors );
		}

		if ( array_key_exists( 'status', $input ) ) {
			$status = is_string( $input['status'] ) ? $input['status'] : '';
			if ( ! in_array( $status, array( Campaign::STATUS_ACTIVE, Campaign::STATUS_COMPLETED ), true ) ) {
				$errors['status'] = __( 'Choose Active or Completed.', 'editorialorbit' );
			} elseif ( $status !== $campaign->status ) {
				$columns['status']       = $status;
				$columns['completed_at'] = Campaign::STATUS_COMPLETED === $status ? gmdate( 'Y-m-d H:i:s' ) : null;
			}
		}

		if ( array() !== $errors ) {
			self::fail_invalid( $errors );
		}

		self::check_dates(
			array_key_exists( 'start_date', $columns ) ? $columns['start_date'] : $campaign->start_date,
			array_key_exists( 'end_date', $columns ) ? $columns['end_date'] : $campaign->end_date
		);

		if ( isset( $columns['inherit_from_parent'] ) && 0 === $columns['inherit_from_parent'] && $this->inheritance->inherits( $campaign ) ) {
			// Switching off: start from the parent's values, then the request's apply.
			$this->inheritance->copy_from_parent( $campaign, ! array_key_exists( 'members', $columns ), true );
			$campaign = $this->require_campaign( $campaign->id );
		}

		// Keep only real changes.
		$before = array();
		$after  = array();
		foreach ( $columns as $column => $value ) {
			$current = self::column_value( $campaign, $column );
			if ( $current === $value ) {
				unset( $columns[ $column ] );
				continue;
			}
			if ( 'members' !== $column && 'description' !== $column ) {
				$before[ $column ] = $current;
				$after[ $column ]  = $value;
			} else {
				$before[ $column ] = 'changed';
				$after[ $column ]  = 'changed';
			}
		}

		if ( array() === $columns && null === $resolved_labels ) {
			return array(
				'campaign' => $campaign,
				'warnings' => $this->outside_parent_dates( $campaign ) ? array( 'outside_parent_dates' ) : array(),
			);
		}

		if ( array() !== $columns ) {
			$this->campaigns->update( $campaign->id, $columns );
		}
		if ( null !== $resolved_labels ) {
			$this->labels->save( $campaign->id, $resolved_labels );
			$after['labels'] = 'changed';
		}

		$updated = $this->require_campaign( $campaign->id );

		$completed = isset( $columns['status'] ) && Campaign::STATUS_COMPLETED === $columns['status'];
		$this->activity->log(
			$completed ? 'campaign.completed' : 'campaign.updated',
			'campaign',
			$updated->id,
			array(
				'before' => $before,
				'after'  => $after,
			)
		);

		/** This action is documented in CampaignService::create(). */
		do_action( 'eorb_campaign_saved', $updated, false );

		return array(
			'campaign' => $updated,
			'warnings' => $this->outside_parent_dates( $updated ) ? array( 'outside_parent_dates' ) : array(),
		);
	}

	/**
	 * Whether the campaign's dates fall outside its parent's (a warning, never a block, EO-PLAN-021).
	 *
	 * @param Campaign $campaign Campaign.
	 */
	public function outside_parent_dates( Campaign $campaign ): bool {
		return Rollup::outside( $campaign, null === $campaign->parent_id ? null : $this->campaigns->get( $campaign->parent_id ) );
	}

	/**
	 * Validate the plain fields into columns.
	 *
	 * @param array<string, mixed>  $input    Input.
	 * @param array<string, string> $errors   Field errors, added to.
	 * @param bool                  $creating Title is required.
	 * @return array<string, string|int|null>
	 */
	private function columns( array $input, array &$errors, bool $creating ): array {
		$columns = array();

		if ( $creating || array_key_exists( 'title', $input ) ) {
			$title = isset( $input['title'] ) && is_string( $input['title'] ) ? trim( sanitize_text_field( $input['title'] ) ) : '';
			if ( '' === $title || mb_strlen( $title ) > 200 ) {
				$errors['title'] = __( 'Give the campaign a title of up to 200 characters.', 'editorialorbit' );
			}
			$columns['title'] = $title;
		}

		if ( array_key_exists( 'description', $input ) ) {
			$columns['description'] = is_string( $input['description'] ) ? wp_kses_post( $input['description'] ) : '';
		}

		if ( array_key_exists( 'color', $input ) ) {
			$color = $input['color'];
			if ( ! is_string( $color ) || 1 !== preg_match( self::COLOR_PATTERN, $color ) ) {
				$errors['color'] = __( 'Use a colour like #3858e9.', 'editorialorbit' );
			} else {
				$columns['color'] = strtolower( $color );
			}
		}

		foreach ( array( 'start_date', 'end_date' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			if ( null === $input[ $key ] || '' === $input[ $key ] ) {
				$columns[ $key ] = null;
				continue;
			}
			$date = is_string( $input[ $key ] ) ? self::date( $input[ $key ] ) : null;
			if ( null === $date ) {
				$errors[ $key ] = __( 'Use a date like 2026-10-01.', 'editorialorbit' );
			} else {
				$columns[ $key ] = $date;
			}
		}

		if ( array_key_exists( 'owner_id', $input ) ) {
			$owner = $input['owner_id'];
			if ( null === $owner || 0 === $owner || '0' === $owner ) {
				$columns['owner_id'] = null;
			} elseif ( ! is_numeric( $owner ) || ! get_userdata( (int) $owner ) instanceof WP_User ) {
				$errors['owner_id'] = __( 'Choose a person who has an account here.', 'editorialorbit' );
			} else {
				$columns['owner_id'] = (int) $owner;
			}
		}

		if ( array_key_exists( 'inherit_from_parent', $input ) ) {
			$columns['inherit_from_parent'] = self::truthy( $input['inherit_from_parent'] ) ? 1 : 0;
		}

		if ( array_key_exists( 'members', $input ) ) {
			$members = $this->members( $input['members'] );
			if ( is_string( $members ) ) {
				$errors['members'] = $members;
			} else {
				$columns['members'] = null === $members ? null : Json::encode( $members );
			}
		}

		return $columns;
	}

	/**
	 * Validate `members`: `{users: int[], roles: string[]}` or null.
	 *
	 * @param mixed $value Input.
	 * @return array{users: list<int>, roles: list<string>}|string|null The members, null to clear, or a message.
	 */
	private function members( $value ) {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_array( $value ) ) {
			return __( 'Members are a list of people and roles.', 'editorialorbit' );
		}

		$users = array();
		foreach ( (array) ( $value['users'] ?? array() ) as $user_id ) {
			if ( ! is_numeric( $user_id ) || ! get_userdata( (int) $user_id ) instanceof WP_User ) {
				return __( 'Choose people who have an account here.', 'editorialorbit' );
			}
			$users[] = (int) $user_id;
		}

		$roles = array();
		$known = wp_roles()->get_names();
		foreach ( (array) ( $value['roles'] ?? array() ) as $role ) {
			if ( ! is_string( $role ) || ! isset( $known[ $role ] ) ) {
				return __( 'Choose roles that exist on this site.', 'editorialorbit' );
			}
			$roles[] = $role;
		}

		return array(
			'users' => array_values( array_unique( $users ) ),
			'roles' => array_values( array_unique( $roles ) ),
		);
	}

	/**
	 * Resolve labels, recording an error.
	 *
	 * @param mixed                 $input  Labels input.
	 * @param array<string, string> $errors Field errors, added to.
	 * @return array<string, list<int>>
	 */
	private function labels_or_error( $input, array &$errors ): array {
		$resolved = $this->labels->resolve( $input );
		if ( is_string( $resolved ) ) {
			$errors['labels'] = $resolved;
			return array();
		}

		return $resolved;
	}

	/**
	 * The stored value of a column, for change detection.
	 *
	 * @param Campaign $campaign Campaign.
	 * @param string   $column   Column.
	 * @return string|int|null
	 */
	private static function column_value( Campaign $campaign, string $column ) {
		switch ( $column ) {
			case 'inherit_from_parent':
				return $campaign->inherit_from_parent ? 1 : 0;
			case 'members':
				return null === $campaign->members ? null : Json::encode( $campaign->members );
			case 'completed_at':
				return $campaign->completed_at;
			default:
				$value = $campaign->{$column} ?? null;
				return is_bool( $value ) ? (int) $value : $value;
		}
	}

	/**
	 * Whether a boolean input is true.
	 *
	 * @param mixed $value Input.
	 */
	private static function truthy( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'true' ), true );
	}

	/**
	 * `400 eorb_dates_invalid` when the end is before the start.
	 *
	 * @param mixed $start Start date (`Y-m-d`) or null.
	 * @param mixed $end   End date or null.
	 * @throws RestError When the end is before the start.
	 */
	private static function check_dates( $start, $end ): void {
		if ( is_string( $start ) && is_string( $end ) && $end < $start ) {
			throw new RestError(
				'eorb_dates_invalid',
				__( 'The end date can\'t be before the start date.', 'editorialorbit' ),
				400,
				array( 'params' => array( 'end_date' => __( 'The end date can\'t be before the start date.', 'editorialorbit' ) ) )
			);
		}
	}

	/**
	 * A `Y-m-d` date (a full date-time is cut to its date), or null.
	 *
	 * @param string $value Input.
	 */
	public static function date( string $value ): ?string {
		$value = substr( trim( $value ), 0, 10 );
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * Read a campaign that must exist.
	 *
	 * @param int $id Campaign ID.
	 * @throws RestError When it is gone.
	 */
	private function require_campaign( int $id ): Campaign {
		$campaign = $this->campaigns->get( $id );
		if ( null === $campaign ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		return $campaign;
	}

	/**
	 * Throw `400 rest_invalid_param`.
	 *
	 * @param array<string, string> $params Field => message.
	 * @throws RestError Always.
	 */
	private static function fail_invalid( array $params ): never {
		throw new RestError(
			'rest_invalid_param',
			/* translators: %s: comma-separated field names. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $params ) ) ),
			400,
			array( 'params' => $params )
		);
	}
}
