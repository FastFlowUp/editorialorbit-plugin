<?php
/**
 * Task briefs: save, delete, history and "Updated since you started" (EO-BRF-001, EO-BRF-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Briefs;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Every change to a task brief goes through here. Saving never changes the task's status
 * (R51a); it sets `has_brief` on create and clears it on delete. Every save is logged with the
 * changed sections and their previous values (EO-BRF-007); a delete is logged with the full
 * contents (BRF rule 1). Saving records the new version as seen by the person who saved it.
 *
 * `PUT` merges: sections sent replace the stored ones, an empty value clears one, sections not
 * sent are kept (so answers to sections removed from the template are never lost, EO-BRF-003).
 * `links`, when sent, replaces the whole list.
 */
class BriefService {

	/**
	 * Most characters in one text section (BRF rule 4).
	 */
	public const MAX_SECTION_LENGTH = 10000;

	/**
	 * Most reference links (BRF rule 4).
	 */
	public const MAX_LINKS = 20;

	/**
	 * Most characters in a link label.
	 */
	private const MAX_LABEL_LENGTH = 200;

	/**
	 * Highest accepted target word count.
	 */
	private const MAX_WORD_COUNT = 100000;

	/**
	 * User option: `{task_id: version}` of the brief versions each user has opened.
	 */
	public const SEEN_KEY = 'eorb_brief_seen';

	/**
	 * Most entries kept in `eorb_brief_seen` (data-model.md §7).
	 */
	private const MAX_SEEN = 500;

	/**
	 * The section that must be filled for a brief to be saved (EO-BRF-001).
	 */
	public const OBJECTIVE = 'objective';

	/**
	 * Storage.
	 *
	 * @var BriefRepository
	 */
	private BriefRepository $briefs;

	/**
	 * Templates.
	 *
	 * @var BriefTemplates
	 */
	private BriefTemplates $templates;

	/**
	 * Tasks, for `has_brief`.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * History.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Build the service.
	 *
	 * @param BriefRepository $briefs    Storage.
	 * @param BriefTemplates  $templates Templates.
	 * @param TaskRepository  $tasks     Tasks.
	 * @param ActivityLogger  $activity  History.
	 */
	public function __construct( BriefRepository $briefs, BriefTemplates $templates, TaskRepository $tasks, ActivityLogger $activity ) {
		$this->briefs    = $briefs;
		$this->templates = $templates;
		$this->tasks     = $tasks;
		$this->activity  = $activity;
	}

	/**
	 * The task's brief, or null.
	 *
	 * @param int $task_id Task ID.
	 */
	public function find_for_task( int $task_id ): ?Brief {
		return $this->briefs->find_by_task( $task_id );
	}

