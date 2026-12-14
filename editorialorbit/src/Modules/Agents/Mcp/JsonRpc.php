<?php
/**
 * JSON-RPC 2.0 messages for the MCP server (agents.md §3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Parsing one request or notification per POST and building results and errors.
 */
final class JsonRpc {

	public const PARSE_ERROR      = -32700;
	public const INVALID_REQUEST  = -32600;
	public const METHOD_NOT_FOUND = -32601;
	public const INVALID_PARAMS   = -32602;
	public const INTERNAL_ERROR   = -32603;
	public const SERVER_ERROR     = -32000;

	/**
	 * MCP 2026-07-28 errors (the range the spec reserves).
	 */
	public const HEADER_MISMATCH     = -32020;
	public const UNSUPPORTED_VERSION = -32022;

	/**
	 * Parse a body: the message, or an error code.
	 *
	 * @param string $body Raw body.
	 * @return array{message: array<string, mixed>|null, error: int|null}
	 */
	public static function parse( string $body ): array {
		$decoded = json_decode( $body, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return array(
				'message' => null,
				'error'   => self::PARSE_ERROR,
			);
		}
		if ( ! is_array( $decoded ) || array_is_list( $decoded ) ) {
			return array(
				'message' => null,
				'error'   => self::INVALID_REQUEST, // Batches were removed in 2025-06-18.
			);
		}
		$id_ok = ! array_key_exists( 'id', $decoded ) || is_string( $decoded['id'] ) || is_int( $decoded['id'] );
		if ( '2.0' !== ( $decoded['jsonrpc'] ?? null ) || ! is_string( $decoded['method'] ?? null ) || '' === $decoded['method'] || ! $id_ok || ( isset( $decoded['params'] ) && ! is_array( $decoded['params'] ) ) ) {
			return array(
				'message' => null,
				'error'   => self::INVALID_REQUEST,
			);
		}

		return array(
			'message' => $decoded,
			'error'   => null,
		);
	}

	/**
	 * Whether a message is a notification (no `id`).
	 *
	 * @param array<string, mixed> $message Message.
	 */
	public static function is_notification( array $message ): bool {
		return ! array_key_exists( 'id', $message );
	}

	/**
	 * A result.
	 *
	 * @param mixed $id     Request ID.
	 * @param mixed $result Result.
	 * @return array<string, mixed>
	 */
	public static function result( $id, $result ): array {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => $result,
		);
	}

	/**
	 * An error.
	 *
	 * @param mixed      $id      Request ID (null when unknown).
	 * @param int        $code    Code.
	 * @param string     $message Message.
	 * @param mixed|null $data    Data.
	 * @return array<string, mixed>
	 */
	public static function error( $id, int $code, string $message, $data = null ): array {
		$error = array(
			'code'    => $code,
			'message' => $message,
		);
		if ( null !== $data ) {
			$error['data'] = $data;
		}

		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => $error,
		);
	}
}
