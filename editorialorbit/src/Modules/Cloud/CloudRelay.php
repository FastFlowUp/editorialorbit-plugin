<?php
/**
 * The publishing relay on the site (M8-T09, EO-CLD-010; cloud.md §10.3, R612).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use EditorialOrbit\Support\RemoteData;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Three parts, each only while this site is connected and the relay is on here and in the plan:
 *
 * - **Main site (hand-off).** `eorb_sites_relay_publication` (from the Sites pusher): the signed
 *   connector request the pusher would have sent goes to `POST /v1/relay/publications` instead;
 *   the delivery is kept in `eorb_cloud_relay_pending` and the job `eorb_cloud_relay_poll` asks
 *   `GET /v1/relay/publications` every minute until it's delivered or failed, telling Sites
 *   through `eorb_relay_delivery_updated`. Any refusal (target not connected to the same
 *   organisation, no plan, switched off, unreachable) answers null and Sites publishes directly.
 * - **Connected site (receiving).** `eorb_hub_relay_key` gives connector-core the pinned cloud
 *   key, so a relayed request with an older signature and a fresh countersignature is accepted.
 * - **Collect mode** (a site behind a firewall, `relay_mode: collect`): the job
 *   `eorb_cloud_relay_collect` polls `GET /v1/relay/inbox` every minute, runs each request
 *   through the REST server exactly as if it had arrived over HTTP, and acknowledges each with
 *   the status it answered (`POST /v1/relay/inbox/ack`).
 */
class CloudRelay {

	public const PENDING_OPTION = 'eorb_cloud_relay_pending';
	public const POLL_JOB       = 'eorb_cloud_relay_poll';
	public const COLLECT_JOB    = 'eorb_cloud_relay_collect';
	public const SCHEDULE       = 'eorb_cloud_minute';
	public const TERMINAL       = array( 'delivered', 'collected', 'failed' );

	/**
	 * Build the relay.
	 *
	 * @param CloudClient $client Client.
	 */
	public function __construct( private CloudClient $client ) {
	}

	/**
	 * Whether the main site hands publications to the relay now.
	 */
	public function enabled(): bool {
		return $this->client->settings()->service_enabled( 'relay' );
	}

	/**
	 * Whether this site collects its publications from the relay.
	 */
	public function collects(): bool {
		$settings = $this->client->settings();

		return $settings->is_connected() && 'collect' === ( $settings->summary()['site']['relay_mode'] ?? 'push' ) && $settings->service_enabled( 'relay' );
	}

	/**
	 * `eorb_sites_relay_publication`: hand a signed publication to the relay.
	 *
	 * @param mixed $handed      Null, or a delivery another callback made.
	 * @param mixed $publication `{reference, target_site_uuid, request: {method, path, query, headers, body}}`.
	 * @param mixed $target_id   The publish target.
	 * @return mixed The delivery `{id, status, attempts, …}`, or null to publish directly.
	 */
	public function hand_off( $handed, $publication = null, $target_id = 0 ) {
		if ( null !== $handed || ! is_array( $publication ) || ! $this->enabled() ) {
			return $handed;
		}
		// The contract's `query` is an object: an empty PHP array would go out as `[]`.
		if ( isset( $publication['request'] ) && is_array( $publication['request'] ) ) {
			$publication['request']['query'] = (object) ( is_array( $publication['request']['query'] ?? null ) ? $publication['request']['query'] : array() );
		}
		$result   = $this->client->request( 'POST', '/v1/relay/publications', $publication );
		$delivery = $result->ok() && is_array( $result->body()['delivery'] ?? null ) ? self::clean_delivery( $result->body()['delivery'] ) : null;
		if ( null === $delivery || '' === $delivery['id'] ) {
			return null;
		}

		$pending                    = self::pending();
		$pending[ $delivery['id'] ] = (int) $target_id;
		update_option( self::PENDING_OPTION, $pending, false );
		if ( ! wp_next_scheduled( self::POLL_JOB ) ) {
			wp_schedule_single_event( time() + 30, self::POLL_JOB );
		}

		return $delivery;
	}

	/**
	 * Deliveries still on their way: delivery ID => target ID.
	 *
	 * @return array<string, int>
	 */
	public static function pending(): array {
		$stored = get_option( self::PENDING_OPTION, array() );

		return is_array( $stored ) ? array_map( 'intval', array_filter( $stored, 'is_numeric' ) ) : array();
	}