	/**
	 * Create or update the task's brief.
	 *
	 * @param Task                 $task    Task.
	 * @param array<string, mixed> $input   `sections?`, `links?`, `ai_accepted?`.
	 * @param int                  $user_id Who saves.
	 * @return array{brief: Brief, created: bool}
	 * @throws RestError `400 rest_invalid_param` with per-field messages; `409 eorb_conflict` when
	 *                   someone else saved at the same moment.
	 */
	public function save( Task $task, array $input, int $user_id ): array {
		$existing = $this->briefs->find_by_task( $task->id );

		$errors   = array();
		$sections = null === $existing ? array() : $existing->sections;
		$changes  = array();
		if ( array_key_exists( 'sections', $input ) ) {
			$changes = $this->clean_sections( $input['sections'], $errors );
		}
		foreach ( $changes as $key => $value ) {
			if ( '' === $value ) {
				unset( $sections[ $key ] );
			} else {
				$sections[ $key ] = $value;
			}
		}

		$links = null === $existing ? array() : $existing->links;
		if ( array_key_exists( 'links', $input ) ) {
			$links = self::clean_links( $input['links'], $errors );
		}

		$ai_accepted = array();
		if ( isset( $input['ai_accepted'] ) && is_array( $input['ai_accepted'] ) ) {
			$ai_accepted = array_values( array_filter( $input['ai_accepted'], 'is_string' ) );
		}

		if ( ! isset( $sections[ self::OBJECTIVE ] ) || '' === trim( (string) $sections[ self::OBJECTIVE ] ) ) {
			$errors[ 'sections.' . self::OBJECTIVE ] = $errors[ 'sections.' . self::OBJECTIVE ] ?? __( 'Add the objective.', 'editorialorbit' );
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

		$before  = null === $existing ? array() : $existing->sections;
		$changed = self::changed_keys( $before, $sections );
		if ( ( null === $existing ? array() : $existing->links ) !== $links ) {
			$changed[] = 'links';
		}

		$meta     = null === $existing ? array() : $existing->section_meta;
		$accepted = array();
		foreach ( $changed as $key ) {
			if ( in_array( $key, $ai_accepted, true ) && array_key_exists( $key, $sections ) ) {
				$meta[ $key ] = array(
					'source'   => 'ai',
					'accepted' => true,
				);
				$accepted[]   = $key;
			} elseif ( isset( $meta[ $key ] ) ) {
				unset( $meta[ $key ] ); // Edited by a person: no longer an AI suggestion as given.
			}
		}

		if ( null === $existing ) {
			$template = $this->templates->for_post_type( $task->post_type );
			$this->briefs->insert_for_task( $task->id, $template['key'], $sections, $links, $meta, $user_id );
			$brief = $this->briefs->find_by_task( $task->id );
			if ( null === $brief ) {
				throw new RestError( 'eorb_conflict', __( 'The brief couldn\'t be saved. Try again.', 'editorialorbit' ), 409 );
			}

			if ( ! $task->has_brief ) {
				$this->tasks->update( $task->id, array( 'has_brief' => 1 ) );
			}

			$this->activity->log(
				'brief.created',
				'brief',
				$brief->id,
				array(
					'task_id' => $task->id,
					'after'   => $brief->contents(),
					'meta'    => array(
						'changed_sections' => $changed,
						'version'          => $brief->version,
					),
				)
			);
			$this->log_ai_accepted( $brief, $accepted );
			$this->mark_seen( $user_id, $task->id, $brief->version );
			$this->fire_saved( $brief, $changed, true );

			return array(
				'brief'   => $brief,
				'created' => true,
			);
		}

		if ( array() === $changed ) {
			return array(
				'brief'   => $existing,
				'created' => false,
			);
		}

		if ( ! $this->briefs->update_contents( $existing, $sections, $links, $meta, $user_id ) ) {
			throw new RestError( 'eorb_conflict', __( 'Someone else changed this brief. Reload to see their changes.', 'editorialorbit' ), 409 );
		}

		$brief = $this->briefs->find_by_task( $task->id ) ?? $existing;

		$previous = array();
		$current  = array();
		foreach ( $changed as $key ) {
			if ( 'links' === $key ) {
				$previous['links'] = $existing->links;
				$current['links']  = $brief->links;
				continue;
			}
			$previous[ $key ] = $existing->sections[ $key ] ?? '';
			$current[ $key ]  = $brief->sections[ $key ] ?? '';
		}

		$this->activity->log(
			'brief.updated',
			'brief',
			$brief->id,
			array(
				'task_id' => $task->id,
				'before'  => $previous,
				'after'   => $current,
				'meta'    => array(
					'changed_sections' => $changed,
					'version'          => $brief->version,
				),
			)
		);
		$this->log_ai_accepted( $brief, $accepted );
		$this->mark_seen( $user_id, $task->id, $brief->version ); // Your own edit is never "Updated since you started".
		$this->fire_saved( $brief, $changed, false );

		return array(
			'brief'   => $brief,
			'created' => false,
		);
	}

	/**
	 * Whether the user may delete the brief: its author or `eorb_edit_all_tasks` (BRF rule 1).
	 *
	 * @param Brief $brief   Brief.
	 * @param int   $user_id User.
	 */
	public function can_delete( Brief $brief, int $user_id ): bool {
		return $user_id > 0 && ( $brief->author_id === $user_id || user_can( $user_id, 'eorb_edit_all_tasks' ) );
	}

	/**
	 * Delete the brief, logging its full contents (BRF rule 1). The task's status is unchanged.
	 *
	 * @param Brief $brief Brief.
	 */
	public function delete( Brief $brief ): void {
		$this->briefs->delete( $brief );

		if ( null !== $brief->task_id ) {
			$this->tasks->update( $brief->task_id, array( 'has_brief' => 0 ) );
		}

		$this->activity->log(
			'brief.deleted',
			'brief',
			$brief->id,
			array(
				'task_id' => $brief->task_id,
				'before'  => $brief->contents() + array(
					'template_key' => $brief->template_key,
					'version'      => $brief->version,
					'author_id'    => $brief->author_id,
				),
			)
		);

		/**
		 * Fires after a brief is deleted.
		 *
		 * @param Brief $brief The deleted brief.
		 */
		do_action( 'eorb_brief_deleted', $brief );
	}

	/**
	 * Record that the user opened this version of the task's brief (EO-BRF-007).
	 *
	 * @param int $user_id User.
	 * @param int $task_id Task ID.
	 * @param int $version Brief version.
	 * @return int The stored version.
	 */
	public function mark_seen( int $user_id, int $task_id, int $version ): int {
		$seen = $this->seen_map( $user_id );

		unset( $seen[ $task_id ] ); // Re-add at the end: the oldest entries are pruned first.
		$seen[ $task_id ] = $version;

		if ( count( $seen ) > self::MAX_SEEN ) {
			$seen = array_slice( $seen, -self::MAX_SEEN, null, true );
		}

		update_user_option( $user_id, self::SEEN_KEY, Json::encode( (object) $seen ) );

		return $version;
	}

	/**
	 * The brief version the user last opened on the task (0 = never).
	 *
	 * @param int $user_id User.
	 * @param int $task_id Task ID.
	 */
	public function seen_version( int $user_id, int $task_id ): int {
		return $this->seen_map( $user_id )[ $task_id ] ?? 0;
	}

	/**
	 * "Updated since you started" (EO-BRF-007): drafting has started, the brief changed after
	 * the version recorded then, and the user hasn't opened the newer version. Edits made before
	 * drafting started never count (TC-BRF-007d).
	 *
	 * @param int   $user_id User.
	 * @param Brief $brief   Brief.
	 */
	public function updated_since_start( int $user_id, Brief $brief ): bool {
		if ( null === $brief->task_id ) {
			return false;
		}

		$at_draft = $this->briefs->version_at_draft( $brief->task_id );
		if ( null === $at_draft ) {
			return false;
		}

		return $brief->version > max( $at_draft, $this->seen_version( $user_id, $brief->task_id ) );
	}

	/**
	 * A one-line summary for the task shape: the objective, shortened (`brief_summary`).
	 *
	 * @param Brief $brief Brief.
	 */
	public static function summary( Brief $brief ): string {
		$objective = trim( preg_replace( '/\s+/', ' ', (string) ( $brief->sections[ self::OBJECTIVE ] ?? '' ) ) ?? '' );

		return wp_html_excerpt( $objective, 140, mb_strlen( $objective ) > 140 ? '…' : '' );
	}

	/**
	 * The `eorb_brief_seen` map.
	 *
	 * @param int $user_id User.
	 * @return array<int, int> Task ID => version, oldest first.
	 */
	private function seen_map( int $user_id ): array {
		$raw  = get_user_option( self::SEEN_KEY, $user_id );
		$map  = Json::decode_or( is_string( $raw ) ? $raw : null, array() );
		$seen = array();

		foreach ( is_array( $map ) ? $map : array() as $task_id => $version ) {
			if ( is_numeric( $task_id ) && is_numeric( $version ) ) {
				$seen[ (int) $task_id ] = (int) $version;
			}
		}

		return $seen;
	}

	/**
	 * Validate and sanitise the sent sections. Text is stored as plain text (tags stripped,
	 * line breaks kept) and escaped wherever it is shown (TC-BRF-001j).
	 *
	 * @param mixed                 $raw    Sent `sections`.
	 * @param array<string, string> $errors Field errors, added to.
	 * @return array<string, string|int> Key => value; `''` clears the section.
	 */
	private function clean_sections( $raw, array &$errors ): array {
		if ( ! is_array( $raw ) ) {
			$errors['sections'] = __( 'Sections must be an object.', 'editorialorbit' );
			return array();
		}

		$standard = $this->templates->text_keys();
		$clean    = array();

		foreach ( $raw as $key => $value ) {
			$key   = (string) $key;
			$field = 'sections.' . $key;

			if ( ! in_array( $key, $standard, true ) && 1 !== preg_match( '/^custom_[a-z0-9_]{1,50}$/', $key ) ) {
				$errors[ $field ] = __( 'This section doesn\'t exist.', 'editorialorbit' );
				continue;
			}

			if ( null === $value || '' === $value ) {
				$clean[ $key ] = '';
				continue;
			}

			if ( BriefTemplates::WORD_COUNT === $key ) {
				if ( ! is_numeric( $value ) || (int) $value != $value || (int) $value < 0 || (int) $value > self::MAX_WORD_COUNT ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "1200" and 1200 are both whole numbers.
					$errors[ $field ] = __( 'Enter a whole number of words.', 'editorialorbit' );
					continue;
				}
				$clean[ $key ] = 0 === (int) $value ? '' : (int) $value;
				continue;
			}

			if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
				$errors[ $field ] = __( 'Enter text.', 'editorialorbit' );
				continue;
			}

			$value = (string) $value;
			if ( mb_strlen( $value ) > self::MAX_SECTION_LENGTH ) {
				/* translators: %s: maximum number of characters. */
				$errors[ $field ] = sprintf( __( 'Keep it under %s characters.', 'editorialorbit' ), number_format_i18n( self::MAX_SECTION_LENGTH ) );
				continue;
			}

			$clean[ $key ] = trim( sanitize_textarea_field( $value ) );
		}

		return $clean;
	}

