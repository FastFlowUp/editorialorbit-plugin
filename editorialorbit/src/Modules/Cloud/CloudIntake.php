<?php
/**
 * The intake API on the site (M9-T03, EO-CLD-033; cloud.md §13, R900–R904).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Media\RemoteMediaFetcher;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Url;
use WP_REST_Request;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a task the cloud accepted from another system into a task with a linked post, always
 * as a draft (or sent to review): intake never publishes, so the workflow and the approval
 * check apply as for any other task.
 *
 * - **Opt-in.** Nothing is registered or polled until the site is connected and an
 *   administrator turned **Tasks from other systems** on in Settings › EditorialOrbit Cloud (default off). The
 *   tasks are created as that administrator; the author is matched by email.
 * - **Push mode.** The cloud calls `POST /editorialorbit/v1/cloud/intake`, signed with a
 *   pinned cloud key (Rest\IntakeController); the answer is signed with the site key.
 * - **Collect mode** (`relay_mode: collect`, a site behind a firewall): the job
 *   `eorb_cloud_intake_collect` polls `GET /v1/intake/inbox` every minute and acknowledges
 *   with the status it would have answered.
 * - **Idempotent.** The same request ID again answers what it did the first time, warnings
 *   included (post meta `_eorb_intake_warnings`); a featured image already in the Library (the
 *   site's own file, or one fetched before from the same address) is reused, not fetched again; the same
 *   `external_id` updates the task it created before (post meta `_eorb_intake_external_id`),
 *   unless its post is published, scheduled or private (`409 eorb_intake_published`).
 * - **For this site only.** A delivery names the site (`site_uuid`); one for another site is
 *   refused (`403 eorb_intake_wrong_site`), because every site pins the same cloud key (R922).
 * - Task, campaign and custom fields go through the plugin's own REST routes as the acting
 *   user, so their checks, permissions and the fields service apply (custom field storage is
 *   the fields service's business, M9-T01). Fields this site doesn't have are skipped with a
 *   warning rather than failing the task.
 */
class CloudIntake {

	public const COLLECT_JOB = 'eorb_cloud_intake_collect';

	/** Post meta: the caller's ID for the content (same ID → update). */
	public const META_EXTERNAL = '_eorb_intake_external_id';

	/**
	 * Post statuses readers (or a schedule) already see: intake doesn't update these posts.
	 *
	 * @var list<string>
	 */
	public const LIVE_STATUSES = array( 'publish', 'future', 'private' );

	/** Post meta: the request that created the post. */
	public const META_ORIGIN = '_eorb_intake_origin';

	/** Post meta: the last request applied to the post. */
	public const META_LAST = '_eorb_intake_last';

	/** Post meta: the warnings the last request was answered with (a repeat answers them too). */
	public const META_WARNINGS = '_eorb_intake_warnings';

	public const ACTIVITY_CREATED = 'task.intake_created';

	public const ACTIVITY_UPDATED = 'task.intake_updated';

	/**
	 * Build the intake.
	 *
	 * @param CloudClient $client    Client.
	 * @param \Closure    $container `fn(): Container`.
	 */
	public function __construct( private CloudClient $client, private \Closure $container ) {
	}

	/**
	 * Whether this site accepts intake now: connected and switched on here (the cloud checks
	 * the plan and the account's switch before it sends anything).
	 */
	public function accepts(): bool {
		$settings = $this->client->settings();

		return $settings->is_connected() && $settings->switches()['intake'];
	}

	/**
	 * Whether this site collects intake from the cloud (collect mode).
	 */
	public function collects(): bool {
		$settings = $this->client->settings();

		return $this->accepts() && 'collect' === ( $settings->summary()['site']['relay_mode'] ?? 'push' ) && $settings->service_enabled( 'intake' );
	}

	/**
	 * Keep the collect job scheduled exactly while this site collects.
	 */
	public function sync_schedule(): void {
		$scheduled = wp_next_scheduled( self::COLLECT_JOB );
		if ( $this->collects() && false === $scheduled ) {
			wp_schedule_event( time() + 10, CloudRelay::SCHEDULE, self::COLLECT_JOB );
		} elseif ( ! $this->collects() && false !== $scheduled ) {
			wp_clear_scheduled_hook( self::COLLECT_JOB );
		}
	}

