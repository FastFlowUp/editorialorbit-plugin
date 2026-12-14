<?php
/**
 * Briefs (importer-bundle.md §4.7, BRF rule 6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Modules\Briefs\BriefRepository;
use EditorialOrbit\Modules\Import\ImportContext;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * One structured brief per task (`standard` template). Sections keep their keys; lists become
 * comma-separated text; answers without a matching section are appended to Notes as
 * "Label: answer" unless Notes already has them. Sets the task's `has_brief`.
 */
final class BriefsImporter extends AbstractImporter {

	/**
	 * Section keys of the standard template.
	 */
	private const SECTIONS = array( 'objective', 'audience', 'key_messages', 'primary_keyword', 'secondary_keywords', 'content_type', 'target_word_count', 'requirements', 'notes' );

	/**
	 * Build it.
	 *
	 * @param BriefRepository $briefs Briefs.
	 * @param TaskRepository  $tasks  Tasks.
	 */
	public function __construct( private BriefRepository $briefs, private TaskRepository $tasks ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'briefs';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function exists( int $local_id ): bool {
		return null !== $this->briefs->find( $local_id );
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function fingerprint( int $local_id ): ?array {
		$this->briefs->forget();
		$brief = $this->briefs->find( $local_id );

		return null === $brief ? null : array(
			'sections' => $brief->sections,
			'links'    => $brief->links,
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
				$task_id = $context->local( 'tasks', self::str( $record['task_source_id'] ?? null ) );
				if ( null === $task_id ) {
					throw new ImportFailure( 'eorb_missing_task', __( 'Its task wasn\'t imported.', 'editorialorbit' ) );
				}

				$decision = $this->decide( $record, $context );
				$action   = $decision['action'];
				$id       = $decision['local_id'];
				$sections = self::sections( $record );
				$links    = self::links( $record );
				$author   = $context->author( self::str( $record['author_user_source_id'] ?? null ) );

				if ( self::CREATE === $action ) {
					$existing = $this->briefs->find_by_task( $task_id );
					if ( null !== $existing ) {
						$this->briefs->update_contents( $existing, $sections, $links, array(), $author );
						$id = $existing->id;
					} else {
						$id = $this->briefs->insert_for_task( $task_id, 'standard', $sections, $links, array(), $author );
					}
				} elseif ( self::UPDATE === $action && null !== $id ) {
					$brief = $this->briefs->find( $id );
					if ( null !== $brief ) {
						$this->briefs->update_contents( $brief, $sections, $links, array(), $author );
					}
				} elseif ( self::CONFLICT === $action && null !== $id ) {
					$this->conflicted( $context, $record, $id );
				}

				if ( null === $id ) {
					throw new ImportFailure( 'eorb_import_failed', __( 'The brief could not be saved.', 'editorialorbit' ) );
				}

				if ( self::CREATE === $action || self::UPDATE === $action ) {
					$this->tasks->update( $task_id, array( 'has_brief' => 1 ) );
					$this->remember( $context, $record, 'brief', $id, $decision['source_hash'] );
				}
				$this->counted( $context, $action );
			}
		);
	}

	/**
	 * Section values.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<string, string|int>
	 */
	private static function sections( array $record ): array {
		$source = is_array( $record['sections'] ?? null ) ? $record['sections'] : array();
		$out    = array();
		foreach ( self::SECTIONS as $key ) {
			$value = $source[ $key ] ?? null;
			if ( null === $value || '' === $value ) {
				continue;
			}
			if ( 'target_word_count' === $key ) {
				if ( is_numeric( $value ) && (int) $value > 0 ) {
					$out[ $key ] = min( 100000, (int) $value );
				}
				continue;
			}
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
			}
			$out[ $key ] = trim( sanitize_textarea_field( (string) $value ) );
		}

		$notes = (string) ( $out['notes'] ?? '' );
		foreach ( (array) ( $record['unmapped'] ?? array() ) as $answer ) {
			if ( ! is_array( $answer ) ) {
				continue;
			}
			$line = trim( sanitize_text_field( (string) ( $answer['label'] ?? '' ) ) . ': ' . sanitize_textarea_field( (string) ( $answer['value'] ?? '' ) ) );
			if ( ': ' !== $line && ! str_contains( $notes, $line ) ) {
				$notes .= ( '' === $notes ? '' : "\n" ) . $line;
			}
		}
		if ( '' !== $notes ) {
			$out['notes'] = mb_substr( $notes, 0, 10000 );
		}

		return $out;
	}

	/**
	 * Reference links (http and https only, at most 20).
	 *
	 * @param array<string, mixed> $record Record.
	 * @return list<array{url: string, label: string}>
	 */
	private static function links( array $record ): array {
		$out = array();
		foreach ( (array) ( $record['links'] ?? array() ) as $link ) {
			$url = is_array( $link ) ? esc_url_raw( (string) ( $link['url'] ?? '' ), array( 'http', 'https' ) ) : '';
			if ( '' === $url ) {
				continue;
			}
			$out[] = array(
				'url'   => $url,
				'label' => sanitize_text_field( (string) ( $link['label'] ?? '' ) ),
			);
		}

		return array_slice( $out, 0, 20 );
	}
}
