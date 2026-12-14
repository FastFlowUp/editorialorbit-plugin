<?php
/**
 * Team rules: names, members, deletion with a replacement assignee (EO-SET-016, R47b).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Teams;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Every write validates first, so a refused request stores nothing. Each change is logged
 * (`team.created`, `team.updated`, `team.members_changed`, `team.deleted`) and announced
 * (`eorb_team_saved`, `eorb_team_members_changed`, `eorb_team_deleted`) after the write.
 *
 * @phpstan-import-type Replacement from TeamRepository
 * @phpstan-import-type Usage from TeamRepository
 */
final class TeamService {

	public const NAME_MAX = 100;

	/**
	 * Storage.
	 *
	 * @var TeamRepository
	 */
	private TeamRepository $teams;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Build the service.
	 *
	 * @param TeamRepository $teams    Storage.
	 * @param ActivityLogger $activity Activity log.
	 */
	public function __construct( TeamRepository $teams, ActivityLogger $activity ) {
		$this->teams    = $teams;
		$this->activity = $activity;
	}

	/**
	 * Create a team with optional members.
	 *
	 * @param string       $name        Name, 1–100 characters, unique.
	 * @param string       $description Optional description.
	 * @param array<mixed> $member_ids  Users who can view the Plan.
	 * @throws RestError `400 rest_invalid_param`, `400 eorb_member_invalid`, `409 eorb_team_exists`.
	 */
	public function create( string $name, string $description, array $member_ids ): Team {
		$name       = $this->valid_name( $name, 0 );
		$member_ids = $this->valid_members( $member_ids );
		$slug       = $this->free_slug( $name );
		$actor      = get_current_user_id();

		$id = $this->teams->insert( $name, $slug, $description, $actor );
		if ( array() !== $member_ids ) {
			$this->teams->add_members( $id, $member_ids, $actor );
		}

		$team = $this->require_team( $id );

		$this->activity->log(
			'team.created',
			'team',
			$id,
			array(
				'after' => array(
					'name'        => $team->name,
					'slug'        => $team->slug,
					'description' => $team->description,
				),
			)
		);

		/**
		 * Fires after a team is created or changed.
		 *
		 * @param Team $team    The team.
		 * @param bool $created Whether it was just created.
		 */
		do_action( 'eorb_team_saved', $team, true );

		if ( array() !== $member_ids ) {
			$this->members_changed( $team, array(), $member_ids, array() );
		}

		return $team;
	}

	/**
	 * Rename a team and/or change its description. The slug stays (data-model.md §3.41).
	 *
	 * @param int         $id          Team ID.
	 * @param string|null $name        New name, or null to keep it.
	 * @param string|null $description New description, or null to keep it.
	 * @throws RestError `404`, `400 rest_invalid_param`, `409 eorb_team_exists`.
	 */
	public function update( int $id, ?string $name, ?string $description ): Team {
		$team = $this->require_team( $id );

		$changes = array();
		if ( null !== $name ) {
			$name = $this->valid_name( $name, $id );
			if ( $name !== $team->name ) {
				$changes['name'] = $name;
			}
		}
		if ( null !== $description && $description !== $team->description ) {
			$changes['description'] = $description;
		}

		if ( array() === $changes ) {
			return $team;
		}

		$this->teams->update( $id, $changes );
		$updated = $this->require_team( $id );

		$before = array();
		foreach ( array_keys( $changes ) as $key ) {
			$before[ $key ] = 'name' === $key ? $team->name : $team->description;
		}

		$this->activity->log(
			'team.updated',
			'team',
			$id,
			array(
				'before' => $before,
				'after'  => $changes,
			)
		);

		/** This action is documented in src/Core/Teams/TeamService.php */
		do_action( 'eorb_team_saved', $updated, false );

		return $updated;
	}

	/**
	 * Replace the member list.
	 *
	 * @param int          $id         Team ID.
	 * @param array<mixed> $member_ids Users who can view the Plan.
	 * @return array{team: Team, added: list<int>, removed: list<int>}
	 * @throws RestError `404`, `400 eorb_member_invalid`.
	 */
	public function set_members( int $id, array $member_ids ): array {
		$team       = $this->require_team( $id );
		$member_ids = $this->valid_members( $member_ids );

		$added   = array_values( array_diff( $member_ids, $team->member_ids ) );
		$removed = array_values( array_diff( $team->member_ids, $member_ids ) );

		if ( array() === $added && array() === $removed ) {
			return array(
				'team'    => $team,
				'added'   => array(),
				'removed' => array(),
			);
		}

		$this->teams->remove_members( $id, $removed );
		$this->teams->add_members( $id, $added, get_current_user_id() );

		$updated = $this->require_team( $id );
		$this->members_changed( $updated, $team->member_ids, $added, $removed );

		return array(
			'team'    => $updated,
			'added'   => $added,
			'removed' => $removed,
		);
	}

