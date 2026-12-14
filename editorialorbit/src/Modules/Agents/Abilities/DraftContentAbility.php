<?php
/**
 * `draft-content` / `eorb_draft_content`: write a draft or revision into the task's editor
 * (EO-AGT-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use Closure;
use EditorialOrbit\Modules\Agents\Mcp\MarkdownConverter;
use EditorialOrbit\Modules\Workflows\Editor\DocSchema;
use EditorialOrbit\Modules\Workflows\Editor\VersionRepository;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON to agents, never as HTML.

/**
 * Converts the text (MarkdownConverter: Markdown → HTML → Kses → the editor's importer) and saves
 * it with `PUT /tasks/{id}/content` (R18 approval reset and every other rule of a human save),
 * then keeps a version "Draft from {agent}". With `suggest`, or when the task is In review or
 * later, the change is written as suggested edits (`eoInsertion`/`eoDeletion` marks, EO-WF-026)
 * that a person accepts. Writing never publishes: the content sync writes only accepted text, and
 * pending suggestions never reach the post. `replace` and `append` are refused while someone
 * holds the soft edit lock. Search title, search description and excerpt fill empty fields; for
 * filled ones the agent's values are posted as a comment for a person to use (R513).
 */
final class DraftContentAbility extends Ability {

	public const MAX_BODY = 100000;

	/**
	 * Build the ability.
	 *
	 * @param RestBridge        $rest      REST routes.
	 * @param MarkdownConverter $converter Text to editor content.
	 * @param Closure           $versions Content versions.
	 * @param Closure           $agent     The agent's name.
	 * @param Closure|null      $agent_id  The agent's connection ID.
	 */
	public function __construct( RestBridge $rest, private MarkdownConverter $converter, private Closure $versions, private Closure $agent, private ?Closure $agent_id = null ) {
		parent::__construct( $rest );
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'draft-content';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'Write a draft', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return 'Write Markdown or HTML (up to 100,000 characters) into a task\'s editor. mode "replace" replaces the text, "append" adds to the end, "suggest" adds suggested edits for a person to accept. Tasks In review or later always get suggestions. It never publishes. Optional title, excerpt, seo_title and seo_description fill empty fields only.';
	}

	/**
	 * {@inheritDoc}
	 */
	public function kind(): string {
		return 'write';
	}