	/**
	 * Validate and sanitise the reference links: http or https only (TC-BRF-001f), at most 20.
	 *
	 * @param mixed                 $raw    Sent `links`.
	 * @param array<string, string> $errors Field errors, added to.
	 * @return list<array{url: string, label: string}>
	 */
	private static function clean_links( $raw, array &$errors ): array {
		if ( null === $raw ) {
			return array();
		}

		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			$errors['links'] = __( 'Links must be a list.', 'editorialorbit' );
			return array();
		}

		if ( count( $raw ) > self::MAX_LINKS ) {
			/* translators: %d: maximum number of links. */
			$errors['links'] = sprintf( __( 'Add up to %d links.', 'editorialorbit' ), self::MAX_LINKS );
			return array();
		}

		$links = array();
		foreach ( $raw as $index => $link ) {
			$url   = is_array( $link ) && isset( $link['url'] ) && is_string( $link['url'] ) ? trim( $link['url'] ) : '';
			$label = is_array( $link ) && isset( $link['label'] ) && is_string( $link['label'] ) ? trim( sanitize_text_field( $link['label'] ) ) : '';

			$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
			$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || esc_url_raw( $url, array( 'http', 'https' ) ) !== $url ) {
				$errors[ 'links.' . $index . '.url' ] = __( 'Enter a valid URL.', 'editorialorbit' );
				continue;
			}

