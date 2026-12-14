<?php
/**
 * The outcome of one publish gate evaluation (hooks.md §3.1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Gate;

use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

/**
 * `passed` plus reason codes: `approval_pending`, `checklist:<rule>`, `no_publish_cap`,
 * `publishing_paused`. Extensions add reasons through `eorb_gate_check` with with_reason().
 */
final class GateResult {

	public const APPROVAL_PENDING = 'approval_pending';
	public const NO_PUBLISH_CAP   = 'no_publish_cap';

	/**
	 * Reason codes.
	 *
	 * @var list<string>
	 */
	private array $reasons;

	/**
	 * Labels for checklist reasons, by code.
	 *
	 * @var array<string, string>
	 */
	private array $labels;

	/**
	 * Build a result.
	 *
	 * @param array<int, string>    $reasons      Reason codes; empty = passed.
	 * @param bool                  $applies      Whether the gate applies to this post at all.
	 * @param string|null           $override     The override pass this result relies on (R19).
	 * @param int|null              $run_id       The run evaluated.
	 * @param array<string, string> $labels       Labels for checklist reasons.
	 */
	public function __construct( array $reasons = array(), public readonly bool $applies = true, public readonly ?string $override = null, public readonly ?int $run_id = null, array $labels = array() ) {
		$this->reasons = array_values( array_unique( $reasons ) );
		$this->labels  = $labels;
	}

	/**
	 * A pass because the gate doesn't apply (not gated, already published).
	 */
	public static function not_applicable(): self {
		return new self( array(), false );
	}

	/**
	 * Whether publishing may go ahead.
	 */
	public function passed(): bool {
		return array() === $this->reasons;
	}

	/**
	 * Reason codes.
	 *
	 * @return list<string>
	 */
	public function reasons(): array {
		return $this->reasons;
	}

	/**
	 * A copy with one more reason (for `eorb_gate_check`; there is no way to remove one).
	 *
	 * @param string $code  Reason code, e.g. `checklist:featured_image`.
	 * @param string $label Optional label shown to the user.
	 */
	public function with_reason( string $code, string $label = '' ): self {
		$labels = $this->labels;
		if ( '' !== $label ) {
			$labels[ $code ] = $label;
		}

		return new self( array_merge( $this->reasons, array( $code ) ), $this->applies, $this->override, $this->run_id, $labels );
	}

	/**
	 * The label of one reason (checklist rules), or ''.
	 *
	 * @param string $code Reason code.
	 */
	public function label( string $code ): string {
		return $this->labels[ $code ] ?? '';
	}

	/**
	 * Labels of the checklist reasons, in reason order: `checklist:<rule>` → label.
	 *
	 * @return array<string, string>
	 */
	public function labels(): array {
		$labels = array();
		foreach ( $this->reasons as $reason ) {
			if ( isset( $this->labels[ $reason ] ) ) {
				$labels[ $reason ] = $this->labels[ $reason ];
			}
		}

		return $labels;
	}

	/**
	 * Whether the only reason is the missing `eorb_publish` capability.
	 */
	public function is_capability_only(): bool {
		return array( self::NO_PUBLISH_CAP ) === $this->reasons;
	}

	/**
	 * The message the user sees.
	 */
	public function message(): string {
		if ( in_array( self::APPROVAL_PENDING, $this->reasons, true ) ) {
			return __( 'Needs approval before publishing', 'editorialorbit' );
		}

		if ( $this->is_capability_only() ) {
			return __( 'You don\'t have permission to publish', 'editorialorbit' );
		}

		foreach ( $this->reasons as $reason ) {
			if ( isset( $this->labels[ $reason ] ) ) {
				return $this->labels[ $reason ];
			}
		}

		return __( 'Needs approval before publishing', 'editorialorbit' );
	}

	/**
	 * The REST error code: `eorb_no_publish_cap` when only the capability is missing, else `eorb_publish_gate`.
	 */
	public function error_code(): string {
		return $this->is_capability_only() ? 'eorb_no_publish_cap' : 'eorb_publish_gate';
	}

	/**
	 * The refusal as a `403` RestError with `data.reasons`.
	 */
	public function to_rest_error(): RestError {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- sent as JSON.
		return new RestError( $this->error_code(), $this->message(), 403, array( 'reasons' => $this->reasons ) + ( array() === $this->labels() ? array() : array( 'labels' => $this->labels() ) ) );
	}
}
