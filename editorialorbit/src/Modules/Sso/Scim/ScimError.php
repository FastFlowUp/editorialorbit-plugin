<?php
/**
 * A SCIM error (RFC 7644 §3.12).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

use RuntimeException;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by the SCIM handlers; ScimServer turns it into the SCIM error body
 * (`urn:ietf:params:scim:api:messages:2.0:Error`, `status`, `scimType`, `detail`).
 */
final class ScimError extends RuntimeException {

	public const SCHEMA = 'urn:ietf:params:scim:api:messages:2.0:Error';

	/**
	 * HTTP status.
	 *
	 * @var int
	 */
	private int $status;

	/**
	 * SCIM error type, or ''.
	 *
	 * @var string
	 */
	private string $scim_type;

	/**
	 * Build.
	 *
	 * @param int    $status    HTTP status.
	 * @param string $scim_type `invalidFilter`, `invalidValue`, `uniqueness`, `mutability`, `noTarget`, `invalidSyntax`, `tooMany` or ''.
	 * @param string $detail    Plain detail.
	 */
	public function __construct( int $status, string $scim_type, string $detail ) {
		parent::__construct( $detail );
		$this->status    = $status;
		$this->scim_type = $scim_type;
	}

	/**
	 * HTTP status.
	 */
	public function status(): int {
		return $this->status;
	}

	/**
	 * SCIM error type.
	 */
	public function scim_type(): string {
		return $this->scim_type;
	}

	/**
	 * As a WP_Error that ScimServer rewrites into the SCIM body.
	 */
	public function to_wp_error(): WP_Error {
		return new WP_Error(
			'eorb_scim_error',
			$this->getMessage(),
			array(
				'status'   => $this->status,
				'scimType' => $this->scim_type,
			)
		);
	}

	/**
	 * The SCIM error body.
	 *
	 * @param int    $status    Status.
	 * @param string $scim_type SCIM type.
	 * @param string $detail    Detail.
	 * @return array<string, mixed>
	 */
	public static function body( int $status, string $scim_type, string $detail ): array {
		$body = array(
			'schemas' => array( self::SCHEMA ),
			'status'  => (string) $status,
			'detail'  => $detail,
		);
		if ( '' !== $scim_type ) {
			$body['scimType'] = $scim_type;
		}

		return $body;
	}
}