			if ( mb_strlen( $label ) > self::MAX_LABEL_LENGTH ) {
				/* translators: %d: maximum number of characters. */
				$errors[ 'links.' . $index . '.label' ] = sprintf( __( 'Keep it under %d characters.', 'editorialorbit' ), self::MAX_LABEL_LENGTH );
				continue;
			}

			$links[] = array(
				'url'   => $url,
				'label' => $label,
			);
		}

		return $links;
	}

	/**
	 * Section keys whose values differ.
	 *
	 * @param array<string, string|int> $before Old sections.
	 * @param array<string, string|int> $after  New sections.
	 * @return list<string>
	 */
	private static function changed_keys( array $before, array $after ): array {
		$changed = array();

		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
			if ( (string) ( $before[ $key ] ?? '' ) !== (string) ( $after[ $key ] ?? '' ) ) {
				$changed[] = (string) $key;
			}
		}

		return $changed;
	}

	/**
	 * Log `brief.ai_accepted` when AI suggestions were saved unedited (EO-AI-003).
	 *
	 * @param Brief    $brief    Brief.
	 * @param string[] $accepted Section keys.
	 */
	private function log_ai_accepted( Brief $brief, array $accepted ): void {
		if ( array() === $accepted ) {
			return;
		}

		$this->activity->log(
			'brief.ai_accepted',
			'brief',
			$brief->id,
			array(
				'task_id' => $brief->task_id,
				'meta'    => array( 'sections' => $accepted ),
			)
		);
	}

	/**
	 * Fire `eorb_brief_saved`.
	 *
	 * @param Brief    $brief   Brief.
	 * @param string[] $changed Changed section keys (`links` included).
	 * @param bool     $created Whether it was just created.
	 */
	private function fire_saved( Brief $brief, array $changed, bool $created ): void {
		/**
		 * Fires after a brief is created or changed.
		 *
		 * @param Brief    $brief            The brief.
		 * @param string[] $changed_sections Changed section keys (`links` included).
		 * @param bool     $created          Whether it was just created.
		 */
		do_action( 'eorb_brief_saved', $brief, $changed, $created );
	}
}