	/**
	 * Where the team is used as a step assignee.
	 *
	 * @param int $id Team ID.
	 * @return Usage
	 */
	public function usage( int $id ): array {
		return $this->teams->usage( $id );
	}

	/**
	 * Soft-delete a team. When it is a step assignee, a replacement person or team is required
	 * and those steps move to it first (EO-SET-016).
	 *
	 * TODO(M1-T31, R79): workflow versions are immutable. Once the workflow service exists,
	 * publish a new version of each affected workflow with the replacement instead of
	 * editing the current version's steps in place; open step runs keep being reassigned.
	 *
	 * @param int        $id          Team ID.
	 * @param array|null $replacement `{type: user|team, value: int}` or null.
	 * @phpstan-param array<mixed>|null $replacement
	 * @return int Steps reassigned.
	 * @throws RestError `404`; `400 rest_invalid_param` (replacement); `409 eorb_team_in_use` with `data.used_by`.
	 */
	public function delete( int $id, ?array $replacement ): int {
		$team        = $this->require_team( $id );
		$replacement = null === $replacement ? null : $this->valid_replacement( $replacement, $id );
		$used_by     = $this->teams->usage( $id );
		$in_use      = array() !== $used_by['workflows'] || $used_by['open_steps'] > 0;

		if ( $in_use && null === $replacement ) {
			throw self::error(
				'eorb_team_in_use',
				__( 'This team is assigned to steps. Choose a person or team to take them over first.', 'editorialorbit' ),
				409,
				array( 'used_by' => $used_by )
			);
		}

		$reassigned = $in_use && null !== $replacement ? $this->teams->reassign( $id, $replacement ) : 0;

		$this->teams->soft_delete( $id );

		$this->activity->log(
			'team.deleted',
			'team',
			$id,
			array(
				'before' => array(
					'name'        => $team->name,
					'slug'        => $team->slug,
					'description' => $team->description,
					'member_ids'  => $team->member_ids,
				),
				'meta'   => array(
					'replacement'      => $replacement,
					'reassigned_steps' => $reassigned,
				),
			)
		);

		$deleted = $this->teams->find( $id, true ) ?? $team;

		/**
		 * Fires after a team is deleted (soft delete).
		 *
		 * @param Team       $team        The team.
		 * @param array|null $replacement `{type, value}` that took over its steps, or null.
		 */
		do_action( 'eorb_team_deleted', $deleted, $replacement );

		return $reassigned;
	}

	/**
	 * `deleted_user`: the user leaves every team; each change is logged as the system.
	 *
	 * @param int $user_id Deleted user.
	 */
	public function remove_deleted_user( int $user_id ): void {
		foreach ( $this->teams->remove_user( $user_id ) as $team_id ) {
			$team = $this->teams->find( $team_id );
			if ( null === $team ) {
				continue;
			}
			$before = array_values( array_unique( array_merge( $team->member_ids, array( $user_id ) ) ) );
			sort( $before );
			$this->members_changed( $team, $before, array(), array( $user_id ), 0 );
		}
	}

	/**
	 * Log and announce a member change.
	 *
	 * @param Team     $team     Team after the change.
	 * @param int[]    $before   Member IDs before.
	 * @param int[]    $added    Added user IDs.
	 * @param int[]    $removed  Removed user IDs.
	 * @param int|null $actor_id Actor (null = current user).
	 */
	private function members_changed( Team $team, array $before, array $added, array $removed, ?int $actor_id = null ): void {
		$args = array(
			'before' => array( 'member_ids' => $before ),
			'after'  => array( 'member_ids' => $team->member_ids ),
			'meta'   => array(
				'added'   => $added,
				'removed' => $removed,
			),
		);
		if ( null !== $actor_id ) {
			$args['actor_id'] = $actor_id;
		}

		$this->activity->log( 'team.members_changed', 'team', $team->id, $args );

		/**
		 * Fires after a team's members change.
		 *
		 * @param Team  $team    The team.
		 * @param int[] $added   Added user IDs.
		 * @param int[] $removed Removed user IDs.
		 */
		do_action( 'eorb_team_members_changed', $team, $added, $removed );
	}