	/**
	 * {@inheritDoc}
	 */
	public function refusal_phrase(): string {
		return __( 'write drafts', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function input_properties(): array {
		return array(
			'task'            => self::task_ref(),
			'format'          => array(
				'type'    => 'string',
				'enum'    => array( 'markdown', 'html' ),
				'default' => 'markdown',
			),
			'body'            => array(
				'type'      => 'string',
				'maxLength' => self::MAX_BODY,
			),
			'mode'            => array(
				'type' => 'string',
				'enum' => array( 'replace', 'append', 'suggest' ),
			),
			'title'           => array(
				'type'      => 'string',
				'maxLength' => 200,
			),
			'excerpt'         => array(
				'type'      => 'string',
				'maxLength' => 2000,
			),
			'seo_title'       => array(
				'type'      => 'string',
				'maxLength' => 200,
			),
			'seo_description' => array(
				'type'      => 'string',
				'maxLength' => 500,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function required(): array {
		return array( 'task', 'body', 'mode' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function output_schema(): array {
		$strings = array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		);

		return self::object(
			array(
				'task'                => self::task_summary_schema(),
				'version'             => array( 'type' => 'integer' ),
				'mode_applied'        => array(
					'type' => 'string',
					'enum' => array( 'replace', 'append', 'suggest' ),
				),
				'suggestions_created' => array( 'type' => 'integer' ),
				'fields_filled'       => $strings,
				'fields_suggested'    => $strings,
			),
			array( 'task', 'version', 'mode_applied', 'suggestions_created', 'fields_filled', 'fields_suggested' )
		);
	}

	/**
	 * Whether the person has the capabilities the route needs.
	 *
	 * @param WP_User $user Person.
	 */
	public function available_to( WP_User $user ): bool {
		return user_can( $user, 'eorb_view_plan' );
	}

	/**
	 * Do the work as the current user.
	 *
	 * @param array<string, mixed> $args Validated arguments.
	 * @throws AbilityError On a refusal or failure.
	 */
	public function execute( array $args ): AbilityResult {
		$task = $this->rest->task( $args['task'] );
		$id   = (int) $task['id'];
		if ( empty( $task['can']['edit'] ) ) {
			throw new AbilityError( 'eorb_forbidden', __( 'You can\'t edit this task.', 'editorialorbit' ) );
		}

		$content = $this->rest->call( 'GET', '/tasks/' . $id . '/content', array(), true );
		if ( ! is_array( $content ) || ! is_array( $content['doc'] ?? null ) ) {
			throw new AbilityError( 'eorb_detached', __( 'This task is edited in WordPress, not in EditorialOrbit.', 'editorialorbit' ) );
		}

		$mode    = (string) $args['mode'];
		$status  = RestBridge::status( (string) ( $task['status'] ?? 'draft' ), ! empty( $task['is_sent_back'] ) );
		$suggest = 'suggest' === $mode || in_array( $status, array( 'in_review', 'approved', 'scheduled', 'published' ), true );

		$holder = is_array( $content['editing'] ?? null ) && is_array( $content['editing']['user'] ?? null ) ? (int) ( $content['editing']['user']['id'] ?? 0 ) : 0;
		if ( ! $suggest && $holder > 0 && get_current_user_id() !== $holder ) {
			throw new AbilityError( 'eorb_soft_locked', __( 'Someone is editing this task. Try `suggest` instead.', 'editorialorbit' ) );
		}

		$old   = is_array( $content['doc']['content'] ?? null ) ? $content['doc']['content'] : array();
		$new   = $this->converter->to_doc( (string) $args['body'], (string) ( $args['format'] ?? 'markdown' ) );
		$added = is_array( $new['content'] ?? null ) ? $new['content'] : array();

		$created = 0;
		if ( $suggest ) {
			$stamp = array(
				'user_id' => get_current_user_id(),
				'at'      => gmdate( 'c' ),
			);
			$keep  = $old;
			if ( 'append' !== $mode ) {
				$keep = self::mark_blocks( $old, 'eoDeletion', $stamp, $created );
			}
			$added = self::mark_blocks( $added, 'eoInsertion', $stamp, $created );
			$doc   = array_merge( $keep, $added );
		} elseif ( 'append' === $mode ) {
			$doc = array_merge( $old, $added );
		} else {
			$doc = $added;
		}
		$doc = array(
			'type'    => 'doc',
			'content' => array() === $doc ? DocSchema::empty_doc()['content'] : $doc,
		);

		$body      = array(
			'doc'              => $doc,
			'expected_version' => (int) $content['version'],
		);
		$filled    = array();
		$suggested = array();
		$seo       = is_array( $content['seo'] ?? null ) ? $content['seo'] : (array) ( $content['seo'] ?? array() );
		foreach ( array(
			'seo_title'       => array( 'title', __( 'Search title', 'editorialorbit' ) ),
			'seo_description' => array( 'description', __( 'Search description', 'editorialorbit' ) ),
		) as $field => [ $key, $label ] ) {
			if ( ! isset( $args[ $field ] ) || '' === trim( (string) $args[ $field ] ) ) {
				continue;
			}
			if ( '' === trim( (string) ( $seo[ $key ] ?? '' ) ) ) {
				$seo[ $key ] = sanitize_text_field( (string) $args[ $field ] );
				$filled[]    = $field;
			} else {
				$suggested[ $field ] = array( $label, (string) $args[ $field ] );
			}
		}
		if ( array() !== $filled ) {
			$body['seo'] = $seo;
		}
		if ( isset( $args['excerpt'] ) && '' !== trim( (string) $args['excerpt'] ) ) {
			if ( '' === trim( (string) ( $content['excerpt'] ?? '' ) ) ) {
				$body['excerpt'] = sanitize_textarea_field( (string) $args['excerpt'] );
				$filled[]        = 'excerpt';
			} else {
				$suggested['excerpt'] = array( __( 'Excerpt', 'editorialorbit' ), (string) $args['excerpt'] );
			}
		}
		if ( isset( $args['title'] ) && '' !== trim( (string) $args['title'] ) && trim( (string) $args['title'] ) !== (string) ( $task['title'] ?? '' ) ) {
			$suggested['title'] = array( __( 'Title', 'editorialorbit' ), (string) $args['title'] );
		}

		$saved = $this->rest->call( 'PUT', '/tasks/' . $id . '/content', $body, true );

		if ( array() !== $suggested ) {
			$lines = array();
			foreach ( $suggested as [ $label, $value ] ) {
				$lines[] = $label . ': ' . sanitize_text_field( $value );
			}
			$this->rest->dispatch(
				'POST',
				'/tasks/' . $id . '/comments',
				array(
					/* translators: %s: suggested values, one per line. */
					'body' => sprintf( __( "Suggested by the agent, not applied because these fields already have text:\n%s", 'editorialorbit' ), implode( "\n", $lines ) ),
				)
			);
		}

		$version = $this->keep_version( $id, (int) ( $content['content_id'] ?? 0 ) );

		/** This action is documented in src/Modules/Ai (EO-AI-015: provenance of accepted AI text). */
		do_action(
			'eorb_ai_decision',
			'agent_draft',
			'accepted',
			get_current_user_id(),
			array(
				'task_id'         => $id,
				'part'            => 'body',
				'chars'           => mb_strlen( (string) $args['body'] ),
				'agent_client_id' => null === $this->agent_id ? null : ( $this->agent_id )(),
				'provider'        => 'agent',
				'model'           => mb_substr( ( $this->agent )(), 0, 60 ),
			)
		);

		$applied = $suggest ? 'suggest' : $mode;
		$summary = RestBridge::summary( $this->rest->task( $id ) );

		return new AbilityResult(
			array(
				'task'                => $summary,
				'version'             => $version ?? ( is_array( $saved ) ? (int) ( $saved['version'] ?? 0 ) : 0 ),
				'mode_applied'        => $applied,
				'suggestions_created' => $created,
				'fields_filled'       => $filled,
				'fields_suggested'    => array_keys( $suggested ),
			),
			'suggest' === $applied
				/* translators: 1: number, 2: reference, 3: title. */
				? sprintf( __( 'Added %1$d suggested edits to %2$s "%3$s". A person can accept them in the editor.', 'editorialorbit' ), $created, $summary['ref'], $summary['title'] )
				/* translators: 1: reference, 2: title. */
				: sprintf( __( 'Saved a new draft in %1$s "%2$s".', 'editorialorbit' ), $summary['ref'], $summary['title'] ),
			$id
		);
	}

	/**
	 * Keep the saved content as a version labelled "Draft from {agent}".
	 *
	 * @param int $task_id    Task.
	 * @param int $content_id Content row.
	 */
	private function keep_version( int $task_id, int $content_id ): ?int {
		$versions = ( $this->versions )();
		if ( null === $versions || $content_id <= 0 ) {
			return null;
		}
		$fresh = $this->rest->call( 'GET', '/tasks/' . $task_id . '/content', array(), true );
		if ( ! is_array( $fresh ) || ! is_array( $fresh['doc'] ?? null ) ) {
			return null;
		}
		/* translators: %s: agent name. */
		$label = sprintf( __( 'Draft from %s', 'editorialorbit' ), ( $this->agent )() );

		return $versions->add( $content_id, DocSchema::canonical( $fresh['doc'] ), (string) ( $fresh['title'] ?? '' ), mb_substr( $label, 0, 100 ), null, null, get_current_user_id() )->version;
	}

	/**
	 * Add a suggestion mark to every text node of the blocks; one mark ID per top-level block.
	 *
	 * @param array<int, mixed>               $blocks  Blocks.
	 * @param string                          $mark    `eoInsertion` or `eoDeletion`.
	 * @param array{user_id: int, at: string} $stamp   Who and when.
	 * @param int                             $created Count of suggestions, increased.
	 * @return list<mixed>
	 */
	private static function mark_blocks( array $blocks, string $mark, array $stamp, int &$created ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$id     = 'agt' . strtolower( wp_generate_password( 12, false ) );
			$marked = false;
			$block  = self::mark_node(
				$block,
				array(
					'type'  => $mark,
					'attrs' => array( 'mark_id' => $id ) + $stamp,
				),
				$marked
			);
			if ( $marked ) {
				++$created;
				$out[] = $block;
			} elseif ( 'eoDeletion' === $mark ) {
				$out[] = $block; // Images and rules stay; a person removes them by hand.
			}
			// An inserted block without text (an image) can't be a suggestion: left out.
		}

		return $out;
	}

	/**
	 * Add a mark to the text nodes inside a node.
	 *
	 * @param array<string, mixed> $node   Node.
	 * @param array<string, mixed> $mark   Mark.
	 * @param bool                 $marked Whether any text was marked.
	 * @return array<string, mixed>
	 */
	private static function mark_node( array $node, array $mark, bool &$marked ): array {
		if ( 'text' === ( $node['type'] ?? '' ) ) {
			$marks = is_array( $node['marks'] ?? null ) ? $node['marks'] : array();
			foreach ( $marks as $existing ) {
				if ( is_array( $existing ) && in_array( $existing['type'] ?? '', array( 'eoInsertion', 'eoDeletion' ), true ) ) {
					return $node; // Already a suggestion.
				}
			}
			$marks[]       = $mark;
			$node['marks'] = $marks;
			$marked        = true;

			return $node;
		}
		if ( is_array( $node['content'] ?? null ) ) {
			foreach ( $node['content'] as $index => $child ) {
				if ( is_array( $child ) ) {
					$node['content'][ $index ] = self::mark_node( $child, $mark, $marked );
				}
			}
		}

		return $node;
	}
}
