<?php
/**
 * Webhooks from a site to its main site (connector-protocol.md §8, EO-HUB-004).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Webhooks;

use Closure;
use EditorialOrbit\ConnectorCore\Http\Endpoint;
use EditorialOrbit\ConnectorCore\Http\SignedClient;
use EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\ConnectorCore\Receive\PublicationReceiver;
use EditorialOrbit\ConnectorCore\Site\Context;
use EditorialOrbit\ConnectorCore\Site\Health;
use EditorialOrbit\ConnectorCore\Site\Log;
use EditorialOrbit\ConnectorCore\Site\Settings;
use EditorialOrbit\ConnectorCore\Version;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Events, only while paired and only for posts with `_eorb_hub_origin` (never preview copies):
 * - `post.updated`: `wp_after_insert_post` on an update by a person whose result changed the
 *   site's own hash of the post (title, content, excerpt, slug, status, featured image);
 *   sets `_eorb_hub_drift = drifted`. Data `{post_id, remote_id, status, url, modified_at,
 *   content_hash, editor: {id, name}}` (`content_hash` is the site's local hash).
 * - `post.unpublished`: `transition_post_status` from `publish` to anything but `trash`.
 * - `post.trashed` (`wp_trash_post`), `post.deleted` (`before_delete_post`).
 * - `post.published`: `future` → `publish` (scheduled by the main site, published by cron here).
 * - `structure.changed`: categories, tags or people changed; debounced 5 minutes
 *   (`eorb_hub_structure_changed`); data `{changed: ["categories", …]}`.
 * - `health.changed`: WordPress, connector-core or the plugin's version changed (checked on
 *   `admin_init`); data `{health}`.
 * Edits made by connector requests themselves never raise events (Context).
 *
 * Delivery: the job `eorb_hub_webhook_deliver` (WP-Cron, `{event_id}`) sends the signed envelope
 * `{event_id, event, occurred_at, hub_url, site_uuid, protocol, data}` to
 * `POST {api}/editorialorbit/v1/connector/v1/webhooks`; filter `eorb_hub_webhook_payload`.
 * A failure is retried after 1 min, 5 min, 30 min, 2 h, 6 h and 12 h while within 24 hours of the
 * event, then the event is `failed` and listed with Retry on the connector screen.
 */
final class WebhookDispatcher {

	public const JOB           = 'eorb_hub_webhook_deliver';
	public const STRUCTURE_JOB = 'eorb_hub_structure_changed';

	public const BACKOFF  = array( 60, 300, 1800, 7200, 21600, 43200 );
	public const WINDOW   = 86400;
	public const DEBOUNCE = 300;

	private const STRUCTURE_PENDING = 'eorb_hub_structure_pending';
	private const VERSIONS          = 'eorb_hub_reported_versions';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Events.
	 *
	 * @var EventLog
	 */
	private EventLog $events;

	/**
	 * Log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * Health.
	 *
	 * @var Health
	 */
	private Health $health;

