<?php
/**
 * Adding, changing and resolving redirects (EO-CORE-022, M9-T04).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Support\Dates;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as REST JSON and CLI text.

/**
 * The rules every way in shares (screen, REST, CSV, WP-CLI, other plugins' imports):
 *
 * - A source is a path on this site; wp-admin, sign-in, REST, XML-RPC, cron, the core folders
 *   and the home page can't be one. One redirect per source (match key).
 * - A target is a published post or page (followed when its address changes), a path on this
 *   site, or an address on a host an administrator allowed. 410 has no target.
 * - Chains collapse: a new redirect to an address that already redirects points at the end of
 *   that chain, and redirects that pointed at the new source now point at its target.
 * - A redirect that would come back to its own source is refused (`409 eorb_redirect_loop`).
 *
 * @phpstan-import-type RedirectRow from RedirectsRepository
 */
final class RedirectService {

	/**
	 * Build it.
	 *
	 * @param RedirectsRepository $repository Storage.
	 * @param RedirectsSchema     $schema     The table.
	 * @param RedirectsSettings   $settings   Settings.
	 * @param ActivityLogger|null $activity   Activity log.
	 */
	public function __construct(
		private RedirectsRepository $repository,
		private RedirectsSchema $schema,
		private RedirectsSettings $settings,
		private ?ActivityLogger $activity = null
	) {
	}

	/**
	 * While set, single changes aren't logged one by one (imports log one summary entry).
	 *
	 * @var bool
	 */
	private bool $quiet = false;

	/**
	 * Run work without one Activity log entry per redirect.
	 *
	 * @template T
	 * @param callable(): T $work Work.
	 * @return T
	 */
	public function quietly( callable $work ) {
		$was         = $this->quiet;
		$this->quiet = true;
		try {
			return $work();
		} finally {
			$this->quiet = $was;
		}
	}

	/**
	 * Log one entry that isn't about a single redirect (imports).
	 *
	 * @param string               $action Action.
	 * @param array<string, mixed> $meta   Counts and source.
	 */
	public function log_summary( string $action, array $meta ): void {
		$this->activity?->log( $action, 'redirect', 0, array( 'meta' => $meta ) );
	}

	/**
	 * The storage.
	 */
	public function repository(): RedirectsRepository {
		return $this->repository;
	}

	/**
	 * Create the table if this site doesn't have it yet.
	 */
	public function schema_ready(): void {
		$this->schema->maybe_install();
	}

	/**
	 * The settings.
	 */
	public function settings(): RedirectsSettings {
		return $this->settings;
	}

	/**
	 * Add a redirect.
	 *
	 * @param array<string, mixed> $input   `source`, `target_type`, `target_url`, `target_post_id`, `status_code`, `ignore_query`, `ignore_slash`, `enabled`, `note`.
	 * @param int                  $user_id Who.
	 * @param string               $origin  One of Redirect::ORIGINS.
	 * @return RedirectRow
	 * @throws RestError On invalid input, a duplicate source or a loop.
	 */
	public function create( array $input, int $user_id, string $origin = 'manual' ): array {
		$this->schema->maybe_install();

		$columns               = $this->prepare( $input, null );
		$columns               = $this->collapse_forward( $columns, null );
		$columns['origin']     = in_array( $origin, Redirect::ORIGINS, true ) ? $origin : 'manual';
		$columns['created_by'] = max( 0, $user_id );
		$id                    = $this->repository->insert( $columns );
		$row                   = $this->repository->find( $id );
		if ( null === $row ) {
			throw new RestError( 'eorb_redirect_not_saved', __( 'The redirect wasn’t saved. Try again.', 'editorialorbit' ), 500 );
		}
		$this->collapse_backward( $row );
		$this->log( 'redirect.created', $row, array( 'origin' => $row['origin'] ) );

		return $row;
	}