	/**
	 * Job `eorb_cloud_intake_collect`: pull due requests, run them, acknowledge.
	 *
	 * @return int Requests processed.
	 */
	public function collect(): int {
		if ( ! $this->collects() ) {
			wp_clear_scheduled_hook( self::COLLECT_JOB );
			return 0;
		}
		$inbox = $this->client->request( 'GET', '/v1/intake/inbox' );
		if ( ! $inbox->ok() ) {
			return 0;
		}

		$results = array();
		foreach ( (array) ( $inbox->body()['requests'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['id'] ?? null ) || ! is_array( $item['delivery'] ?? null ) ) {
				continue;
			}
			$answer    = $this->receive( $item['delivery'] );
			$results[] = array(
				'id'     => $item['id'],
				'status' => $answer['status'],
				'body'   => (string) wp_json_encode( $answer['body'] ),
			);
		}
		if ( array() !== $results ) {
			$this->client->request( 'POST', '/v1/intake/inbox/ack', array( 'results' => $results ) );
		}

		return count( $results );
	}

	/**
	 * Create or update the task for one delivery.
	 *
	 * @param array<string, mixed> $delivery `{request_id, key_name, external_id, task: {…}}` (cloud.md §10.13).
	 * @return array{status: int, body: array<string, mixed>}
	 */
	public function receive( array $delivery ): array {
		$request_id = is_string( $delivery['request_id'] ?? null ) ? $delivery['request_id'] : '';
		$task       = is_array( $delivery['task'] ?? null ) ? $delivery['task'] : null;
		$title      = is_string( $task['title'] ?? null ) ? trim( $task['title'] ) : '';
		if ( 1 !== preg_match( '/^[0-9a-f-]{36}$/i', $request_id ) || null === $task || '' === $title ) {
			return self::error( 400, 'eorb_intake_invalid', __( 'The intake request is missing its ID or the task title.', 'editorialorbit' ) );
		}
		// The cloud signs every site's deliveries with the same key, so a delivery names the site
		// it is for: one sent to another site can't be replayed here (M9 security review, R922).
		$for_site = is_string( $delivery['site_uuid'] ?? null ) ? strtolower( $delivery['site_uuid'] ) : '';
		if ( ! hash_equals( $this->client->settings()->site_uuid(), $for_site ) ) {
			return self::error( 403, 'eorb_intake_wrong_site', __( 'This intake request is for another site.', 'editorialorbit' ) );
		}
		$external = is_string( $delivery['external_id'] ?? null ) && '' !== $delivery['external_id'] ? mb_substr( $delivery['external_id'], 0, 191 ) : null;
		$key_name = is_string( $delivery['key_name'] ?? null ) ? mb_substr( sanitize_text_field( $delivery['key_name'] ), 0, 120 ) : '';

		$acting = $this->acting_user();
		if ( null === $acting ) {
			return self::error( 409, 'eorb_intake_no_user', __( 'No administrator can create these tasks. Turn “Tasks from other systems” off and on again in Settings › EditorialOrbit Cloud.', 'editorialorbit' ) );
		}

		$before = get_current_user_id();
		wp_set_current_user( $acting->ID );
		try {
			return $this->apply( $request_id, $external, $key_name, $task, $title );
		} finally {
			wp_set_current_user( $before );
		}
	}

	/**
	 * The administrator intake acts as: who turned it on, else the first administrator.
	 */
	private function acting_user(): ?WP_User {
		$id   = (int) $this->client->settings()->get( 'intake_user', 0 );
		$user = $id > 0 ? get_userdata( $id ) : false;
		if ( $user instanceof WP_User && user_can( $user, 'eorb_create_tasks' ) ) {
			return $user;
		}
		foreach ( get_users(
			array(
				'role'    => 'administrator',
				'number'  => 5,
				'orderby' => 'ID',
			)
		) as $admin ) {
			if ( $admin instanceof WP_User && user_can( $admin, 'eorb_create_tasks' ) ) {
				return $admin;
			}
		}

		return null;
	}

