<?php
/**
 * Editorial comments (importer-bundle.md §4.8).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Core\Security\Kses;
use EditorialOrbit\Modules\Import\ImportContext;
use EditorialOrbit\Modules\Plan\Comments\CommentRepository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Comments keep their author (email match, else "Imported user: name"), time and one level of
 * replies; bodies are sanitised like any comment (`Kses::comment()`); matched @mentions are
 * kept. `origin = import`, and no notification is sent (IMP rule 7).
 */
final class CommentsImporter extends AbstractImporter {

	/**
	 * Build it.
	 *
	 * @param CommentRepository $comments Comments.
	 */
	public function __construct( private CommentRepository $comments ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'comments';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param ImportContext $context Run.
	 */
	public function items( ImportContext $context ): array {
		$items = $context->bundle->items( 'comments' );
		usort( $items, static fn( array $a, array $b ): int => ( null === ( $a['record']['parent_source_id'] ?? null ) ? 0 : 1 ) <=> ( null === ( $b['record']['parent_source_id'] ?? null ) ? 0 : 1 ) );

		return $items;
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function exists( int $local_id ): bool {
		return null !== $this->comments->find( $local_id );
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function fingerprint( int $local_id ): ?array {
		$comment = $this->comments->find( $local_id );

		return null === $comment ? null : array( 'body' => $comment->body );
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
				$task_id = $context->local( 'tasks', self::str( $record['task_source_id'] ?? null ) );
				if ( null === $task_id ) {
					throw new ImportFailure( 'eorb_missing_task', __( 'Its task wasn\'t imported.', 'editorialorbit' ) );
				}

				$decision = $this->decide( $record, $context );
				$action   = $decision['action'];
				$id       = $decision['local_id'];
				$body     = trim( wp_kses( (string) ( $record['body_html'] ?? '' ), Kses::comment() ) );
				if ( '' === $body ) {
					$body = '—';
				}

				if ( self::CREATE === $action ) {
					$author   = $context->user( self::str( $record['author_user_source_id'] ?? null ) );
					$parent   = $context->local( 'comments', self::str( $record['parent_source_id'] ?? null ) );
					$mentions = array();
					foreach ( (array) ( $record['mentions'] ?? array() ) as $source_id ) {
						$user = $context->user( is_scalar( $source_id ) ? (string) $source_id : null );
						if ( null !== $user ) {
							$mentions[] = $user;
						}
					}
					$id = $this->comments->insert(
						array(
							'object_type'  => 'task',
							'object_id'    => $task_id,
							'task_id'      => $task_id,
							'parent_id'    => $parent,
							'author_id'    => $author ?? 0,
							'author_label' => null === $author ? $context->user_label( self::str( $record['author_user_source_id'] ?? null ), self::str( $record['author_name'] ?? null ) ) : null,
							'body'         => mb_substr( $body, 0, 5000 ),
							'kind'         => 'comment',
							'mentions'     => Json::encode( array_values( array_unique( $mentions ) ) ),
							'origin'       => 'import',
							'created_at'   => self::utc( $record['created_at'] ?? null ) ?? gmdate( 'Y-m-d H:i:s' ),
						)
					);
				} elseif ( self::UPDATE === $action && null !== $id ) {
					$this->comments->update( $id, array( 'body' => mb_substr( $body, 0, 5000 ) ) );
				} elseif ( self::CONFLICT === $action && null !== $id ) {
					$this->conflicted( $context, $record, $id );
				}

				if ( null === $id ) {
					throw new ImportFailure( 'eorb_import_failed', __( 'The comment could not be saved.', 'editorialorbit' ) );
				}
				if ( self::CREATE === $action || self::UPDATE === $action ) {
					$this->remember( $context, $record, 'comment', $id, $decision['source_hash'] );
				}
				$this->counted( $context, $action );
			}
		);
	}
}