	/**
	 * Change a redirect. Fields left out keep their values.
	 *
	 * @param int                  $id      ID.
	 * @param array<string, mixed> $input   As create().
	 * @param int                  $user_id Who.
	 * @return RedirectRow
	 * @throws RestError `404 eorb_not_found`, or as create().
	 */
	public function update( int $id, array $input, int $user_id ): array {
		unset( $user_id );
		$existing = $this->repository->find( $id );
		if ( null === $existing ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		if ( ! isset( $input['target_type'] ) ) {
			if ( isset( $input['target_post_id'] ) && (int) $input['target_post_id'] > 0 ) {
				$input['target_type'] = 'post';
			} elseif ( isset( $input['target_url'] ) && '' !== $input['target_url'] ) {
				$input['target_type'] = 'url';
			}
		}
		$merged  = array_merge( $this->input_of( $existing ), $input );
		$columns = $this->prepare( $merged, $existing );
		$columns = $this->collapse_forward( $columns, $existing['id'] );
		$this->repository->update( $id, $columns );

		$row = $this->repository->find( $id );
		if ( null === $row ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}
		$this->collapse_backward( $row );
		$this->log( 'redirect.updated', $row, array(), $this->summary( $existing ) );

		return $row;
	}

	/**
	 * Delete redirects.
	 *
	 * @param array<int, int> $ids IDs.
	 * @return int How many went.
	 */
	public function delete( array $ids ): int {
		$rows    = $this->repository->find_many( $ids );
		$deleted = $this->repository->delete( array_map( static fn( array $row ): int => $row['id'], $rows ) );
		foreach ( $rows as $row ) {
			$this->log( 'redirect.deleted', $row );
		}

		return $deleted;
	}

	/**
	 * Switch redirects on or off.
	 *
	 * @param array<int, int> $ids     IDs.
	 * @param bool            $enabled On or off.
	 * @return int How many changed.
	 */
	public function set_enabled( array $ids, bool $enabled ): int {
		$rows    = array_filter( $this->repository->find_many( $ids ), static fn( array $row ): bool => $row['enabled'] !== $enabled );
		$changed = $this->repository->set_enabled( array_values( array_map( static fn( array $row ): int => $row['id'], $rows ) ), $enabled );
		foreach ( $rows as $row ) {
			$row['enabled'] = $enabled;
			$this->log( $enabled ? 'redirect.enabled' : 'redirect.disabled', $row );
		}

		return $changed;
	}

	/**
	 * Check input and turn it into columns. `$existing` is the row being changed (its own
	 * source isn't a duplicate).
	 *
	 * @param array<string, mixed> $input    Input.
	 * @param RedirectRow|null     $existing Row being changed.
	 * @return array<string, string|int|null>
	 * @throws RestError `400 rest_invalid_param` (per-field messages), `409 eorb_redirect_exists`, `409 eorb_redirect_loop`.
	 */
	public function prepare( array $input, ?array $existing ): array {
		$errors = array();

		$ignore_query = self::flag( $input['ignore_query'] ?? false, false );
		$ignore_slash = self::flag( $input['ignore_slash'] ?? true, true );

		$raw_source = trim( is_scalar( $input['source'] ?? null ) ? (string) $input['source'] : '' );
		$source     = '';
		if ( '' === $raw_source ) {
			$errors['source'] = __( 'Type the address to redirect from, like /old-post/.', 'editorialorbit' );
		} else {
			$source = $this->clean_source( $raw_source, $errors );
		}

		$status = (int) ( is_numeric( $input['status_code'] ?? null ) ? $input['status_code'] : 301 );
		if ( ! in_array( $status, Redirect::STATUS_CODES, true ) ) {
			$errors['status_code'] = __( 'Choose 301, 302, 307 or 410.', 'editorialorbit' );
		}

		$target = array(
			'target_type'    => 'none',
			'target_url'     => '',
			'target_post_id' => null,
			'target_hash'    => '',
			'target_missing' => 0,
		);
		if ( Redirect::GONE !== $status ) {
			$target = $this->prepare_target( $input, $errors );
		}

		$note = trim( sanitize_text_field( is_scalar( $input['note'] ?? null ) ? (string) $input['note'] : '' ) );
		if ( mb_strlen( $note ) > 255 ) {
			$errors['note'] = __( 'Keep the note under 255 characters.', 'editorialorbit' );
		}

		if ( array() !== $errors ) {
			throw new RestError(
				'rest_invalid_param',
				reset( $errors ),
				400,
				array( 'params' => $errors )
			);
		}

		$key  = SourcePath::key( $source, $ignore_query, $ignore_slash );
		$hash = SourcePath::hash( $key );

		$other = $this->repository->find_by_hash( $hash );
		if ( null !== $other && ( null === $existing || $other['id'] !== $existing['id'] ) ) {
			throw new RestError(
				'eorb_redirect_exists',
				/* translators: %s: the source address. */
				sprintf( __( '%s already redirects. Edit that redirect instead.', 'editorialorbit' ), $other['source_path'] ),
				409,
				array(
					'id'     => $other['id'],
					'params' => array( 'source' => __( 'This address already redirects.', 'editorialorbit' ) ),
				)
			);
		}

		$columns = array(
			'source_path'  => $source,
			'source_hash'  => $hash,
			'ignore_query' => $ignore_query ? 1 : 0,
			'ignore_slash' => $ignore_slash ? 1 : 0,
			'status_code'  => $status,
			'enabled'      => self::flag( $input['enabled'] ?? true, true ) ? 1 : 0,
			'note'         => $note,
		) + $target;

		$this->refuse_self_loop( $columns );

		return $columns;
	}

	/**
	 * The target columns.
	 *
	 * @param array<string, mixed>  $input  Input.
	 * @param array<string, string> $errors Field errors, added to.
	 * @return array{target_type: string, target_url: string, target_post_id: int|null, target_hash: string, target_missing: int}
	 */
	private function prepare_target( array $input, array &$errors ): array {
		$type    = is_string( $input['target_type'] ?? null ) ? $input['target_type'] : '';
		$post_id = (int) ( is_numeric( $input['target_post_id'] ?? null ) ? $input['target_post_id'] : 0 );
		$url     = trim( is_scalar( $input['target_url'] ?? null ) ? (string) $input['target_url'] : '' );
		if ( '' === $type ) {
			$type = $post_id > 0 ? 'post' : 'url';
		}

		$empty = array(
			'target_type'    => 'url',
			'target_url'     => '',
			'target_post_id' => null,
			'target_hash'    => '',
			'target_missing' => 0,
		);

		if ( 'post' === $type ) {
			$post = $post_id > 0 ? get_post( $post_id ) : null;
			if ( ! $post instanceof WP_Post || ! self::is_live( $post ) ) {
				$errors['target_post_id'] = __( 'Choose a published post or page.', 'editorialorbit' );
				return $empty;
			}

			return array(
				'target_type'    => 'post',
				'target_url'     => '',
				'target_post_id' => $post->ID,
				'target_hash'    => '',
				'target_missing' => 0,
			);
		}

		if ( '' === $url ) {
			$errors['target_url'] = __( 'Choose a post or type the address to send people to.', 'editorialorbit' );
			return $empty;
		}
		if ( strlen( $url ) > SourcePath::MAX_LENGTH ) {
			$errors['target_url'] = __( 'This address is too long.', 'editorialorbit' );
			return $empty;
		}
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $url ) ) {
			$errors['target_url'] = __( 'Type the address on one line, without tabs or line breaks.', 'editorialorbit' );
			return $empty;
		}

