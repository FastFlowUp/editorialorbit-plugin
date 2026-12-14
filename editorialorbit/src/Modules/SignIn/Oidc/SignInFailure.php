<?php
/**
 * A refused Google or Microsoft sign-in with a fixed reason (auth.md §3, EO-AUTH-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\Oidc;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * `reason` is what the sign-in page shows (`?eorb_auth_msg=`); `log_reason` is one of
 * AuthEvents::REASONS for `auth.login_failed`, or '' when nothing is logged (cancelled).
 * `detail` is for the Activity log only and never holds tokens.
 */
final class SignInFailure extends RuntimeException {

	/**
	 * Message code for the page.
	 *
	 * @var string
	 */
	public string $reason;

	/**
	 * Logged reason, or ''.
	 *
	 * @var string
	 */
	public string $log_reason;

	/**
	 * Extra values for the page message (`domain`, `email`, `consent_url`).
	 *
	 * @var array<string, string>
	 */
	public array $args;

	/**
	 * Build it.
	 *
	 * @param string                $reason     Message code.
	 * @param string|null           $log_reason Logged reason (defaults to the message code).
	 * @param array<string, string> $args       Extra values.
	 * @param string                $detail     Internal detail.
	 */
	public function __construct( string $reason, ?string $log_reason = null, array $args = array(), string $detail = '' ) {
		parent::__construct( '' === $detail ? $reason : $detail );
		$this->reason     = $reason;
		$this->log_reason = $log_reason ?? $reason;
		$this->args       = $args;
	}
}
