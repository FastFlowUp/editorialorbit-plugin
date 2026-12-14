<?php
/**
 * Webhook events waiting, sent and failed on a site (connector-protocol.md §8).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * The Connector has no tables (EO-HUB-007), so events live in the option `eorb_hub_events`
 * (not autoloaded), oldest first, at most 500 and 30 days. Each event:
 * `{event_id, event, occurred_at, data, post_id, state: pending|delivered|failed, attempts,
 * next_at, last_error, delivered_at}`. The same list answers `GET /connector/events` (the main
 * site's hourly pull of missed webhooks), the failed list and Retry on the connector screen.
 */
final class EventLog {

	public const OPTION = 'eorb_hub_events';

	public const MAX = 500;

	public const RETAIN = 2592000;

	public const PENDING   = 'pending';
	public const DELIVERED = 'delivered';
	public const FAILED    = 'failed';

	/**
	 * Every event, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function all(): array {
		$events = get_option( self::OPTION, array() );

		return is_array( $events ) ? array_values( array_filter( $events, static fn( $e ): bool => is_array( $e ) && is_string( $e['event_id'] ?? null ) ) ) : array();
	}

	/**
	 * Add an event.
	 *
	 * @param string               $event       Event name.
	 * @param array<string, mixed> $data        Payload `data`.
	 * @param int                  $occurred_at Unix time.
	 * @param int                  $post_id     Post it is about (0 for none).
	 * @return array<string, mixed> The stored event.
	 */
	public function add( string $event, array $data, int $occurred_at, int $post_id = 0 ): array {
		$record = array(
			'event_id'     => wp_generate_uuid4(),
			'event'        => $event,
			'occurred_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $occurred_at ),
			'data'         => $data,
			'post_id'      => $post_id,
			'state'        => self::PENDING,
			'attempts'     => 0,
			'next_at'      => $occurred_at,
			'last_error'   => '',
			'delivered_at' => null,
		);

		$events   = $this->all();
		$events[] = $record;
		$this->save( $events, $occurred_at );

		return $record;
	}

	/**
	 * One event.
	 *
	 * @param string $event_id Event ID.
	 * @return array<string, mixed>|null
	 */
	public function get( string $event_id ): ?array {
		foreach ( $this->all() as $event ) {
			if ( $event_id === $event['event_id'] ) {
				return $event;
			}
		}

		return null;
	}

	/**
	 * Change fields of one event.
	 *
	 * @param string               $event_id Event ID.
	 * @param array<string, mixed> $changes  Fields.
	 */
	public function update( string $event_id, array $changes ): void {
		$events = $this->all();
		foreach ( $events as $index => $event ) {
			if ( $event_id === $event['event_id'] ) {
				$events[ $index ] = array_merge( $event, $changes );
				$this->save( $events, time() );
				return;
			}
		}
	}

	/**
	 * Events after a given one, oldest first (all kept events when it is unknown or null).
	 *
	 * @param string|null $since_event_id Event ID.
	 * @param int         $limit          Most events.
	 * @return list<array<string, mixed>>
	 */
	public function since( ?string $since_event_id, int $limit = 100 ): array {
		$events = $this->all();
		if ( null !== $since_event_id && '' !== $since_event_id ) {
			foreach ( $events as $index => $event ) {
				if ( $since_event_id === $event['event_id'] ) {
					$events = array_slice( $events, $index + 1 );
					break;
				}
			}
		}

		return array_slice( $events, 0, max( 1, $limit ) );
	}

	/**
	 * Failed events, newest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function failed(): array {
		return array_values( array_reverse( array_filter( $this->all(), static fn( array $e ): bool => self::FAILED === $e['state'] ) ) );
	}

	/**
	 * Forget every event (uninstall, tests).
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Save, dropping old and surplus events (never pending ones younger than 30 days).
	 *
	 * @param list<array<string, mixed>> $events Events.
	 * @param int                        $now    Unix time.
	 */
	private function save( array $events, int $now ): void {
		$cutoff = $now - self::RETAIN;
		$events = array_values(
			array_filter(
				$events,
				static function ( array $event ) use ( $cutoff ): bool {
					$at = strtotime( (string) $event['occurred_at'] );
					return false === $at || $at >= $cutoff;
				}
			)
		);
		if ( count( $events ) > self::MAX ) {
			$events = array_slice( $events, -self::MAX );
		}

		update_option( self::OPTION, $events, false );
	}
}