	/**
	 * Current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Build the dispatcher.
	 *
	 * @param Settings     $settings Settings.
	 * @param EventLog     $events   Events.
	 * @param Log          $log      Log.
	 * @param Health       $health   Health.
	 * @param Closure|null $clock    Returns Unix time.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( Settings $settings, EventLog $events, Log $log, Health $health, ?Closure $clock = null ) {
		$this->settings = $settings;
		$this->events   = $events;
		$this->log      = $log;
		$this->health   = $health;
		$this->clock    = $clock ?? static fn(): int => time();
	}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_action( 'wp_after_insert_post', array( $this, 'after_insert_post' ), 20, 4 );
		add_action( 'transition_post_status', array( $this, 'transition' ), 20, 3 );
		add_action( 'wp_trash_post', array( $this, 'trashed' ) );
		add_action( 'before_delete_post', array( $this, 'deleted' ), 10, 2 );
		foreach ( array( 'created_category', 'edited_category', 'delete_category' ) as $hook ) {
			add_action(
				$hook,
				function (): void {
					$this->structure_touched( 'categories' );
				}
			);
		}
		foreach ( array( 'created_post_tag', 'edited_post_tag', 'delete_post_tag' ) as $hook ) {
			add_action(
				$hook,
				function (): void {
					$this->structure_touched( 'tags' );
				}
			);
		}
		foreach ( array( 'user_register', 'profile_update', 'deleted_user', 'set_user_role' ) as $hook ) {
			add_action(
				$hook,
				function (): void {
					$this->structure_touched( 'authors' );
				}
			);
		}
		add_action(
			self::JOB,
			function ( $event_id ): void {
				$this->deliver( $event_id );
			}
		);
		add_action( self::STRUCTURE_JOB, array( $this, 'structure_due' ) );
		add_action( 'admin_init', array( $this, 'check_versions' ) );
		add_action(
			'upgrader_process_complete',
			static function (): void {
				delete_transient( self::VERSIONS );
			}
		);
	}

	/**
	 * `wp_after_insert_post`.
	 *
	 * @param int          $post_id     Post.
	 * @param mixed        $post        Post.
	 * @param bool         $update      Whether it was an update.
	 * @param WP_Post|null $post_before Post before.
	 */
	public function after_insert_post( $post_id, $post, $update = false, $post_before = null ): void {
		if ( ! $update || ! $post instanceof WP_Post || 'trash' === $post->post_status || ! $this->watches( $post ) ) {
			return;
		}
		if ( $post_before instanceof WP_Post && 'future' === $post_before->post_status && 'publish' === $post->post_status ) {
			return;
		}

		$hash = PublicationReceiver::local_hash( $post );
		if ( get_post_meta( $post->ID, PublicationReceiver::META_LOCAL_HASH, true ) === $hash ) {
			return;
		}
		update_post_meta( $post->ID, PublicationReceiver::META_LOCAL_HASH, $hash );
		update_post_meta( $post->ID, PublicationReceiver::META_DRIFT, 'drifted' );

		$editor = wp_get_current_user();
		$this->emit(
			'post.updated',
			array(
				'post_id'      => $post->ID,
				'remote_id'    => self::remote_id( $post->ID ),
				'status'       => $post->post_status,
				'url'          => (string) get_permalink( $post ),
				'modified_at'  => mysql_to_rfc3339( $post->post_modified_gmt ),
				'content_hash' => $hash,
				'editor'       => array(
					'id'   => $editor->ID,
					'name' => $editor->display_name,
				),
			),
			$post->ID
		);
	}

	/**
	 * `transition_post_status`.
	 *
	 * @param string $new_status New.
	 * @param string $old_status Old.
	 * @param mixed  $post       Post.
	 */
	public function transition( $new_status, $old_status, $post ): void {
		if ( $new_status === $old_status || ! $post instanceof WP_Post ) {
			return;
		}

		if ( 'future' === $old_status && 'publish' === $new_status && $this->watches( $post ) ) {
			$fresh = get_post( $post->ID );
			if ( $fresh instanceof WP_Post ) {
				update_post_meta( $post->ID, PublicationReceiver::META_LOCAL_HASH, PublicationReceiver::local_hash( $fresh ) );
			}
			$this->emit(
				'post.published',
				array(
					'post_id'      => $post->ID,
					'remote_id'    => self::remote_id( $post->ID ),
					'url'          => (string) get_permalink( $post ),
					'published_at' => mysql_to_rfc3339( $post->post_date_gmt ),
				),
				$post->ID
			);
			return;
		}

		if ( 'publish' === $old_status && 'trash' !== $new_status && $this->watches( $post ) ) {
			$this->emit(
				'post.unpublished',
				array(
					'post_id'    => $post->ID,
					'remote_id'  => self::remote_id( $post->ID ),
					'new_status' => $new_status,
				),
				$post->ID
			);
		}
	}

	/**
	 * `wp_trash_post`.
	 *
	 * @param int $post_id Post.
	 */
	public function trashed( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( $post instanceof WP_Post && $this->watches( $post ) ) {
			$this->emit(
				'post.trashed',
				array(
					'post_id'   => $post->ID,
					'remote_id' => self::remote_id( $post->ID ),
				),
				$post->ID
			);
		}
	}

	/**
	 * `before_delete_post`.
	 *
	 * @param int   $post_id Post.
	 * @param mixed $post    Post.
	 */
	public function deleted( $post_id, $post = null ): void {
		$post = $post instanceof WP_Post ? $post : get_post( (int) $post_id );
		if ( $post instanceof WP_Post && $this->watches( $post ) ) {
			$this->emit(
				'post.deleted',
				array(
					'post_id'   => $post->ID,
					'remote_id' => self::remote_id( $post->ID ),
				),
				$post->ID
			);
		}
	}