		$internal = $this->internal_path( $url );
		if ( null !== $internal ) {
			return array(
				'target_type'    => 'url',
				'target_url'     => $internal,
				'target_post_id' => null,
				'target_hash'    => SourcePath::hash( SourcePath::key( $internal, true, true ) ),
				'target_missing' => 0,
			);
		}

		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
		if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) || '' === $host ) {
			$errors['target_url'] = __( 'Type a path on this site, like /new-post/, or a full address starting with https://.', 'editorialorbit' );
			return $empty;
		}
		$with_port = isset( $parts['port'] ) ? $host . ':' . (int) $parts['port'] : $host;
		if ( ! $this->settings->host_allowed( $with_port ) && ! $this->settings->host_allowed( $host ) ) {
			$errors['target_url'] = sprintf(
				/* translators: %s: host name. */
				__( 'Redirects can’t send people to %s yet. An administrator can add it under Other sites you may redirect to.', 'editorialorbit' ),
				$host
			);
			return $empty;
		}

		return array(
			'target_type'    => 'url',
			'target_url'     => esc_url_raw( $url, array( 'http', 'https' ) ),
			'target_post_id' => null,
			'target_hash'    => '',
			'target_missing' => 0,
		);
	}

	/**
	 * A cleaned source, or '' with an error.
	 *
	 * @param string                $raw    As typed.
	 * @param array<string, string> $errors Field errors, added to.
	 */
	private function clean_source( string $raw, array &$errors ): string {
		if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $raw ) ) {
			if ( null === $this->internal_path( $raw ) ) {
				$errors['source'] = __( 'Redirect from an address on this site. Paste the path, like /old-post/.', 'editorialorbit' );
				return '';
			}
		}

		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw ) ) {
			$errors['source'] = __( 'Type the address on one line, without tabs or line breaks.', 'editorialorbit' );
			return '';
		}

		$source = SourcePath::clean( $raw );
		if ( strlen( $source ) > SourcePath::MAX_LENGTH ) {
			$errors['source'] = __( 'This address is too long.', 'editorialorbit' );
			return '';
		}

		list( $path ) = SourcePath::split( $source );
		if ( SourcePath::is_blocked( $path, self::home_path(), rest_get_url_prefix() ) ) {
			$errors['source'] = __( 'This address belongs to WordPress itself (admin, sign-in or the REST API) and can’t redirect.', 'editorialorbit' );
			return '';
		}

		$home = SourcePath::strip_slash( SourcePath::normalize_path( self::home_path() ) );
		if ( SourcePath::strip_slash( SourcePath::normalize_path( $path ) ) === $home && ! str_contains( $source, '?' ) ) {
			$errors['source'] = __( 'The home page can’t redirect.', 'editorialorbit' );
			return '';
		}

		return $source;
	}

	/**
	 * Refuse a redirect whose target is its own source.
	 *
	 * @param array<string, string|int|null> $columns Columns.
	 * @throws RestError `409 eorb_redirect_loop`.
	 */
	private function refuse_self_loop( array $columns ): void {
		$path = $this->internal_target_path( $columns );
		if ( null === $path ) {
			return;
		}
		$candidates = SourcePath::candidates( $path );
		$key        = $candidates[ (int) $columns['ignore_query'] ][ (int) $columns['ignore_slash'] ];
		if ( SourcePath::hash( $key ) === $columns['source_hash'] ) {
			throw self::loop_error();
		}
	}

	/**
	 * Point a new or changed redirect at the end of the chain its target starts.
	 *
	 * @param array<string, string|int|null> $columns Columns.
	 * @param int|null                       $self_id The row being changed.
	 * @return array<string, string|int|null>
	 * @throws RestError `409 eorb_redirect_loop`.
	 */
	private function collapse_forward( array $columns, ?int $self_id ): array {
		for ( $step = 0; $step < Redirect::MAX_CHAIN; $step++ ) {
			$path = $this->internal_target_path( $columns );
			if ( null === $path ) {
				return $columns;
			}
			$next = $this->match_row( $path, true );
			if ( null === $next || $next['id'] === $self_id ) {
				return $columns;
			}
			if ( Redirect::GONE === $next['status_code'] ) {
				return $columns;
			}
			$columns = array_merge(
				$columns,
				array(
					'target_type'    => $next['target_type'],
					'target_url'     => $next['target_url'],
					'target_post_id' => $next['target_post_id'],
					'target_hash'    => $next['target_hash'],
					'target_missing' => $next['target_missing'] ? 1 : 0,
				)
			);
			$this->refuse_self_loop( $columns );
		}

		throw self::loop_error();
	}

	/**
	 * Redirects that pointed at this redirect's source now point at its target.
	 *
	 * @param array $row The redirect just saved.
	 * @phpstan-param RedirectRow $row
	 */
	private function collapse_backward( array $row ): void {
		if ( ! $row['enabled'] || Redirect::GONE === $row['status_code'] ) {
			return;
		}
		list( $path ) = SourcePath::split( $row['source_path'] );
		$key          = SourcePath::key( $row['source_path'], (bool) $row['ignore_query'], (bool) $row['ignore_slash'] );

		foreach ( $this->repository->pointing_at( array( SourcePath::hash( SourcePath::key( $path, true, true ) ) ) ) as $before ) {
			if ( $before['id'] === $row['id'] || '' === $before['target_url'] ) {
				continue;
			}
			$candidates = SourcePath::candidates( $before['target_url'] );
			if ( $candidates[ (int) $row['ignore_query'] ][ (int) $row['ignore_slash'] ] !== $key ) {
				continue;
			}
			$columns = array(
				'source_hash'    => $before['source_hash'],
				'ignore_query'   => (int) $before['ignore_query'],
				'ignore_slash'   => (int) $before['ignore_slash'],
				'target_type'    => $row['target_type'],
				'target_url'     => $row['target_url'],
				'target_post_id' => $row['target_post_id'],
				'target_hash'    => $row['target_hash'],
				'target_missing' => $row['target_missing'] ? 1 : 0,
			);
			try {
				$this->refuse_self_loop( $columns );
			} catch ( RestError $loop ) {
				unset( $loop );
				continue;
			}
			unset( $columns['source_hash'], $columns['ignore_query'], $columns['ignore_slash'] );
			$this->repository->update( $before['id'], $columns );
		}
	}

	/**
	 * A changed published address: redirect the old one to the post (EO-CORE-022).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $old_url The post's address before.
	 * @param string $new_url Its address now.
	 * @return int|null The redirect ID, or null when none was made.
	 */
	public function auto_redirect( int $post_id, string $old_url, string $new_url ): ?int {
		$old = $this->internal_path( $old_url );
		$new = $this->internal_path( $new_url );
		if ( null === $old || null === $new || ! $this->settings->auto_redirects() ) {
			return null;
		}
		if ( SourcePath::key( $old, true, true ) === SourcePath::key( $new, true, true ) ) {
			return null;
		}
		list( $old_path ) = SourcePath::split( $old );
		if ( SourcePath::is_blocked( $old_path, self::home_path(), rest_get_url_prefix() ) ) {
			return null;
		}
		$this->schema->maybe_install();

		// The post's new address is live: redirects from it to the post itself would loop.
		foreach ( $this->rows_matching( $new ) as $live ) {
			if ( $live['target_post_id'] !== $post_id ) {
				continue;
			}
			if ( 'auto' === $live['origin'] ) {
				$this->repository->delete( array( $live['id'] ) );
				$this->log( 'redirect.deleted', $live, array( 'reason' => 'address_reused' ) );
			} elseif ( $live['enabled'] ) {
				$this->repository->set_enabled( array( $live['id'] ), false );
				$this->log( 'redirect.disabled', $live, array( 'reason' => 'address_reused' ) );
			}
		}

		$hash     = SourcePath::hash( SourcePath::key( $old, true, true ) );
		$existing = $this->repository->find_by_hash( $hash );
		$target   = array(
			'target_type'    => 'post',
			'target_url'     => '',
			'target_post_id' => $post_id,
			'target_hash'    => '',
			'target_missing' => 0,
		);

		if ( null !== $existing ) {
			if ( 'auto' !== $existing['origin'] && $existing['target_post_id'] !== $post_id ) {
				return null; // Someone chose where this address goes: keep it.
			}
			$this->repository->update( $existing['id'], $target + array( 'enabled' => 1 ) );
			$id = $existing['id'];
		} else {
			$id = $this->repository->insert(
				array(
					'source_path'  => SourcePath::clean( $old ),
					'source_hash'  => $hash,
					'ignore_query' => 1,
					'ignore_slash' => 1,
					'status_code'  => 301,
					'enabled'      => 1,
					'origin'       => 'auto',
					'note'         => '',
					'created_by'   => get_current_user_id(),
				) + $target
			);
		}

		$row = $this->repository->find( $id );
		if ( null !== $row ) {
			$this->collapse_backward( $row );
			$this->log( 'redirect.auto_created', $row, array( 'post_id' => $post_id ) );
		}

		return $id;
	}

	/**
	 * Every redirect (switched on or off) whose source a request to this address would match.
	 *
	 * @param string $address Path and query.
	 * @return list<RedirectRow>
	 */
	private function rows_matching( string $address ): array {
		$rows = array();
		foreach ( SourcePath::candidates( $address ) as $ignore_query => $by_slash ) {
			foreach ( $by_slash as $ignore_slash => $key ) {
				$row = $this->repository->find_by_hash( SourcePath::hash( $key ) );
				if ( null !== $row && (int) $row['ignore_query'] === $ignore_query && (int) $row['ignore_slash'] === $ignore_slash ) {
					$rows[ $row['id'] ] = $row;
				}
			}
		}

		return array_values( $rows );
	}

	/**
	 * The redirect a request to this address uses: the most exact match first (query and
	 * slash kept, then slash-insensitive, then without the query).
	 *
	 * @param string $address      Path and query.
	 * @param bool   $enabled_only Only redirects that are switched on.
	 * @return RedirectRow|null
	 */
	public function match_row( string $address, bool $enabled_only = true ): ?array {
		$candidates = SourcePath::candidates( $address );
		$hashes     = array();
		foreach ( $candidates as $by_slash ) {
			foreach ( $by_slash as $key ) {
				$hashes[] = SourcePath::hash( $key );
			}
		}

		$rows = $enabled_only ? $this->repository->lookup( $hashes ) : $this->rows_matching( $address );
		$by   = array();
		foreach ( $rows as $row ) {
			$by[ $row['source_hash'] ] = $row;
		}

		foreach ( array( array( 0, 0 ), array( 0, 1 ), array( 1, 0 ), array( 1, 1 ) ) as $flags ) {
			$hash = SourcePath::hash( $candidates[ $flags[0] ][ $flags[1] ] );
			$row  = $by[ $hash ] ?? null;
			if ( null !== $row && (int) $row['ignore_query'] === $flags[0] && (int) $row['ignore_slash'] === $flags[1] ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Where a redirect sends people now: an absolute URL, or null when there is nowhere to go
	 * (a 410, a post that isn't published, a host no longer allowed).
	 *
	 * @param array $row Row.
	 * @phpstan-param RedirectRow $row
	 */
	public function target_url( array $row ): ?string {
		if ( 'post' === $row['target_type'] ) {
			$post = null === $row['target_post_id'] ? null : get_post( $row['target_post_id'] );
			if ( ! $post instanceof WP_Post || ! self::is_live( $post ) ) {
				return null;
			}
			$link = get_permalink( $post );

			return is_string( $link ) && '' !== $link ? $link : null;
		}

		if ( 'url' !== $row['target_type'] || '' === $row['target_url'] ) {
			return null;
		}

		if ( str_starts_with( $row['target_url'], '/' ) ) {
			return self::origin() . $row['target_url'];
		}

		$host = wp_parse_url( $row['target_url'], PHP_URL_HOST );
		$port = wp_parse_url( $row['target_url'], PHP_URL_PORT );
		if ( ! is_string( $host ) ) {
			return null;
		}
		$host = strtolower( $host );
		if ( ! $this->settings->host_allowed( $host ) && ! ( is_int( $port ) && $this->settings->host_allowed( $host . ':' . $port ) ) ) {
			return null;
		}

		return $row['target_url'];
	}

	/**
	 * The target's path on this site (`/path?query`), or null for another host or no target.
	 *
	 * @param array<string, string|int|null> $columns Columns.
	 */
	private function internal_target_path( array $columns ): ?string {
		if ( 'post' === $columns['target_type'] && null !== $columns['target_post_id'] ) {
			$link = get_permalink( (int) $columns['target_post_id'] );

			return is_string( $link ) ? $this->internal_path( $link ) : null;
		}
		if ( 'url' === $columns['target_type'] && is_string( $columns['target_url'] ) && str_starts_with( $columns['target_url'], '/' ) ) {
			return $columns['target_url'];
		}

		return null;
	}

	/**
	 * `/path?query` when the address is on this site (a path, or a full address on this
	 * site's host), else null.
	 *
	 * @param string $address Address.
	 */
	public function internal_path( string $address ): ?string {
		$address = trim( $address );
		if ( '' === $address ) {
			return null;
		}
		if ( str_starts_with( $address, '/' ) && ! str_starts_with( $address, '//' ) ) {
			return SourcePath::clean( $address );
		}
		if ( ! preg_match( '#^(https?:)?//#i', $address ) ) {
			return preg_match( '#^[a-z][a-z0-9+.-]*:#i', $address ) ? null : SourcePath::clean( '/' . $address );
		}

		$parts = wp_parse_url( str_starts_with( $address, '//' ) ? 'https:' . $address : $address );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		if ( self::bare_host( $host ) !== self::bare_host( self::home_host() ) ) {
			return null;
		}

		return SourcePath::clean( $address );
	}

	/**
	 * Fields of a row as input, for a partial update.
	 *
	 * @param array $row Row.
	 * @phpstan-param RedirectRow $row
	 * @return array<string, mixed>
	 */
	private function input_of( array $row ): array {
		return array(
			'source'         => $row['source_path'],
			'ignore_query'   => $row['ignore_query'],
			'ignore_slash'   => $row['ignore_slash'],
			'target_type'    => 'none' === $row['target_type'] ? 'url' : $row['target_type'],
			'target_url'     => $row['target_url'],
			'target_post_id' => $row['target_post_id'],
			'status_code'    => $row['status_code'],
			'enabled'        => $row['enabled'],
			'note'           => $row['note'],
		);
	}

	/**
	 * The REST and screen shape of a redirect.
	 *
	 * @param array $row Row.
	 * @phpstan-param RedirectRow $row
	 * @return array<string, mixed>
	 */
	public function shape( array $row ): array {
		$target = array(
			'type'    => $row['target_type'],
			'url'     => null,
			'path'    => '' === $row['target_url'] ? null : $row['target_url'],
			'post_id' => $row['target_post_id'],
			'title'   => null,
			'status'  => null,
		);
		if ( 'post' === $row['target_type'] && null !== $row['target_post_id'] ) {
			$post = get_post( $row['target_post_id'] );
			if ( $post instanceof WP_Post ) {
				$target['title']  = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
				$target['status'] = $post->post_status;
			}
		}
		$target['url'] = $this->target_url( $row );

		return array(
			'id'             => $row['id'],
			'source'         => $row['source_path'],
			'ignore_query'   => $row['ignore_query'],
			'ignore_slash'   => $row['ignore_slash'],
			'target'         => $target,
			'status_code'    => $row['status_code'],
			'enabled'        => $row['enabled'],
			'origin'         => $row['origin'],
			'note'           => $row['note'],
			'target_missing' => $row['target_missing'],
			'hits'           => $row['hits'],
			'last_hit_at'    => null === $row['last_hit_at'] ? null : Dates::to_iso( $row['last_hit_at'] ),
			'created_by'     => $row['created_by'],
			'created_at'     => Dates::to_iso( $row['created_at'] ),
			'updated_at'     => Dates::to_iso( $row['updated_at'] ),
		);
	}

	/**
	 * Whether a post is published and has a public address.
	 *
	 * @param WP_Post $post Post.
	 */
	public static function is_live( WP_Post $post ): bool {
		return 'publish' === $post->post_status && 'attachment' !== $post->post_type && is_post_type_viewable( $post->post_type );
	}

	/**
	 * A yes/no input: booleans, 1/0, yes/no, true/false, on/off.
	 *
	 * @param mixed $value   Value.
	 * @param bool  $fallback When empty or unknown.
	 */
	public static function flag( $value, bool $fallback ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return 0 !== $value;
		}
		$text = strtolower( trim( is_scalar( $value ) ? (string) $value : '' ) );
		if ( in_array( $text, array( '1', 'yes', 'y', 'true', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $text, array( '0', 'no', 'n', 'false', 'off' ), true ) ) {
			return false;
		}

		return $fallback;
	}

	/**
	 * This site's path: `/`, or `/blog/` for a sub-folder install.
	 */
	public static function home_path(): string {
		$path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );

		return is_string( $path ) && '' !== $path ? $path : '/';
	}

	/**
	 * This site's host, with its port when it has one.
	 */
	public static function home_host(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );

		return strtolower( is_string( $host ) ? $host : '' ) . ( is_int( $port ) ? ':' . $port : '' );
	}

	/**
	 * `https://host[:port]` of this site.
	 */
	public static function origin(): string {
		$scheme = wp_parse_url( home_url(), PHP_URL_SCHEME );

		return ( is_string( $scheme ) ? $scheme : 'https' ) . '://' . self::home_host();
	}

	/**
	 * A host without a leading `www.`.
	 *
	 * @param string $host Host.
	 */
	private static function bare_host( string $host ): string {
		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * `409 eorb_redirect_loop`.
	 */
	private static function loop_error(): RestError {
		return new RestError(
			'eorb_redirect_loop',
			__( 'This redirect would send people back to where they started. Choose another target.', 'editorialorbit' ),
			409,
			array( 'params' => array( 'target_url' => __( 'This target leads back to the source.', 'editorialorbit' ) ) )
		);
	}

	/**
	 * A short description for the Activity log.
	 *
	 * @param array $row Row.
	 * @phpstan-param RedirectRow $row
	 * @return array<string, mixed>
	 */
	private function summary( array $row ): array {
		return array(
			'source'      => $row['source_path'],
			'target'      => 'post' === $row['target_type'] ? 'post:' . (int) $row['target_post_id'] : $row['target_url'],
			'status_code' => $row['status_code'],
			'enabled'     => $row['enabled'],
		);
	}

	/**
	 * Log a change (Activity log, object type `redirect`).
	 *
	 * @param string               $action Action.
	 * @param array                $row    Row.
	 * @phpstan-param RedirectRow $row
	 * @param array<string, mixed> $meta   Extra.
	 * @param array<string, mixed> $before Values before, for updates.
	 */
	private function log( string $action, array $row, array $meta = array(), array $before = array() ): void {
		if ( null === $this->activity || $this->quiet ) {
			return;
		}
		$args = array(
			'after' => $this->summary( $row ),
			'meta'  => array() === $meta ? null : $meta,
		);
		if ( array() !== $before ) {
			$args['before'] = $before;
		}
		$this->activity->log( $action, 'redirect', $row['id'], $args );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
