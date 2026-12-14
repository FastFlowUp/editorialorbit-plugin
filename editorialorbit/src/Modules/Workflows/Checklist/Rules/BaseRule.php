<?php
/**
 * Shared defaults of the built-in checklist rules (EO-WF-015).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist\Rules;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRule;

defined( 'ABSPATH' ) || exit;

/**
 * No arguments, always available, fixed on the Write tab; the rule's name is its label.
 */
abstract class BaseRule implements ChecklistRule {

	/**
	 * The line people see.
	 *
	 * @param array<string, mixed> $args Clean arguments.
	 */
	public function label( array $args ): string {
		unset( $args );

		return $this->name();
	}

	/**
	 * No arguments.
	 */
	public function args_type(): string {
		return 'none';
	}

	/**
	 * No arguments to keep.
	 *
	 * @param array<string, mixed> $args Sent arguments.
	 * @return array<string, mixed>
	 */
	public function clean_args( array $args ): array {
		unset( $args );

		return array();
	}

	/**
	 * Always available.
	 */
	public function available(): bool {
		return true;
	}

	/**
	 * Fixed on the Write tab.
	 */
	public function fix(): string {
		return 'write';
	}
}
