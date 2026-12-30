<?php
/**
 * The checklist rules on this site and how a workflow's checklist is stored and evaluated
 * (EO-WF-015; data-model.md §3.5 `settings.checklist`; hooks.md `eorb_checklist_rules`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages become REST errors sent as JSON; screens escape them.

/**
 * Core registers no rules: a checklist stored while its feature was on is kept but not checked
 * when it is off (an unknown rule is left out of every result).
 *
 * A stored rule is `{rule, mode: blocking|advisory, when: before_approval|before_publish, args}`.
 * A result is `{rule, label, mode, when, status: pass|fail|skipped, passed, detail, fix}`.
 */
class ChecklistRegistry {

	public const BLOCKING        = 'blocking';
	public const ADVISORY        = 'advisory';
	public const BEFORE_APPROVAL = 'before_approval';
	public const BEFORE_PUBLISH  = 'before_publish';
	public const MODES           = array( self::BLOCKING, self::ADVISORY );
	public const WHENS           = array( self::BEFORE_APPROVAL, self::BEFORE_PUBLISH );

	/**
	 * Most rules on one workflow.
	 */
	public const MAX_RULES = 30;

	/**
	 * Rules built this request, by key.
	 *
	 * @var array<string, ChecklistRule>|null
	 */
	private ?array $rules = null;

	/**
	 * The registered rules by key, after `eorb_checklist_rules`.
	 *
	 * @return array<string, ChecklistRule>
	 */
	public function rules(): array {
		if ( null !== $this->rules ) {
			return $this->rules;
		}

		/**
		 * Filters the checklist rules (EO-WF-015). A module adds the built-in rules; other modules
		 * add theirs (brand check, expired assets).
		 *
		 * @param array<string, class-string<ChecklistRule>> $rules Key => class name.
		 */
		$filtered = apply_filters( 'eorb_checklist_rules', array() );
		$rules    = array();
		foreach ( (array) $filtered as $key => $class ) {
			$rule = self::build( $class );
			if ( null !== $rule && is_string( $key ) && $rule->key() === $key && 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $key ) ) {
				$rules[ $key ] = $rule;
			}
		}

		$this->rules = $rules;

