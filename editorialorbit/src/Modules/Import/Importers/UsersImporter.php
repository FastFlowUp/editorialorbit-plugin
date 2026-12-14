<?php
/**
 * The users map (importer-bundle.md §4.11, IMP rule 5).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Modules\Import\ImportContext;

defined( 'ABSPATH' ) || exit;

/**
 * People are matched to WordPress users by email only and never created. Unmatched people
 * are listed in the report with a suggested role for their CMP role (capabilities.md §5);
 * their history and comments show "Imported user: name".
 */
final class UsersImporter extends AbstractImporter {

	/**
	 * CMP role (lower case) → suggested WordPress role.
	 */
	private const ROLE_SUGGESTIONS = array(
		'admin'         => 'administrator',
		'administrator' => 'administrator',
		'owner'         => 'administrator',
		'editor'        => 'editor',
		'creator'       => 'editor',
		'approver'      => 'eorb_approver',
		'reviewer'      => 'eorb_approver',
		'contributor'   => 'author',
		'author'        => 'author',
		'viewer'        => 'subscriber',
		'guest'         => 'subscriber',
	);

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'users';
	}

	/**
	 * {@inheritDoc}
	 */
	public function map_entity(): ?string {
		return null;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function exists( int $local_id ): bool {
		return false !== get_userdata( $local_id );
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function fingerprint( int $local_id ): ?array {
		return null;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	public function plan( array $record, ImportContext $context ): string {
		$this->map_user( $record, $context );

		return self::SKIP;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file.
	 * @param ImportContext        $context Run.
	 */
	public function import( array $record, string $file, ImportContext $context ): void {
		$this->map_user( $record, $context );
		$context->report->count( 'users', 'skipped' );
	}

	/**
	 * Add one person to the report's user mapping.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	private function map_user( array $record, ImportContext $context ): void {
		$mapping = $context->report->get( 'user_mapping' );
		$mapping = is_array( $mapping ) ? $mapping : array();
		$seen    = (array) ( $mapping['seen'] ?? array() );
		$id      = (string) $record['source_id'];
		if ( isset( $seen[ $id ] ) ) {
			return;
		}
		$seen[ $id ] = true;

		$mapping['matched']          = (int) ( $mapping['matched'] ?? 0 );
		$mapping['unmatched']        = (array) ( $mapping['unmatched'] ?? array() );
		$mapping['role_suggestions'] = (array) ( $mapping['role_suggestions'] ?? array() );

		if ( null !== $context->user( $id ) ) {
			++$mapping['matched'];
		} else {
			$email                  = (string) ( $record['email'] ?? '' );
			$role                   = (string) ( $record['source_role'] ?? '' );
			$mapping['unmatched'][] = array(
				'source_id' => $id,
				'name'      => (string) ( $record['name'] ?? '' ),
				'email'     => $email,
			);
			if ( '' !== $role ) {
				$mapping['role_suggestions'][] = array(
					'email'     => $email,
					'cmp_role'  => $role,
					'suggested' => self::ROLE_SUGGESTIONS[ strtolower( trim( $role ) ) ] ?? 'author',
				);
			}
		}
		$mapping['seen'] = $seen;
		$context->report->set_user_mapping( $mapping );
	}
}
