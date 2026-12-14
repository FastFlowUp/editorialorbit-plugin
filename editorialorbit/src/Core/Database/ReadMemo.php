<?php
/**
 * Read-only REST requests remember what repositories read (M1-T58 performance).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Some reads must be current (the approval check reads the run as it is), so repositories
 * don't cache them across a request. But a task list asks the same thing many times: every
 * capability check reads the task's run and its steps, and the Task shape reads them again,
 * which made a month of 340 tasks run 1,700 queries.
 *
 * While a `GET` request to `editorialorbit/v1` runs (and inside `during()`), a repository can
 * keep a read with `remember()`. Any write query (`INSERT`, `UPDATE`, `DELETE`, `REPLACE`,
 * `ROLLBACK`) through `$wpdb` forgets everything kept, so a read after a write in the same
 * request (a GET that finalises a due approval) is current again. Outside those requests
 * `remember()` just reads.
 */
final class ReadMemo {

	/**
	 * How many read scopes are open.
	 *
	 * @var int
	 */
	private static int $depth = 0;

	/**
	 * Values kept, by key.
	 *
	 * @var array<string, mixed>
	 */
	private static array $values = array();

	/**
	 * IDs a list is about to read, by group (`tasks`, `runs`), so a repository can read them
	 * all in one query on its first miss.
	 *
	 * @var array<string, array<int, true>>
	 */
	private static array $hints = array();

	/**
	 * Whether the hooks are added.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Add the REST and query hooks (once).
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;
		add_filter( 'rest_request_before_callbacks', array( self::class, 'before_rest' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'after_rest' ), 10, 3 );
		add_filter( 'query', array( self::class, 'on_query' ) );
	}

	/**
	 * Run work with reads remembered.
	 *
	 * @template T
	 * @param callable(): T $work Work.
	 * @return T
	 */
	public static function during( callable $work ) {
		self::begin();
		try {
			return $work();
		} finally {
			self::end();
		}
	}

	/**
	 * Open a read scope.
	 */
	public static function begin(): void {
		++self::$depth;
	}

	/**
	 * Close a read scope; the last one forgets everything.
	 */
	public static function end(): void {
		self::$depth = max( 0, self::$depth - 1 );
		if ( 0 === self::$depth ) {
			self::$values = array();
			self::$hints  = array();
		}
	}

	/**
	 * Whether reads are being remembered.
	 */
	public static function active(): bool {
		return self::$depth > 0;
	}

	/**
	 * Whether a value is kept.
	 *
	 * @param string $key Key.
	 */
	public static function has( string $key ): bool {
		return array_key_exists( $key, self::$values );
	}

	/**
	 * Keep a value read in a batch (inside a scope only).
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public static function put( string $key, $value ): void {
		if ( self::$depth > 0 ) {
			self::$values[ $key ] = $value;
		}
	}

	/**
	 * Say which IDs of a group are about to be read (inside a scope only).
	 *
	 * @param string $group Group.
	 * @param int[]  $ids   IDs.
	 */
	public static function hint( string $group, array $ids ): void {
		if ( 0 === self::$depth ) {
			return;
		}
		foreach ( $ids as $id ) {
			self::$hints[ $group ][ (int) $id ] = true;
		}
	}

	/**
	 * Drop the hints of a group, or of every group, when a list moves on to other objects
	 * (the next chunk of a long list): later misses then read only what is hinted next.
	 *
	 * @param string|null $group Group, or null for all.
	 */
	public static function forget_hints( ?string $group = null ): void {
		if ( null === $group ) {
			self::$hints = array();
			return;
		}

		unset( self::$hints[ $group ] );
	}

	/**
	 * The IDs hinted for a group.
	 *
	 * @param string $group Group.
	 * @return list<int>
	 */
	public static function hinted( string $group ): array {
		return array_keys( self::$hints[ $group ] ?? array() );
	}

	/**
	 * A value read once per scope.
	 *
	 * @template T
	 * @param string        $key  Key (include the table prefix on multisite).
	 * @param callable(): T $load Reads the value.
	 * @return T
	 */
	public static function remember( string $key, callable $load ) {
		if ( 0 === self::$depth ) {
			return $load();
		}
		if ( array_key_exists( $key, self::$values ) ) {
			return self::$values[ $key ];
		}

		$value                = $load();
		self::$values[ $key ] = $value;

		return $value;
	}

	/**
	 * Forget everything kept.
	 */
	public static function flush(): void {
		self::$values = array();
	}

	/**
	 * `query` filter: a write forgets everything kept.
	 *
	 * @param mixed $query SQL.
	 * @return mixed The same SQL.
	 */
	public static function on_query( $query ) {
		if ( array() !== self::$values && is_string( $query ) && 1 === preg_match( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ROLLBACK)\b/i', $query ) ) {
			self::$values = array();
		}

		return $query;
	}

	/**
	 * `rest_request_before_callbacks`: a GET to our namespace opens a read scope.
	 *
	 * @param mixed            $response Response so far.
	 * @param mixed            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return mixed The same response.
	 */
	public static function before_rest( $response, $handler, $request ) {
		unset( $handler );
		if ( self::is_ours( $request ) ) {
			self::begin();
		}

		return $response;
	}

	/**
	 * `rest_request_after_callbacks`: close the scope `before_rest()` opened.
	 *
	 * @param mixed            $response Response.
	 * @param mixed            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return mixed The same response.
	 */
	public static function after_rest( $response, $handler, $request ) {
		unset( $handler );
		if ( self::is_ours( $request ) ) {
			self::end();
		}

		return $response;
	}

	/**
	 * Whether the request is a read of our namespace.
	 *
	 * @param mixed $request Request.
	 */
	private static function is_ours( $request ): bool {
		return $request instanceof \WP_REST_Request
			&& 'GET' === $request->get_method()
			&& str_starts_with( $request->get_route(), '/editorialorbit/v1/' );
	}
}