	/**
	 * Note a structure change and schedule one `structure.changed` 5 minutes later.
	 *
	 * @param string $what `categories`, `tags` or `authors`.
	 */
	public function structure_touched( string $what ): void {
		if ( Context::is_connector_edit() || ! $this->settings->is_paired() ) {
			return;
		}
		$pending = get_option( self::STRUCTURE_PENDING, array() );
		$pending = is_array( $pending ) ? $pending : array();
		if ( ! in_array( $what, $pending, true ) ) {
			$pending[] = $what;
			update_option( self::STRUCTURE_PENDING, $pending, false );
		}
		if ( false === wp_next_scheduled( self::STRUCTURE_JOB ) ) {
			wp_schedule_single_event( ( $this->clock )() + self::DEBOUNCE, self::STRUCTURE_JOB );
		}
	}

	/**
	 * Job `eorb_hub_structure_changed`.
	 */
	public function structure_due(): void {
		$pending = get_option( self::STRUCTURE_PENDING, array() );
		delete_option( self::STRUCTURE_PENDING );
		if ( is_array( $pending ) && array() !== $pending ) {
			sort( $pending );
			$this->emit( 'structure.changed', array( 'changed' => array_values( $pending ) ) );
		}
	}

	/**
	 * `admin_init`: raise `health.changed` when a reported version changed.
	 */
	public function check_versions(): void {
		if ( null === $this->settings->pairing() || false !== get_transient( self::VERSIONS ) || ! $this->settings->is_paired() ) {
			return;
		}
		set_transient( self::VERSIONS, 1, HOUR_IN_SECONDS );

		$report  = $this->health->report();
		$current = array(
			'wp'      => $report['wp_version'],
			'core'    => $report['connector_core_version'],
			'plugin'  => $report['plugin_version'],
			'php'     => $report['php_version'],
			'outdate' => $report['outdated'],
		);
		$stored  = get_option( self::VERSIONS, null );
		if ( $stored === $current ) {
			return;
		}
		update_option( self::VERSIONS, $current, false );
		if ( null !== $stored ) {
			$this->emit( 'health.changed', array( 'health' => $report ) );
		}
	}

	/**
	 * Record an event and queue its delivery.
	 *
	 * @param string               $event   Event name.
	 * @param array<string, mixed> $data    Data.
	 * @param int                  $post_id Post.
	 * @return array<string, mixed>|null The event, or null when unpaired.
	 */
	public function emit( string $event, array $data, int $post_id = 0 ): ?array {
		if ( ! $this->settings->is_paired() ) {
			return null;
		}

		$record = $this->events->add( $event, $data, ( $this->clock )(), $post_id );
		wp_schedule_single_event( ( $this->clock )(), self::JOB, array( $record['event_id'] ) );

		return $record;
	}

	/**
	 * Job `eorb_hub_webhook_deliver`: send one event; schedule the retry or mark it failed.
	 *
	 * @param mixed $event_id Event ID.
	 * @return string The event's state afterwards (`delivered`, `pending`, `failed`, or `missing`).
	 */
	public function deliver( $event_id ): string {
		$event = is_string( $event_id ) ? $this->events->get( $event_id ) : null;
		if ( null === $event ) {
			return 'missing';
		}
		if ( EventLog::DELIVERED === $event['state'] ) {
			return EventLog::DELIVERED;
		}

		$now      = ( $this->clock )();
		$attempts = (int) $event['attempts'] + 1;
		$error    = $this->send( $event );

		if ( null === $error ) {
			$this->events->update(
				(string) $event['event_id'],
				array(
					'state'        => EventLog::DELIVERED,
					'attempts'     => $attempts,
					'delivered_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
					'last_error'   => '',
				)
			);
			return EventLog::DELIVERED;
		}

		$occurred = (int) strtotime( (string) $event['occurred_at'] );
		$delay    = self::BACKOFF[ $attempts - 1 ] ?? null;
		if ( null === $delay || $now + $delay > $occurred + self::WINDOW ) {
			$this->events->update(
				(string) $event['event_id'],
				array(
					'state'      => EventLog::FAILED,
					'attempts'   => $attempts,
					'last_error' => $error,
				)
			);
			$this->log->record(
				'hub.webhook_failed',
				array(
					'event_id' => $event['event_id'],
					'event'    => $event['event'],
					'error'    => $error,
				)
			);
			return EventLog::FAILED;
		}

		$this->events->update(
			(string) $event['event_id'],
			array(
				'state'      => EventLog::PENDING,
				'attempts'   => $attempts,
				'next_at'    => $now + $delay,
				'last_error' => $error,
			)
		);
		wp_schedule_single_event( $now + $delay, self::JOB, array( (string) $event['event_id'] ) );

		return EventLog::PENDING;
	}

