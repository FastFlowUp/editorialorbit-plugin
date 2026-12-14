<?php
/**
 * Which disclosures a task needs, whether they are in its text, and the blocks "Add it for
 * me" adds (EO-SET-018).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Disclosures;

use Closure;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST inline errors).

/**
 * A rule applies when the task has any of its values: a label term (`label`, key = label type
 * slug), a WordPress category of the linked post (`category`, slugs) or a campaign, counting
 * the campaign's sub-campaigns (`campaign`, IDs: a task in a sub-campaign of a listed campaign
 * matches). Text is compared after normalise(): lower case, punctuation and spacing removed
 * (TC-SET-018d).
 *
 * @phpstan-import-type When from DisclosureRule
 * @phpstan-type Facts array{labels: array<string, list<string>>, categories: list<string>, campaigns: list<int>}
 * @phpstan-type Status array{rule_id: int, name: string, slug: string, mode: string, position: string, text: string, present: bool}
 */
final class DisclosureRules {

	public const MAX_VALUES  = 5;
	public const MAX_NAME    = 100;
	public const MAX_TEXT    = 1000;
	public const BLOCK_CLASS = 'eo-disclosure';
	public const OPEN_LIMIT  = 2000;

	/**
	 * Build the service.
	 *
	 * @param DisclosureRuleRepository $rules     Rules.
	 * @param Closure                  $labels    `fn( Task $task ): array<string, list<string>>` (label type → term slugs).
	 * @param Closure                  $campaigns `fn( Task $task ): list<int>` (the campaign and its ancestors).
	 * @param Closure                  $task      `fn( int $id ): ?Task`.
	 */
	public function __construct(
		private DisclosureRuleRepository $rules,
		private Closure $labels,
		private Closure $campaigns,
		private Closure $task
	) {}

	/**
	 * The rule store.
	 */
	public function repository(): DisclosureRuleRepository {
		return $this->rules;
	}

	/**
	 * Clean POST/PATCH input.
	 *
	 * @param array<string, mixed> $input   Sent fields.
	 * @param bool                 $partial PATCH: only the sent fields.
	 * @return array<string, mixed> Clean fields.
	 * @throws RestError `400 rest_invalid_param` with `data.params`.
	 */
	public function clean( array $input, bool $partial ): array {
		$errors = array();
		$clean  = array();

		if ( ! $partial || array_key_exists( 'name', $input ) ) {
			$name = is_string( $input['name'] ?? null ) ? sanitize_text_field( $input['name'] ) : '';
			if ( '' === $name || mb_strlen( $name ) > self::MAX_NAME ) {
				$errors['name'] = __( 'Give the rule a name of up to 100 characters.', 'editorialorbit' );
			}
			$clean['name'] = $name;
		}

		if ( ! $partial || array_key_exists( 'when', $input ) ) {
			$when  = is_array( $input['when'] ?? null ) ? DisclosureRule::clean_when( $input['when'] ) : array( 'rules' => array() );
			$count = 0;
			foreach ( $when['rules'] as $rule ) {
				$count += count( $rule['value'] );
				if ( 'label' === $rule['field'] && '' === $rule['key'] ) {
					$errors['when'] = __( 'Choose which label to look at.', 'editorialorbit' );
				}
			}
			if ( 0 === $count ) {
				$errors['when'] = __( 'Choose at least one label, category or campaign.', 'editorialorbit' );
			} elseif ( $count > self::MAX_VALUES ) {
				$errors['when'] = __( 'Choose up to 5 values.', 'editorialorbit' );
			}
			$clean['when'] = $when;
		}

		if ( ! $partial || array_key_exists( 'text', $input ) ) {
			$text = is_string( $input['text'] ?? null ) ? trim( wp_kses( $input['text'], self::allowed_html() ) ) : '';
			$size = mb_strlen( trim( wp_strip_all_tags( $text ) ) );
			if ( 0 === $size || mb_strlen( $text ) > self::MAX_TEXT ) {
				$errors['text'] = __( 'Write the note in 1 to 1,000 characters.', 'editorialorbit' );
			}
			$clean['text'] = $text;
		}

		if ( ! $partial || array_key_exists( 'mode', $input ) ) {
			$mode = $input['mode'] ?? DisclosureRule::MODE_CHECK;
			if ( ! in_array( $mode, DisclosureRule::MODES, true ) ) {
				$errors['mode'] = __( 'Choose how the note gets into the post.', 'editorialorbit' );
			}
			$clean['mode'] = is_string( $mode ) ? $mode : '';
		}

		if ( ! $partial || array_key_exists( 'position', $input ) ) {
			$position = $input['position'] ?? 'end';
			if ( ! in_array( $position, DisclosureRule::POSITIONS, true ) ) {
				$errors['position'] = __( 'Choose the start or the end of the post.', 'editorialorbit' );
			}
			$clean['position'] = is_string( $position ) ? $position : '';
		}

		if ( $partial && array_key_exists( 'active', $input ) ) {
			if ( ! is_bool( $input['active'] ) ) {
				$errors['active'] = __( 'Choose on or off.', 'editorialorbit' );
			}
			$clean['active'] = (bool) $input['active'];
		}

		if ( array() !== $errors ) {
			throw new RestError( 'rest_invalid_param', __( 'Some fields need a fix.', 'editorialorbit' ), 400, array( 'params' => $errors ) );
		}

		return $clean;
	}