	/**
	 * Create or update, as the acting user.
	 *
	 * @param string               $request_id Request ID.
	 * @param string|null          $external   External ID.
	 * @param string               $key_name   The API key's name.
	 * @param array<string, mixed> $task       The task.
	 * @param string               $title      Title.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private function apply( string $request_id, ?string $external, string $key_name, array $task, string $title ): array {
		// A delivery that already landed (the acknowledgement was lost): answer the same.
		$done = $this->post_with( self::META_LAST, $request_id );
		if ( null !== $done ) {
			$task_id = $this->task_of( $done );
			if ( null !== $task_id ) {
				$origin   = (string) get_post_meta( $done, self::META_ORIGIN, true );
				$warnings = get_post_meta( $done, self::META_WARNINGS, true );

				return $this->answer( hash_equals( $origin, $request_id ) ? 'created' : 'updated', $task_id, $done, is_array( $warnings ) ? array_values( array_filter( $warnings, 'is_string' ) ) : array() );
			}
		}

		$warnings = array();
		$author   = $this->author( $task['author_email'] ?? null, $warnings );
		$fields   = $this->fields( $task['fields'] ?? null, $warnings );

		$existing_post = null !== $external ? $this->post_with( self::META_EXTERNAL, $external ) : null;
		$task_id       = null !== $existing_post ? $this->task_of( $existing_post ) : null;
		$action        = null === $task_id ? 'created' : 'updated';

		// Intake never publishes, so it never changes what readers see either (R922).
		if ( null !== $task_id && null !== $existing_post && in_array( get_post_status( $existing_post ), self::LIVE_STATUSES, true ) ) {
			return self::error( 409, 'eorb_intake_published', __( 'This task is already published or scheduled, so intake can’t change it. Change it on the site.', 'editorialorbit' ) );
		}

		$params = array( 'title' => mb_substr( $title, 0, 255 ) );
		if ( is_string( $task['planned_at'] ?? null ) && '' !== $task['planned_at'] ) {
			$params['planned_at'] = $task['planned_at'];
		}
		if ( null !== $author ) {
			$params['assignee_id'] = $author->ID;
		}
		if ( is_int( $task['campaign_id'] ?? null ) && $task['campaign_id'] > 0 ) {
			$params['campaign_id'] = $task['campaign_id'];
		}
		if ( array() !== $fields ) {
			$params['fields'] = $fields;
		}
		if ( null === $task_id ) {
			$params['post_type'] = 'post';
			$params['status']    = StatusRegistry::DRAFT;
		}

		$saved = $this->write_task( $task_id, $params, $warnings );
		if ( isset( $saved['error'] ) ) {
			return $saved['error'];
		}
		$task_id = (int) $saved['id'];
		$post_id = (int) ( $saved['post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return self::error( 500, 'eorb_intake_no_post', __( 'The task was created without a post. Try again.', 'editorialorbit' ) );
		}

		$this->write_post( $post_id, $task, $author, $warnings );
		$this->write_terms( $post_id, $task, $warnings );
		$this->write_image( $post_id, $task, $title, $warnings );

		if ( 'created' === $action ) {
			update_post_meta( $post_id, self::META_ORIGIN, $request_id );
		}
		if ( null !== $external ) {
			update_post_meta( $post_id, self::META_EXTERNAL, $external );
		}
		update_post_meta( $post_id, self::META_LAST, $request_id );

		if ( 'in_review' === ( $task['status'] ?? '' ) && StatusRegistry::DRAFT === ( $saved['status'] ?? '' ) ) {
			$moved = $this->dispatch( 'PATCH', '/tasks/' . $task_id, array( 'status' => StatusRegistry::IN_REVIEW ) );
			if ( $moved['status'] >= 300 ) {
				/* translators: %s: why the task couldn't be sent to review. */
				$warnings[] = sprintf( __( 'Left in Draft: %s', 'editorialorbit' ), self::message_of( $moved['data'] ) );
			}
		}

		$this->log( $action, $task_id, $key_name, $external, $request_id, $warnings );

		$answer = $this->answer( $action, $task_id, $post_id, $warnings );
		// The same request again answers the same, warnings included.
		update_post_meta( $post_id, self::META_WARNINGS, $answer['body']['warnings'] );

		return $answer;
	}

	/**
	 * `POST /tasks` or `PATCH /tasks/{id}`; a campaign, assignee or date the site refuses is
	 * dropped with a warning and the write tried once more.
	 *
	 * @param int|null             $task_id  Task to update, or null to create.
	 * @param array<string, mixed> $params   Parameters.
	 * @param string[]             $warnings Warnings so far.
	 * @return array<string, mixed> The task data, or `['error' => answer]`.
	 */
	private function write_task( ?int $task_id, array $params, array &$warnings ): array {
		$method = null === $task_id ? 'POST' : 'PATCH';
		$route  = null === $task_id ? '/tasks' : '/tasks/' . $task_id;
		$result = $this->dispatch( $method, $route, $params );
		if ( 400 === $result['status'] ) {
			$bad      = is_array( $result['data']['data']['params'] ?? null ) ? $result['data']['data']['params'] : array();
			$optional = array_intersect_key( $bad, array_flip( array( 'campaign_id', 'assignee_id', 'planned_at', 'fields' ) ) );
			if ( array() !== $optional && count( $optional ) === count( $bad ) ) {
				foreach ( $optional as $name => $message ) {
					/* translators: 1: parameter name, 2: why it was refused. */
					$warnings[] = sprintf( __( '%1$s skipped: %2$s', 'editorialorbit' ), (string) $name, is_string( $message ) ? $message : '' );
					unset( $params[ $name ] );
				}
				$result = $this->dispatch( $method, $route, $params );
			}
		}
		if ( $result['status'] >= 300 ) {
			$data = is_array( $result['data'] ) ? $result['data'] : array();

			return array(
				'error' => array(
					'status' => $result['status'],
					'body'   => array(
						'code'    => is_string( $data['code'] ?? null ) ? $data['code'] : 'eorb_intake_failed',
						'message' => self::message_of( $data ),
						'data'    => array( 'status' => $result['status'] ) + ( is_array( $data['data']['params'] ?? null ) ? array( 'params' => $data['data']['params'] ) : array() ),
					),
				),
			);
		}

		return is_array( $result['data'] ) ? $result['data'] : array();
	}

	/**
	 * One plugin REST call as the current user.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under `editorialorbit/v1`.
	 * @param array<string, mixed> $params Body.
	 * @return array{status: int, data: mixed}
	 */
	private function dispatch( string $method, string $route, array $params ): array {
		$request = new WP_REST_Request( $method, '/editorialorbit/v1' . $route );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $params ) );
		$response = rest_do_request( $request );

		return array(
			'status' => $response->get_status(),
			'data'   => rest_get_server()->response_to_data( $response, false ),
		);
	}

	/**
	 * Content, excerpt, slug and author on the linked post. Content from another system is
	 * filtered like a contributor's (`wp_kses_post`), whoever intake acts as.
	 *
	 * @param int                  $post_id  Post.
	 * @param array<string, mixed> $task     Task.
	 * @param WP_User|null         $author   Matched author.
	 * @param string[]             $warnings Warnings so far.
	 */
	private function write_post( int $post_id, array $task, ?WP_User $author, array &$warnings ): void {
		$post = array( 'ID' => $post_id );
		if ( is_string( $task['content'] ?? null ) ) {
			$post['post_content'] = wp_kses_post( $task['content'] );
		}
		if ( is_string( $task['excerpt'] ?? null ) ) {
			$post['post_excerpt'] = sanitize_textarea_field( $task['excerpt'] );
		}
		if ( is_string( $task['slug'] ?? null ) && '' !== $task['slug'] ) {
			$post['post_name'] = sanitize_title( $task['slug'] );
		}
		if ( null !== $author ) {
			$post['post_author'] = $author->ID;
		}
		if ( count( $post ) < 2 ) {
			return;
		}
		$result = wp_update_post( wp_slash( $post ), true );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: error message. */
			$warnings[] = sprintf( __( 'The post content wasn’t saved: %s', 'editorialorbit' ), $result->get_error_message() );
		}
	}

	/**
	 * Categories and tags by slug or name; unknown ones created only when the account allows it.
	 *
	 * @param int                  $post_id  Post.
	 * @param array<string, mixed> $task     Task.
	 * @param string[]             $warnings Warnings so far.
	 */
	private function write_terms( int $post_id, array $task, array &$warnings ): void {
		$create = ! empty( $task['create_terms'] );
		foreach ( array(
			'category' => $task['categories'] ?? array(),
			'post_tag' => $task['tags'] ?? array(),
		) as $taxonomy => $names ) {
			if ( ! is_array( $names ) || array() === $names || ! is_object_in_taxonomy( 'post', $taxonomy ) ) {
				continue;
			}
			$ids = array();
			foreach ( $names as $name ) {
				if ( ! is_string( $name ) || '' === trim( $name ) ) {
					continue;
				}
				$name = trim( $name );
				$term = get_term_by( 'slug', sanitize_title( $name ), $taxonomy );
				$term = false !== $term ? $term : get_term_by( 'name', $name, $taxonomy );
				if ( false === $term && $create ) {
					$made  = wp_insert_term( $name, $taxonomy );
					$ids[] = is_wp_error( $made ) ? 0 : (int) $made['term_id'];
					continue;
				}
				if ( false === $term ) {
					$warnings[] = 'category' === $taxonomy
						/* translators: %s: category name. */
						? sprintf( __( 'Category “%s” doesn’t exist on this site and wasn’t created.', 'editorialorbit' ), $name )
						/* translators: %s: tag name. */
						: sprintf( __( 'Tag “%s” doesn’t exist on this site and wasn’t created.', 'editorialorbit' ), $name );
					continue;
				}
				$ids[] = (int) $term->term_id;
			}
			$ids = array_values( array_filter( $ids ) );
			if ( array() !== $ids ) {
				wp_set_object_terms( $post_id, $ids, $taxonomy );
			}
		}
	}

	/**
	 * The featured image, fetched under the same address rules as "Image from a link"
	 * (EO-WF-044: public addresses only, size and type limits). A failure is a warning.
	 *
	 * @param int                  $post_id  Post.
	 * @param array<string, mixed> $task     Task.
	 * @param string               $title    Task title (alt text fallback).
	 * @param string[]             $warnings Warnings so far.
	 */
	private function write_image( int $post_id, array $task, string $title, array &$warnings ): void {
		$image = is_array( $task['featured_image'] ?? null ) ? $task['featured_image'] : null;
		$url   = is_string( $image['url'] ?? null ) ? $image['url'] : '';
		if ( '' === $url ) {
			return;
		}
		$current = (int) get_post_thumbnail_id( $post_id );
		if ( $current > 0 && get_post_meta( $current, '_eorb_source_url', true ) === $url ) {
			return; // Same image as last time.
		}
		// An image of this site's Library, or one fetched before from the same address, is used
		// as it is, as the posts import does: every delivery would otherwise add a copy.
		$known = RemoteMediaFetcher::library_image( $url );
		if ( $known > 0 ) {
			if ( $known !== $current ) {
				set_post_thumbnail( $post_id, $known );
			}
			return;
		}
		$container = ( $this->container )();
		if ( ! $container->has( RemoteMediaFetcher::class ) ) {
			$warnings[] = __( 'The featured image wasn’t added: images from links aren’t available on this site.', 'editorialorbit' );
			return;
		}
		$alt = is_string( $image['alt'] ?? null ) && '' !== trim( $image['alt'] ) ? $image['alt'] : $title;
		try {
			$fetcher = $container->get( RemoteMediaFetcher::class );
			$preview = $fetcher->preview( $url, get_current_user_id() );
			$added   = $fetcher->import( (string) $preview['token'], get_current_user_id(), mb_substr( $alt, 0, 250 ) );
			set_post_thumbnail( $post_id, (int) $added['attachment_id'] );
		} catch ( \Throwable $error ) {
			/* translators: %s: why the image couldn't be added. */
			$warnings[] = sprintf( __( 'The featured image wasn’t added: %s', 'editorialorbit' ), $error->getMessage() );
		}
	}

	/**
	 * The author by email: a user of this site who can edit posts.
	 *
	 * @param mixed    $email    Email.
	 * @param string[] $warnings Warnings so far.
	 */
	private function author( $email, array &$warnings ): ?WP_User {
		if ( ! is_string( $email ) || '' === $email ) {
			return null;
		}
		$user = get_user_by( 'email', $email );
		if ( ! $user instanceof WP_User || ! user_can( $user, 'edit_posts' ) ) {
			/* translators: %s: email address. */
			$warnings[] = sprintf( __( 'No author on this site uses %s; the task has no assignee.', 'editorialorbit' ), $email );
			return null;
		}

		return $user;
	}

	/**
	 * Keep the fields this site has and accepts; skip the others with a warning.
	 *
	 * @param mixed    $fields   `{key: value}`.
	 * @param string[] $warnings Warnings so far.
	 * @return array<string, mixed>
	 */
	private function fields( $fields, array &$warnings ): array {
		if ( ! is_array( $fields ) || array() === $fields ) {
			return array();
		}
		$container = ( $this->container )();
		if ( ! $container->has( FieldValues::class ) ) {
			$warnings[] = __( 'Custom fields were skipped: Custom fields is turned off on this site.', 'editorialorbit' );
			return array();
		}
		$checked = $container->get( FieldValues::class )->check( $fields, 'task', 'post' );
		foreach ( $checked['errors'] as $name => $message ) {
			$warnings[] = $name . ': ' . $message;
		}

		return $checked['values'];
	}

	/**
	 * The post with this meta value (any status but trash).
	 *
	 * @param string $key   Meta key.
	 * @param string $value Value.
	 */
	private function post_with( string $key, string $value ): ?int {
		$ids = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => array_keys( get_post_stati( array( 'internal' => false ) ) ),
				'meta_key'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one lookup per intake request.
				'meta_value'     => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one lookup per intake request.
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);

		return array() !== $ids ? (int) $ids[0] : null;
	}

	/**
	 * The task linked to a post.
	 *
	 * @param int $post_id Post.
	 */
	private function task_of( int $post_id ): ?int {
		$container = ( $this->container )();
		if ( ! $container->has( TaskRepository::class ) ) {
			return null;
		}
		$task = $container->get( TaskRepository::class )->find_by_post( $post_id );

		return null !== $task ? $task->id : null;
	}

	/**
	 * Activity: "Created by intake" or "Updated by intake", by the key's name.
	 *
	 * @param string      $action     created or updated.
	 * @param int         $task_id    Task.
	 * @param string      $key_name   Key name.
	 * @param string|null $external   External ID.
	 * @param string      $request_id Request ID.
	 * @param string[]    $warnings   Warnings.
	 */
	private function log( string $action, int $task_id, string $key_name, ?string $external, string $request_id, array $warnings ): void {
		$container = ( $this->container )();
		if ( ! $container->has( ActivityLogger::class ) ) {
			return;
		}
		$container->get( ActivityLogger::class )->log(
			'created' === $action ? self::ACTIVITY_CREATED : self::ACTIVITY_UPDATED,
			'task',
			$task_id,
			array(
				'actor_id'        => 0,
				// History reads "{key name} · Created by intake".
				'actor_label'     => '' !== $key_name ? $key_name : __( 'Another system', 'editorialorbit' ),
				'source'          => 'rest',
				'source_event_id' => 'intake:' . $request_id,
				'meta'            => array(
					'external_id' => $external,
					'request_id'  => $request_id,
					'warnings'    => count( $warnings ),
				),
			)
		);
	}

	/**
	 * The success answer.
	 *
	 * @param string   $action   created or updated.
	 * @param int      $task_id  Task.
	 * @param int      $post_id  Post.
	 * @param string[] $warnings Warnings.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private function answer( string $action, int $task_id, int $post_id, array $warnings ): array {
		return array(
			'status' => 'created' === $action ? 201 : 200,
			'body'   => array(
				'action'   => $action,
				'task_id'  => $task_id,
				'post_id'  => $post_id,
				'edit_url' => Url::task( $task_id ),
				'warnings' => array_values( array_map( static fn( string $w ): string => mb_substr( $w, 0, 300 ), array_slice( $warnings, 0, 20 ) ) ),
			),
		);
	}

	/**
	 * An error answer.
	 *
	 * @param int    $status  Status.
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function error( int $status, string $code, string $message ): array {
		return array(
			'status' => $status,
			'body'   => array(
				'code'    => $code,
				'message' => $message,
				'data'    => array( 'status' => $status ),
			),
		);
	}

	/**
	 * The message of a REST error body.
	 *
	 * @param mixed $data Body.
	 */
	private static function message_of( $data ): string {
		return is_array( $data ) && is_string( $data['message'] ?? null ) ? $data['message'] : __( 'The site refused the task.', 'editorialorbit' );
	}
}