	/**
	 * Job `eorb_cloud_relay_poll`: ask about the pending deliveries and tell Sites.
	 */
	public function poll(): void {
		$pending = self::pending();
		if ( array() === $pending ) {
			return;
		}
		if ( ! $this->client->settings()->is_connected() ) {
			// Disconnected: Sites can't hear back any more; its own retries take over.
			foreach ( $pending as $id => $target_id ) {
				$this->tell(
					$target_id,
					array(
						'id'         => $id,
						'status'     => 'failed',
						'last_error' => __( 'This site was disconnected from EditorialOrbit Cloud before the relay delivered it.', 'editorialorbit' ),
					)
				);
			}
			delete_option( self::PENDING_OPTION );
			return;
		}

		foreach ( array_chunk( array_keys( $pending ), 50 ) as $ids ) {
			$result = $this->client->request( 'GET', '/v1/relay/publications', null, array( 'ids' => implode( ',', $ids ) ) );
			if ( ! $result->ok() ) {
				break;
			}
			foreach ( (array) ( $result->body()['deliveries'] ?? array() ) as $delivery ) {
				$delivery = self::clean_delivery( is_array( $delivery ) ? $delivery : array() );
				$id       = $delivery['id'];
				if ( ! isset( $pending[ $id ] ) ) {
					continue;
				}
				$this->tell( $pending[ $id ], $delivery );
				if ( in_array( $delivery['status'], self::TERMINAL, true ) ) {
					unset( $pending[ $id ] );
				}
			}
		}

		if ( array() === $pending ) {
			delete_option( self::PENDING_OPTION );
			return;
		}
		update_option( self::PENDING_OPTION, $pending, false );
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::POLL_JOB );
	}

	/**
	 * The fields of a delivery this site uses, cleaned. `response` stays as the target site sent
	 * it: it is JSON, and Pusher cleans each value it takes out of it.
	 *
	 * @param array<mixed> $delivery Delivery from the cloud.
	 * @return array{id: string, status: string, attempts: int, last_status: int, last_error: string, response: string}
	 */
	private static function clean_delivery( array $delivery ): array {
		$id = is_string( $delivery['id'] ?? null ) && 1 === preg_match( '/^[A-Za-z0-9_.:-]{1,100}$/D', $delivery['id'] ) ? $delivery['id'] : '';

		return array(
			'id'          => $id,
			'status'      => is_string( $delivery['status'] ?? null ) ? sanitize_key( $delivery['status'] ) : 'queued',
			'attempts'    => is_numeric( $delivery['attempts'] ?? null ) ? (int) $delivery['attempts'] : 0,
			'last_status' => is_numeric( $delivery['last_status'] ?? null ) ? (int) $delivery['last_status'] : 0,
			'last_error'  => RemoteData::text( $delivery['last_error'] ?? '', 500 ),
			'response'    => is_string( $delivery['response'] ?? null ) ? $delivery['response'] : '',
		);
	}

	/**
	 * Fire `eorb_relay_delivery_updated`.
	 *
	 * @param int                  $target_id Target.
	 * @param array<string, mixed> $delivery  Delivery.
	 */
	private function tell( int $target_id, array $delivery ): void {
		/**
		 * A relayed publication changed state (queued, waiting, delivering, delivered, collected
		 * or failed). Sites updates the publish target.
		 *
		 * @param int                  $target_id Publish target ID.
		 * @param array<string, mixed> $delivery  `{id, status, attempts, last_status, last_error, response?}`.
		 */
		do_action( 'eorb_relay_delivery_updated', $target_id, $delivery );
	}

	/**
	 * `eorb_hub_relay_key`: the cloud keys a relayed request may be countersigned with: the
	 * pinned key, and the next one during a key rotation (R643) when this copy knows it.
	 *
	 * @param mixed $keys Keys so far.
	 * @return mixed
	 */
	public function relay_key( $keys ) {
		if ( null !== $keys ) {
			return $keys;
		}
		$settings = $this->client->settings();
		if ( ! $settings->is_connected() ) {
			return null;
		}
		$pinned = array_values( $settings->cloud_keys() );

		return array() !== $pinned ? $pinned : null;
	}

	/**
	 * Keep the collect job scheduled exactly while this site collects.
	 */
	public function sync_schedule(): void {
		$scheduled = wp_next_scheduled( self::COLLECT_JOB );
		if ( $this->collects() && false === $scheduled ) {
			wp_schedule_event( time() + 10, self::SCHEDULE, self::COLLECT_JOB );
		} elseif ( ! $this->collects() && false !== $scheduled ) {
			wp_clear_scheduled_hook( self::COLLECT_JOB );
		}
	}

	/**
	 * Job `eorb_cloud_relay_collect`: pull due deliveries, run them, acknowledge.
	 *
	 * @return int Requests processed.
	 */
	public function collect(): int {
		if ( ! $this->collects() ) {
			wp_clear_scheduled_hook( self::COLLECT_JOB );
			return 0;
		}
		$inbox = $this->client->request( 'GET', '/v1/relay/inbox' );
		if ( ! $inbox->ok() ) {
			return 0;
		}

		$results = array();
		foreach ( (array) ( $inbox->body()['deliveries'] ?? array() ) as $delivery ) {
			if ( ! is_array( $delivery ) || ! is_string( $delivery['id'] ?? null ) || ! is_array( $delivery['request'] ?? null ) ) {
				continue;
			}
			$results[] = array( 'id' => $delivery['id'] ) + $this->run( $delivery['request'], is_array( $delivery['relay']['headers'] ?? null ) ? $delivery['relay']['headers'] : array() );
		}
		if ( array() !== $results ) {
			$this->client->request( 'POST', '/v1/relay/inbox/ack', array( 'results' => $results ) );
		}

		return count( $results );
	}

	/**
	 * Run one relayed request through the REST server, as if it had arrived over HTTP.
	 *
	 * @param array<string, mixed> $request       `{method, path, query, headers, body}`.
	 * @param array<string, mixed> $relay_headers The relay's countersignature headers.
	 * @return array{status: int, body: string}
	 */
	public function run( array $request, array $relay_headers ): array {
		$method = strtoupper( (string) ( $request['method'] ?? '' ) );
		$path   = (string) ( $request['path'] ?? '' );
		// Only the signed connector routes: nothing else may arrive through the relay.
		if ( ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) || 1 !== preg_match( '#^/editorialorbit/v1/connector/[A-Za-z0-9/_.~%-]{1,250}$#', $path ) ) {
			return array(
				'status' => 400,
				'body'   => (string) wp_json_encode( array( 'code' => 'eorb_relay_route_refused' ) ),
			);
		}

		$rest = new WP_REST_Request( $method, $path );
		$rest->set_query_params( is_array( $request['query'] ?? null ) ? $request['query'] : array() );
		$rest->set_body( (string) ( $request['body'] ?? '' ) );
		$rest->set_header( 'content-type', 'application/json; charset=utf-8' );
		$headers = ( is_array( $request['headers'] ?? null ) ? $request['headers'] : array() ) + $relay_headers;
		foreach ( $headers as $name => $value ) {
			if ( is_string( $name ) && is_scalar( $value ) && 1 === preg_match( '/^x-eo-[a-z0-9-]{1,40}$/i', $name ) ) {
				$rest->set_header( $name, (string) $value );
			}
		}

		$user = get_current_user_id();
		try {
			$response = rest_do_request( $rest );
		} finally {
			wp_set_current_user( $user ); // The route ran as the acts-as user; the job carries on as before.
		}
		$server = rest_get_server();
		$data   = $server->response_to_data( $response, false );

		return array(
			'status' => $response->get_status(),
			'body'   => mb_substr( (string) wp_json_encode( $data ), 0, 4000 ),
		);
	}

	/**
	 * `cron_schedules`: every minute (the collect job).
	 *
	 * @param mixed $schedules Schedules.
	 * @return mixed
	 */
	public static function schedules( $schedules ) {
		if ( is_array( $schedules ) && ! isset( $schedules[ self::SCHEDULE ] ) ) {
			$schedules[ self::SCHEDULE ] = array(
				'interval' => MINUTE_IN_SECONDS,
				'display'  => __( 'Every minute (EditorialOrbit Cloud)', 'editorialorbit' ),
			);
		}

		return $schedules;
	}
}
