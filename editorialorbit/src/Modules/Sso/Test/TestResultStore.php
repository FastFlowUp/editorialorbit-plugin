<?php
/**
 * Test sign-in results: 15 minutes, readable only by the admin who started the test (EO-SSO-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Test;

defined( 'ABSPATH' ) || exit;

/**
 * A transient per test: `{owner, connection_id, status: pending|done, passed, checks[],
 * attributes{}, would{}, created_at}`. Attributes are parsed names and values only, never
 * signatures, certificates' private parts, tokens or raw XML (SSO rule 6).
 *
 * @phpstan-type Check array{key: string, ok: bool, label: string, detail: string, fix: string}
 */
class TestResultStore {

	public const TTL     = 15 * MINUTE_IN_SECONDS;
	private const PREFIX = 'eorb_sso_test_';

	/**
	 * Start a test.
	 *
	 * @param int $owner         Admin's user ID.
	 * @param int $connection_id Connection.
	 * @return string Test ID (UUID).
	 */
	public function start( int $owner, int $connection_id ): string {
		$id = wp_generate_uuid4();
		set_transient(
			self::PREFIX . $id,
			array(
				'owner'         => $owner,
				'connection_id' => $connection_id,
				'status'        => 'pending',
				'passed'        => false,
				'checks'        => array(),
				'attributes'    => array(),
				'would'         => null,
				'created_at'    => time(),
			),
			self::TTL
		);

		return $id;
	}

	/**
	 * The stored record (any owner), or null.
	 *
	 * @param string $id Test ID.
	 * @return array<string, mixed>|null
	 */
	public function raw( string $id ): ?array {
		if ( 1 !== preg_match( '/^[0-9a-f-]{36}$/', $id ) ) {
			return null;
		}
		$value = get_transient( self::PREFIX . $id );

		return is_array( $value ) ? $value : null;
	}

	/**
	 * The result for its owner, or null (another admin gets nothing: `404`).
	 *
	 * @param string $id    Test ID.
	 * @param int    $owner User asking.
	 * @return array<string, mixed>|null
	 */
	public function get( string $id, int $owner ): ?array {
		$value = $this->raw( $id );

		return null !== $value && (int) $value['owner'] === $owner ? $value : null;
	}

	/**
	 * Store the finished result.
	 *
	 * @param string               $id     Test ID.
	 * @param array<string, mixed> $result `passed`, `checks`, `attributes`, `would`.
	 */
	public function finish( string $id, array $result ): void {
		$value = $this->raw( $id );
		if ( null === $value ) {
			return;
		}
		set_transient( self::PREFIX . $id, array_merge( $value, $result, array( 'status' => 'done' ) ), self::TTL );
	}
}