		return $rules;
	}

	/**
	 * A rule from a class name (or an instance).
	 *
	 * @param mixed $name Class name or rule.
	 */
	private static function build( $name ): ?ChecklistRule {
		if ( $name instanceof ChecklistRule ) {
			return $name;
		}
		if ( ! is_string( $name ) || ! class_exists( $name ) ) {
			return null;
		}
		$rule = new $name();

		return $rule instanceof ChecklistRule ? $rule : null;
	}

	/**
	 * Forget the built rules (tests, or after the filter changed).
	 */
	public function forget(): void {
		$this->rules = null;
	}

	/**
	 * The rules for the builder's picker.
	 *
	 * @return list<array{key: string, name: string, args: string, available: bool}>
	 */
	public function catalogue(): array {
		$out = array();
		foreach ( $this->rules() as $key => $rule ) {
			$out[] = array(
				'key'       => $key,
				'name'      => $rule->name(),
				'args'      => $rule->args_type(),
				'available' => $rule->available(),
			);
		}

		return $out;
	}

	/**
	 * Check a checklist sent by the builder (`settings.checklist`).
	 *
	 * @param mixed $sent List of `{rule, mode, when, args?}`.
	 * @return list<array{rule: string, mode: string, when: string, args: array<string, mixed>}>
	 * @throws InvalidArgumentException With a plain message.
	 */
	public function clean( $sent ): array {
		if ( ! is_array( $sent ) || ! array_is_list( $sent ) ) {
			throw new InvalidArgumentException( __( 'Send the checks as a list.', 'editorialorbit' ) );
		}
		if ( count( $sent ) > self::MAX_RULES ) {
			/* translators: %d: most checks on one set of steps. */
			throw new InvalidArgumentException( sprintf( __( 'A set of steps can have up to %d checks.', 'editorialorbit' ), self::MAX_RULES ) );
		}

		$rules = $this->rules();
		$clean = array();
		$seen  = array();
		foreach ( $sent as $item ) {
			$key = is_array( $item ) && is_string( $item['rule'] ?? null ) ? $item['rule'] : '';
			if ( ! isset( $rules[ $key ] ) ) {
				throw new InvalidArgumentException( __( 'Choose a check from the list.', 'editorialorbit' ) );
			}
			$mode = $item['mode'] ?? self::BLOCKING;
			$when = $item['when'] ?? self::BEFORE_APPROVAL;
			if ( ! in_array( $mode, self::MODES, true ) ) {
				throw new InvalidArgumentException( __( 'Choose Blocking or Advisory.', 'editorialorbit' ) );
			}
			if ( ! in_array( $when, self::WHENS, true ) ) {
				throw new InvalidArgumentException( __( 'Choose Before approval or Before publish.', 'editorialorbit' ) );
			}
			$args = $item['args'] ?? array();
			if ( ! is_array( $args ) ) {
				throw new InvalidArgumentException( __( 'Send the check’s settings as an object.', 'editorialorbit' ) );
			}
			$args = $rules[ $key ]->clean_args( $args );

			$signature = $key . '|' . $when . '|' . (string) wp_json_encode( $args );
			if ( isset( $seen[ $signature ] ) ) {
				throw new InvalidArgumentException( __( 'That check is already on the list.', 'editorialorbit' ) );
			}
			$seen[ $signature ] = true;

			$clean[] = array(
				'rule' => $key,
				'mode' => $mode,
				'when' => $when,
				'args' => $args,
			);
		}

		return $clean;
	}

	/**
	 * Evaluate a stored checklist. Rules that aren't registered are left out.
	 *
	 * @param array<int, mixed> $config  Stored checklist.
	 * @param ChecklistSubject  $subject What is checked.
	 * @param string|null       $when    Only rules for this moment; null for all.
	 * @return list<array{rule: string, label: string, mode: string, when: string, status: string, passed: bool, detail: string, fix: string}>
	 */
	public function evaluate( array $config, ChecklistSubject $subject, ?string $when = null ): array {
		$rules   = $this->rules();
		$results = array();
		foreach ( $config as $item ) {
			$key = is_array( $item ) && is_string( $item['rule'] ?? null ) ? $item['rule'] : '';
			if ( ! isset( $rules[ $key ] ) ) {
				continue;
			}
			$item_when = in_array( $item['when'] ?? '', self::WHENS, true ) ? (string) $item['when'] : self::BEFORE_APPROVAL;
			if ( null !== $when && $when !== $item_when ) {
				continue;
			}
			$rule    = $rules[ $key ];
			$args    = is_array( $item['args'] ?? null ) ? $item['args'] : array();
			$outcome = $rule->available() ? $rule->evaluate( $subject, $args ) : ChecklistOutcome::skipped( __( 'Not available on this site', 'editorialorbit' ) );

			$results[] = array(
				'rule'   => $key,
				'label'  => $rule->label( $args ),
				'mode'   => self::ADVISORY === ( $item['mode'] ?? '' ) ? self::ADVISORY : self::BLOCKING,
				'when'   => $item_when,
				'status' => $outcome->status,
				'passed' => $outcome->passed(),
				'detail' => $outcome->detail,
				'fix'    => $rule->fix(),
			);
		}

		return $results;
	}

	/**
	 * The failing results of one mode.
	 *
	 * @param array<int, array<string, mixed>> $results Results.
	 * @param string                           $mode    `blocking` or `advisory`.
	 * @return list<array<string, mixed>>
	 */
	public static function failing( array $results, string $mode ): array {
		return array_values( array_filter( $results, static fn( array $result ): bool => false === ( $result['passed'] ?? true ) && ( $result['mode'] ?? '' ) === $mode ) );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