	/**
	 * A live team, or `404 eorb_not_found`.
	 *
	 * @param int $id Team ID.
	 * @throws RestError When it doesn't exist or was deleted.
	 */
	private function require_team( int $id ): Team {
		$team = $this->teams->find( $id );
		if ( null === $team ) {
			throw self::error( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		return $team;
	}

	/**
	 * A trimmed name of 1–100 characters that no other live team has.
	 *
	 * @param string $name      Name.
	 * @param int    $except_id Team being renamed (0 when creating).
	 * @throws RestError `400 rest_invalid_param` or `409 eorb_team_exists`.
	 */
	private function valid_name( string $name, int $except_id ): string {
		$name   = trim( sanitize_text_field( $name ) );
		$length = mb_strlen( $name );

		if ( 0 === $length || $length > self::NAME_MAX ) {
			throw self::invalid( 'name', __( 'Give the team a name of 1 to 100 characters.', 'editorialorbit' ) );
		}

		$slug  = sanitize_title( $name );
		$owner = '' === $slug ? null : $this->teams->slug_owner( $slug );

		if ( $this->teams->name_taken( $name, $except_id )
			|| ( 0 === $except_id && null !== $owner && ! $owner['deleted'] )
		) {
			throw self::error(
				'eorb_team_exists',
				__( 'A team with this name already exists.', 'editorialorbit' ),
				409,
				array( 'params' => array( 'name' => __( 'A team with this name already exists.', 'editorialorbit' ) ) )
			);
		}

		return $name;
	}

	/**
	 * A unique slug for a new team; a deleted team keeps its slug, so the new one gets `-2`, `-3`…
	 *
	 * @param string $name Valid name.
	 */
	private function free_slug( string $name ): string {
		$base = sanitize_title( $name );
		if ( '' === $base ) {
			$base = 'team';
		}
		$base = substr( $base, 0, 90 );

		$slug   = $base;
		$suffix = 2;
		while ( null !== $this->teams->slug_owner( $slug ) ) {
			$slug = $base . '-' . $suffix;
			++$suffix;
		}

		return $slug;
	}

	/**
	 * Unique member IDs, each an existing user with `eorb_view_plan`.
	 *
	 * @param array<mixed> $member_ids Requested IDs.
	 * @return list<int>
	 * @throws RestError `400 eorb_member_invalid` with `data.invalid` (the refused IDs).
	 */
	private function valid_members( array $member_ids ): array {
		$ids     = array();
		$invalid = array();

		foreach ( $member_ids as $value ) {
			$id = is_numeric( $value ) ? (int) $value : 0;
			if ( $id <= 0 || false === get_userdata( $id ) || ! user_can( $id, 'eorb_view_plan' ) ) {
				$invalid[] = is_scalar( $value ) ? $value : null;
				continue;
			}
			$ids[ $id ] = $id;
		}

		if ( array() !== $invalid ) {
			throw self::error(
				'eorb_member_invalid',
				__( 'Some people can\'t be added: they don\'t exist or can\'t see the Plan.', 'editorialorbit' ),
				400,
				array( 'invalid' => $invalid )
			);
		}

		$ids = array_values( $ids );
		sort( $ids );

		return $ids;
	}

	/**
	 * A replacement assignee: another live team, or a user who can view the Plan.
	 *
	 * @param array<mixed> $replacement Requested replacement.
	 * @param int          $team_id     Team being deleted.
	 * @return Replacement
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function valid_replacement( array $replacement, int $team_id ): array {
		$type  = $replacement['type'] ?? null;
		$value = isset( $replacement['value'] ) && is_numeric( $replacement['value'] ) ? (int) $replacement['value'] : 0;

		$valid = ( 'team' === $type && $value !== $team_id && null !== $this->teams->find( $value ) )
			|| ( 'user' === $type && $value > 0 && false !== get_userdata( $value ) && user_can( $value, 'eorb_view_plan' ) );

		if ( ! $valid ) {
			throw self::invalid( 'replacement', __( 'Choose another team or a person who can see the Plan.', 'editorialorbit' ) );
		}

		return array(
			'type'  => (string) $type,
			'value' => $value,
		);
	}

	/**
	 * `400 rest_invalid_param` for one field.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 */
	private static function invalid( string $field, string $message ): RestError {
		return self::error(
			'rest_invalid_param',
			/* translators: %s: field name. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), $field ),
			400,
			array( 'params' => array( $field => $message ) )
		);
	}

	/**
	 * A RestError. Its message goes out as JSON; the screens escape it where they show it.
	 *
	 * @param string               $code    Code.
	 * @param string               $message Plain message.
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $data    Extra data.
	 */
	private static function error( string $code, string $message, int $status, array $data = array() ): RestError {
		return new RestError( $code, $message, $status, $data );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