	/**
	 * Tags allowed in a disclosure: links and simple emphasis.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		return array(
			'a'      => array(
				'href'   => true,
				'rel'    => true,
				'target' => true,
			),
			'strong' => array(),
			'em'     => array(),
		);
	}

	/**
	 * Lower case, no punctuation, single spaces (TC-SET-018d).
	 *
	 * @param string $text Text (HTML allowed).
	 */
	public static function normalise( string $text ): string {
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = mb_strtolower( $text );
		$text = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Whether a disclosure is in a text.
	 *
	 * @param DisclosureRule $rule Rule.
	 * @param string         $text The post's text.
	 */
	public static function present( DisclosureRule $rule, string $text ): bool {
		$needle = self::normalise( $rule->text );

		return '' !== $needle && str_contains( ' ' . self::normalise( $text ) . ' ', ' ' . $needle . ' ' );
	}

	/**
	 * What a task has that rules can match.
	 *
	 * @param Task $task Task.
	 * @phpstan-return Facts
	 */
	public function facts( Task $task ): array {
		$categories = array();
		if ( null !== $task->post_id ) {
			$terms = get_the_terms( $task->post_id, 'category' );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$categories[] = (string) $term->slug;
			}
		}

		$labels    = ( $this->labels )( $task );
		$campaigns = ( $this->campaigns )( $task );

		return array(
			'labels'     => is_array( $labels ) ? $labels : array(),
			'categories' => $categories,
			'campaigns'  => is_array( $campaigns ) ? array_values( array_map( 'intval', $campaigns ) ) : array(),
		);
	}

	/**
	 * Whether a rule applies to these facts.
	 *
	 * @param DisclosureRule $rule  Rule.
	 * @param array          $facts facts().
	 * @phpstan-param Facts $facts
	 */
	public static function applies( DisclosureRule $rule, array $facts ): bool {
		if ( ! $rule->active ) {
			return false;
		}
		foreach ( $rule->when['rules'] as $when ) {
			$values = $when['value'];
			if ( 'label' === $when['field'] && array() !== array_intersect( $values, $facts['labels'][ $when['key'] ] ?? array() ) ) {
				return true;
			}
			if ( 'category' === $when['field'] && array() !== array_intersect( $values, $facts['categories'] ) ) {
				return true;
			}
			if ( 'campaign' === $when['field'] && array() !== array_intersect( array_map( 'intval', $values ), $facts['campaigns'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The live rules that apply to a task, in list order.
	 *
	 * @param Task $task Task.
	 * @return list<DisclosureRule>
	 */
	public function matching( Task $task ): array {
		$rules = $this->rules->all();
		if ( array() === $rules ) {
			return array();
		}
		$facts = $this->facts( $task );

		return array_values( array_filter( $rules, static fn( DisclosureRule $rule ): bool => self::applies( $rule, $facts ) ) );
	}

	/**
	 * Every rule that applies to the task, with whether its note is in the text. "Add it for
	 * me" notes count as present: they are added on sync.
	 *
	 * @param Task   $task Task.
	 * @param string $text The post's text (title, body, excerpt).
	 * @return list<Status>
	 */
	public function status( Task $task, string $text ): array {
		$out = array();
		foreach ( $this->matching( $task ) as $rule ) {
			$out[] = array(
				'rule_id'  => $rule->id,
				'name'     => $rule->name,
				'slug'     => $rule->slug,
				'mode'     => $rule->mode,
				'position' => $rule->position,
				'text'     => $rule->text,
				'present'  => DisclosureRule::MODE_INSERT === $rule->mode || self::present( $rule, $text ),
			);
		}

		return $out;
	}

	/**
	 * How many open tasks each live rule applies to now.
	 *
	 * @return array<int, int> Rule ID → count.
	 */
	public function open_counts(): array {
		$rules  = $this->rules->all();
		$counts = array_fill_keys( array_map( static fn( DisclosureRule $rule ): int => $rule->id, $rules ), 0 );
		if ( array() === $rules ) {
			return $counts;
		}
		foreach ( $this->rules->open_task_ids( self::OPEN_LIMIT ) as $task_id ) {
			$task = ( $this->task )( $task_id );
			if ( ! $task instanceof Task ) {
				continue;
			}
			$facts = $this->facts( $task );
			foreach ( $rules as $rule ) {
				if ( self::applies( $rule, $facts ) ) {
					++$counts[ $rule->id ];
				}
			}
		}

		return $counts;
	}

	/**
	 * The "Add it for me" blocks of a task, in list order, each once (EO-SET-018 AC3, AC5).
	 *
	 * @param Task $task Task.
	 * @return array{start: list<string>, end: list<string>} Serialised blocks by position.
	 */
	public function insert_blocks( Task $task ): array {
		$out = array(
			'start' => array(),
			'end'   => array(),
		);
		foreach ( $this->matching( $task ) as $rule ) {
			if ( DisclosureRule::MODE_INSERT !== $rule->mode ) {
				continue;
			}
			$class = self::BLOCK_CLASS . ' ' . self::BLOCK_CLASS . '-' . $rule->slug;
			$block = array(
				'blockName'    => 'core/paragraph',
				'attrs'        => array( 'className' => $class ),
				'innerBlocks'  => array(),
				'innerHTML'    => '<p class="' . esc_attr( $class ) . '">' . wp_kses( $rule->text, self::allowed_html() ) . '</p>',
				'innerContent' => array(),
			);

			/**
			 * Filters a disclosure block before it is added to a post (EO-SET-018).
			 *
			 * @param array          $block A `core/paragraph` block array.
			 * @param DisclosureRule $rule  The rule.
			 * @param Task           $task  The task.
			 */
			$block = apply_filters( 'eorb_disclosure_block', $block, $rule, $task );
			if ( ! is_array( $block ) || ! is_string( $block['innerHTML'] ?? null ) ) {
				continue;
			}
			$block['innerContent'] = array( $block['innerHTML'] );
			if ( 'start' === $rule->position ) {
				$out['start'][] = serialize_block( $block );
			} else {
				$out['end'][] = serialize_block( $block );
			}
		}

		return $out;
	}
}
// phpcs:enable
