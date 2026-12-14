<?php
/**
 * A refused OpenID Connect answer, with its fixed reason code.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Oidc;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * `reason` is one of LoginErrors::REASONS (shown and logged); `check` names the test sign-in
 * line that failed (`signed`, `addressed`, `clock`, `answered`). The message is for developers
 * and never reaches the login page.
 */
final class OidcError extends RuntimeException {

	/**
	 * Reason code.
	 *
	 * @var string
	 */
	public string $reason;

	/**
	 * Test sign-in check that failed.
	 *
	 * @var string
	 */
	public string $check;

	/**
	 * Build.
	 *
	 * @param string $reason  Reason code.
	 * @param string $check   Check key.
	 * @param string $message Developer message.
	 */
	public function __construct( string $reason, string $check, string $message = '' ) {
		parent::__construct( '' !== $message ? $message : $reason );
		$this->reason = $reason;
		$this->check  = $check;
	}
}
