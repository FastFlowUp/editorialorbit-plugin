<?php
/**
 * CMP teams (importer-bundle.md §4.12, R47b).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Import\ImportContext;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Teams become `eorb_teams` rows (a team with the same slug is matched), members are added by
 * email match; unmatched members are listed in the report. Idempotent through
 * `eorb_import_map` entity `teams` (TC-IMP-002j). A team is not a WordPress role.
 */
final class TeamsImporter extends AbstractImporter {

	/**
	 * Build it.
	 *
	 * @param TeamRepository $teams Teams.
	 */
	public function __construct( private TeamRepository $teams ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'teams';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function exists( int $local_id ): bool {
		return null !== $this->teams->find( $local_id );
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function fingerprint( int $local_id ): ?array {
		$team = $this->teams->find( $local_id );

		return null === $team ? null : array(
			'name'        => $team->name,
			'description' => $team->description,
		);
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file.
	 * @param ImportContext        $context Run.
	 */
	public function import( array $record, string $file, ImportContext $context ): void {
		$this->guard(
			$context,
			$record,
			$file,
			function () use ( $record, $context ): void {
				$decision    = $this->decide( $record, $context );
				$action      = $decision['action'];
				$id          = $decision['local_id'];
				$name        = $this->fit( $context, sanitize_text_field( (string) $record['name'] ), 100, __( 'Team names', 'editorialorbit' ) );
				$description = sanitize_textarea_field( (string) ( $record['description'] ?? '' ) );

				if ( self::CREATE === $action ) {
					$slug  = sanitize_title( $name );
					$owner = '' === $slug ? null : $this->teams->slug_owner( $slug );
					if ( null !== $owner && ! $owner['deleted'] ) {
						$id = $owner['id'];
					} else {
						$id = $this->teams->insert( $name, self::free_slug( $this->teams, '' === $slug ? 'team' : $slug ), $description, $context->run_as() );
					}
				} elseif ( self::UPDATE === $action && null !== $id ) {
					$this->teams->update(
						$id,
						array(
							'name'        => $name,
							'description' => $description,
						)
					);
				} elseif ( self::CONFLICT === $action && null !== $id ) {
					$this->conflicted( $context, $record, $id );
				}

				if ( null === $id ) {
					throw new ImportFailure( 'eorb_import_failed', __( 'The team could not be saved.', 'editorialorbit' ) );
				}

				$this->members( $record, (int) $id, $context );
				$this->counted( $context, $action );
				if ( self::CREATE === $action || self::UPDATE === $action ) {
					$this->remember( $context, $record, 'team', (int) $id, $decision['source_hash'] );
				}
			}
		);
	}

	/**
	 * Add matched members; list the others.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param int                  $team_id Team.
	 * @param ImportContext        $context Run.
	 */
	private function members( array $record, int $team_id, ImportContext $context ): void {
		$user_ids = array();
		foreach ( (array) ( $record['member_user_source_ids'] ?? array() ) as $source_id ) {
			$user = $context->user( is_scalar( $source_id ) ? (string) $source_id : null );
			if ( null === $user ) {
				/* translators: 1: team name, 2: person's name. */
				$context->report->notice( sprintf( __( '%2$s isn\'t in the team "%1$s": they have no WordPress account with the same email.', 'editorialorbit' ), (string) $record['name'], (string) $context->user_label( (string) $source_id ) ) );
				continue;
			}
			$user_ids[] = $user;
		}

		$current = $this->teams->member_ids( $team_id );
		$missing = array_values( array_diff( array_unique( $user_ids ), $current ) );
		if ( array() !== $missing ) {
			$this->teams->add_members( $team_id, $missing, $context->run_as() );
		}
	}

	/**
	 * A slug no team uses.
	 *
	 * @param TeamRepository $teams Teams.
	 * @param string         $slug  Wanted slug.
	 */
	private static function free_slug( TeamRepository $teams, string $slug ): string {
		$slug      = substr( $slug, 0, 90 );
		$candidate = $slug;
		$n         = 2;
		while ( null !== $teams->slug_owner( $candidate ) && $n < 1000 ) {
			$candidate = $slug . '-' . $n;
			++$n;
		}

		return $candidate;
	}
}
