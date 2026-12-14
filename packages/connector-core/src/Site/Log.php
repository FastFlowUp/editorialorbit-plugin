<?php
/**
 * The site's own record of connector events.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Site;

defined( 'ABSPATH' ) || exit;

/**
 * The Connector has no tables (EO-HUB-007), so its log is the newest 200 entries in the option
 * `eorb_hub_log` (not autoloaded): `{at, action, user_id, meta}`. Every entry also fires
 * `eorb_hub_logged` so a full-plugin site can copy it into its Activity log. Actions:
 * `hub.paired`, `hub.revoked`, `hub.settings_changed`, `hub.publication_created`,
 * `hub.publication_updated`, `hub.publication_unpublished`, `hub.publication_trashed`,
 * `hub.drift_resolved`, `hub.request_refused`, `hub.webhook_failed`, `hub.preview_deleted`.
 */
final class Log {

	public const OPTION = 'eorb_hub_log';

	public const MAX = 200;

	/**
	 * Record an entry.
	 *
	 * @param string               $action Action key.
	 * @param array<string, mixed> $meta   Details (no secrets).
	 */
	public function record( string $action, array $meta = array() ): void {
		$entries   = $this->entries();
		$entries[] = array(
			'at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'action'  => $action,
			'user_id' => get_current_user_id(),
			'meta'    => $meta,
		);

		if ( count( $entries ) > self::MAX ) {
			$entries = array_slice( $entries, -self::MAX );
		}

		update_option( self::OPTION, $entries, false );

		/**
		 * Fires after the connector logs something on this site.
		 *
		 * @param string               $action Action key.
		 * @param array<string, mixed> $meta   Details.
		 */
		do_action( 'eorb_hub_logged', $action, $meta );
	}

	/**
	 * Entries, oldest first.
	 *
	 * @return list<array{at: string, action: string, user_id: int, meta: array<string, mixed>}>
	 */
	public function entries(): array {
		$entries = get_option( self::OPTION, array() );
		if ( ! is_array( $entries ) ) {
			return array();
		}

		$out = array();
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['action'] ?? null ) ) {
				$out[] = array(
					'at'      => is_string( $entry['at'] ?? null ) ? $entry['at'] : '',
					'action'  => $entry['action'],
					'user_id' => is_int( $entry['user_id'] ?? null ) ? $entry['user_id'] : 0,
					'meta'    => is_array( $entry['meta'] ?? null ) ? $entry['meta'] : array(),
				);
			}
		}

		return $out;
	}

	/**
	 * Entries with one action, newest first.
	 *
	 * @param string $action Action key.
	 * @return list<array{at: string, action: string, user_id: int, meta: array<string, mixed>}>
	 */
	public function find( string $action ): array {
		return array_values( array_reverse( array_filter( $this->entries(), static fn( array $entry ): bool => $action === $entry['action'] ) ) );
	}
}
