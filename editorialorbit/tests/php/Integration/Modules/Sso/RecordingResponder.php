<?php
/**
 * A Responder that records the response and stops the flow with ResponseSent.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Sso;

use EditorialOrbit\Modules\Sso\Login\Responder;

/**
 * `redirect()`, `send()` and `post_form()` throw ResponseSent instead of exiting.
 */
final class RecordingResponder extends Responder {

	/**
	 * Last redirect target.
	 *
	 * @var string
	 */
	public string $location = '';

	/**
	 * Last body.
	 *
	 * @var string
	 */
	public string $body = '';

	/**
	 * Last status.
	 *
	 * @var int
	 */
	public int $status = 0;

	/**
	 * Fields of the last auto-submitting form.
	 *
	 * @var array<string, string>
	 */
	public array $fields = array();

	/**
	 * Record a redirect.
	 *
	 * @param string $url      Address.
	 * @param bool   $external External.
	 * @return never
	 * @throws ResponseSent Always.
	 */
	public function redirect( string $url, bool $external = false ) {
		$this->location = $external ? $url : wp_validate_redirect( $url, admin_url() );
		$this->status   = 302;
		throw new ResponseSent( 'redirect' );
	}

	/**
	 * Record a page.
	 *
	 * @param string $body         Body.
	 * @param string $content_type Type.
	 * @param int    $status       Status.
	 * @return never
	 * @throws ResponseSent Always.
	 */
	public function send( string $body, string $content_type = 'text/html', int $status = 200 ) {
		$this->body   = $body;
		$this->status = $status;
		throw new ResponseSent( 'send' );
	}

	/**
	 * Record a form.
	 *
	 * @param string                $action Address.
	 * @param array<string, string> $fields Fields.
	 * @return never
	 * @throws ResponseSent Always.
	 */
	public function post_form( string $action, array $fields ) {
		$this->location = $action;
		$this->fields   = $fields;
		$this->status   = 200;
		throw new ResponseSent( 'form' );
	}
}