	/**
	 * Retry a failed event now (the connector screen's Retry).
	 *
	 * @param string $event_id Event ID.
	 */
	public function retry( string $event_id ): bool {
		$event = $this->events->get( $event_id );
		if ( null === $event || EventLog::FAILED !== $event['state'] ) {
			return false;
		}

		$this->events->update(
			$event_id,
			array(
				'state'    => EventLog::PENDING,
				'attempts' => 0,
				'next_at'  => ( $this->clock )(),
			)
		);
		wp_schedule_single_event( ( $this->clock )(), self::JOB, array( $event_id ) );

		return true;
	}

	/**
	 * The envelope of an event.
	 *
	 * @param array<string, mixed> $event Stored event.
	 * @return array<string, mixed>
	 */
	public function envelope( array $event ): array {
		$pairing  = $this->settings->pairing() ?? array();
		$envelope = array(
			'event_id'    => (string) $event['event_id'],
			'event'       => (string) $event['event'],
			'occurred_at' => (string) $event['occurred_at'],
			'hub_url'     => home_url( '/' ),
			'site_uuid'   => (string) ( $pairing['site_uuid'] ?? '' ),
			'protocol'    => Version::PROTOCOL_MAX,
			'data'        => is_array( $event['data'] ) ? $event['data'] : array(),
		);

		/**
		 * Filters a webhook before it is signed and sent (hooks.md).
		 *
		 * @param array<string, mixed> $envelope Envelope.
		 * @param string               $event    Event name.
		 * @param int                  $post_id  Post (0 for none).
		 */
		$filtered = apply_filters( 'eorb_hub_webhook_payload', $envelope, $envelope['event'], (int) ( $event['post_id'] ?? 0 ) );

		return is_array( $filtered ) ? $filtered : $envelope; // @phpstan-ignore ternary.elseUnreachable (a filter may return anything)
	}

	/**
	 * Send an event now, outside the queue (deactivation notice), best effort.
	 *
	 * @param string               $event Event name.
	 * @param array<string, mixed> $data  Data.
	 */
	public function send_now( string $event, array $data ): bool {
		if ( ! $this->settings->is_paired() ) {
			return false;
		}
		$record = $this->events->add( $event, $data, ( $this->clock )() );
		$error  = $this->send( $record, 5 );
		$this->events->update( (string) $record['event_id'], null === $error ? array( 'state' => EventLog::DELIVERED ) : array( 'last_error' => $error ) );

		return null === $error;
	}

	/**
	 * Sign and send one event; null on success, else the error.
	 *
	 * @param array<string, mixed> $event   Event.
	 * @param int                  $timeout Seconds.
	 */
	private function send( array $event, int $timeout = SignedClient::TIMEOUT ): ?string {
		$pairing = $this->settings->pairing();
		$keys    = $this->settings->hub_keys();
		$master  = $this->settings->master_public_key();
		if ( null === $pairing || null === $keys || null === $master || ! is_string( $pairing['master_api'] ?? null ) ) {
			return 'not_paired';
		}

		$reply = ( new SignedClient( $keys, $this->clock ) )->send(
			'POST',
			$pairing['master_api'],
			Endpoint::MASTER_WEBHOOKS,
			$this->envelope( $event ),
			$master,
			Identity::headers( (string) ( $pairing['site_uuid'] ?? '' ), home_url( '/' ) ),
			array(),
			$timeout
		);

		if ( is_wp_error( $reply ) ) {
			return $reply->get_error_code() . ': ' . $reply->get_error_message();
		}

		return $reply->ok() ? null : 'http_' . $reply->status . ( null !== $reply->error_code() ? ' ' . $reply->error_code() : '' );
	}

	/**
	 * Whether a post's changes are reported.
	 *
	 * @param WP_Post $post Post.
	 */
	private function watches( WP_Post $post ): bool {
		if ( Context::is_connector_edit() || ! $this->settings->is_paired() ) {
			return false;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || 'eorb-preview' === $post->post_status || 'auto-draft' === $post->post_status ) {
			return false;
		}
		return '' !== (string) get_post_meta( $post->ID, PublicationReceiver::META_ORIGIN, true );
	}

	/**
	 * Remote ID of a post.
	 *
	 * @param int $post_id Post.
	 */
	private static function remote_id( int $post_id ): string {
		return (string) get_post_meta( $post_id, PublicationReceiver::META_REMOTE_ID, true );
	}
}
