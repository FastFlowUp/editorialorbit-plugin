<?php
/**
 * One main site per connected site; switching, or accepting a moved main site, needs this
 * site's admin (EO-HUB-020, R59b, SCR-HUB-08, instances.md §5).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Pairing;

use Closure;
use EditorialOrbit\ConnectorCore\Crypto\SecretBox;
use EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\ConnectorCore\Receive\PublicationReceiver;
use EditorialOrbit\ConnectorCore\Site\Log;
use EditorialOrbit\ConnectorCore\Site\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * `eorb_settings_sites.pending_switch` holds at most one request:
 *
 * - `{type: switch, code_hash, code_box, acts_as_user_id, master_id, master_url, master_name,
 *   master_environment, received_at}`: a pairing code from another main site. The code is kept
 *   encrypted (never in plain text) so **Switch** can finish the pairing later.
 * - `{type: moved, master_id, old_url, new_url, install_id, environment, received_at}`: the
 *   current main site's signed `POST /connector/master-moved`. Until approved, its writes get
 *   `409 eorb_master_move_pending` (reads still answer).
 *
 * Decisions (`POST /pairing/switch`): `keep` spends the code and logs `hub.switch_refused`;
 * `switch` pairs with the new main site first (nothing changes if it can't be reached), then
 * tells the old one (best effort) and unlinks its posts (`_eorb_hub_origin.previous`), logging
 * `hub.master_switched`; `approve_move` takes the new address and logs `hub.master_moved`;
 * `not_now` leaves it pending. Nothing expires.
 */
final class MainSiteSwitch {

	public const SETTING = 'pending_switch';

	public const TYPE_SWITCH = 'switch';
	public const TYPE_MOVED  = 'moved';

	public const DECISIONS = array( 'switch', 'keep', 'approve_move', 'not_now' );

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Log.
	 *
	 * @var Log
	 */
	private Log $log;

	/**
	 * Current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Build the switch.
	 *
	 * @param Settings     $settings Settings.
	 * @param Log          $log      Log.
	 * @param Closure|null $clock    Returns Unix time.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( Settings $settings, Log $log, ?Closure $clock = null ) {
		$this->settings = $settings;
		$this->log      = $log;
		$this->clock    = $clock ?? static fn(): int => time();
	}

	/**
	 * The pending request, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public function pending(): ?array {
		$pending = $this->settings->get( self::SETTING );

		return is_array( $pending ) && in_array( $pending['type'] ?? null, array( self::TYPE_SWITCH, self::TYPE_MOVED ), true ) ? $pending : null;
	}

	/**
	 * Whether the main site said it moved and nobody approved it yet.
	 */
	public function move_pending(): bool {
		return self::TYPE_MOVED === ( $this->pending()['type'] ?? null );
	}

	/**
	 * Keep a code from another main site for the admin's decision (Pairing::pair()).
	 *
	 * @param array<string, mixed> $parsed          The checked code.
	 * @param string               $code            The raw code (kept encrypted).
	 * @param int                  $acts_as_user_id Chosen acts-as user.
	 * @return array{paired: false, switch_pending: true, new: array<string, mixed>}|WP_Error
	 */
	public function hold( array $parsed, string $code, int $acts_as_user_id ): array|WP_Error {
		$box = SecretBox::from_wordpress();
		if ( null === $box ) {
			return new WP_Error( 'eorb_weak_salts', __( 'Set unique WordPress salts or EORB_ENCRYPTION_KEY first.', 'editorialorbit' ), array( 'status' => 400 ) );
		}

		$pending = array(
			'type'               => self::TYPE_SWITCH,
			'code_hash'          => PairingCode::nonce_hash( (string) $parsed['nonce'] ),
			'code_box'           => $box->encrypt( $code ),
			'acts_as_user_id'    => $acts_as_user_id,
			'master_id'          => (string) $parsed['master_id'],
			'master_url'         => (string) $parsed['master_url'],
			'master_name'        => (string) $parsed['master_name'],
			'master_environment' => Identity::environment( (string) $parsed['master_url'], 'production', false ),
			'received_at'        => gmdate( 'Y-m-d\TH:i:s\Z', ( $this->clock )() ),
		);
		$this->settings->set( self::SETTING, $pending );

		return array(
			'paired'         => false,
			'switch_pending' => true,
			'new'            => self::public_side( $pending ),
		);
	}

	/**
	 * The current main site says it moved (signed `POST /connector/master-moved`).
	 *
	 * @param array<mixed> $body `{master_id, old_url, new_url, install_id, environment}`.
	 * @return array{pending: true}|WP_Error
	 */
	public function receive_move( array $body ): array|WP_Error {
		$pairing = $this->settings->pairing();
		$valid   = null !== $pairing
			&& is_string( $body['master_id'] ?? null ) && ( $pairing['master_id'] ?? null ) === $body['master_id']
			&& is_string( $body['old_url'] ?? null ) && is_string( $body['new_url'] ?? null )
			&& 1 === preg_match( '#^https?://[^/\s]+#i', $body['new_url'] )
			&& Identity::url_changed( $body['old_url'], $body['new_url'] );
		if ( ! $valid ) {
			return new WP_Error( 'eorb_master_move_invalid', __( 'The move request is not valid.', 'editorialorbit' ), array( 'status' => 400 ) );
		}

		$environment = is_string( $body['environment'] ?? null ) && in_array( $body['environment'], Identity::ENVIRONMENTS, true ) ? $body['environment'] : 'production';
		$this->settings->set(
			self::SETTING,
			array(
				'type'        => self::TYPE_MOVED,
				'master_id'   => $body['master_id'],
				'old_url'     => esc_url_raw( $body['old_url'] ),
				'new_url'     => esc_url_raw( $body['new_url'] ),
				'install_id'  => is_string( $body['install_id'] ?? null ) ? sanitize_text_field( $body['install_id'] ) : '',
				'environment' => $environment,
				'received_at' => gmdate( 'Y-m-d\TH:i:s\Z', ( $this->clock )() ),
			)
		);
		$this->settings->set( 'master_moved_approved_at', null );
		$this->log->record(
			'hub.master_move_requested',
			array(
				'old_url' => $body['old_url'],
				'new_url' => $body['new_url'],
			)
		);

		return array( 'pending' => true );
	}

	/**
	 * `GET /connector/master-moved/status`.
	 *
	 * @return array{pending: bool, approved_at?: string}
	 */
	public function move_status(): array {
		$approved = $this->settings->get( 'master_moved_approved_at' );
		$status   = array( 'pending' => $this->move_pending() );
		if ( ! $status['pending'] && is_string( $approved ) ) {
			$status['approved_at'] = $approved;
		}

		return $status;
	}

	/**
	 * `GET /pairing/switch`: the two sides for SCR-HUB-08.
	 *
	 * @return array{pending: array<string, mixed>|null}
	 */
	public function view(): array {
		$pending = $this->pending();
		$pairing = $this->settings->pairing();
		if ( null === $pending || null === $pairing ) {
			return array( 'pending' => null );
		}

		return array(
			'pending' => array(
				'type'        => $pending['type'],
				'received_at' => $pending['received_at'] ?? null,
				'current'     => array(
					'name'  => (string) ( $pairing['master_name'] ?? '' ),
					'url'   => (string) ( $pairing['master_url'] ?? '' ),
					'since' => $pairing['paired_at'] ?? null,
					'posts' => $this->posts_from( (string) ( $pairing['master_id'] ?? '' ) ),
				),
				'new'         => self::public_side( $pending ),
			),
		);
	}

	/**
	 * Apply a decision. `switch` runs through `$pair`, which pairs with the code (switching).
	 *
	 * @param string   $decision `switch`, `keep`, `approve_move` or `not_now`.
	 * @param callable $pair     `fn( string $code, int $acts_as ): array|WP_Error` (Pairing::pair_switching()).
	 * @return array<string, mixed>|WP_Error
	 */
	public function decide( string $decision, callable $pair ): array|WP_Error {
		$pending = $this->pending();
		if ( null === $pending ) {
			return new WP_Error( 'eorb_nothing_pending', __( 'There is nothing to decide.', 'editorialorbit' ), array( 'status' => 404 ) );
		}
		$pairing = $this->settings->pairing();
		$current = Identity::normalise( (string) ( $pairing['master_url'] ?? '' ) );

		if ( 'not_now' === $decision ) {
			return array( 'pending' => true );
		}

		if ( self::TYPE_MOVED === $pending['type'] ) {
			if ( 'approve_move' !== $decision && 'keep' !== $decision ) {
				return self::wrong_decision();
			}
			if ( 'keep' === $decision ) {
				$this->clear();
				$this->log->record( 'hub.switch_refused', array( 'type' => self::TYPE_MOVED ) );
				return array( 'pending' => false );
			}
			$this->settings->update_pairing( array( 'master_url' => (string) $pending['new_url'] ) );
			$this->settings->set( 'master_moved_approved_at', gmdate( 'Y-m-d\TH:i:s\Z', ( $this->clock )() ) );
			$this->clear();
			$this->log->record(
				'hub.master_moved',
				array(
					'old_url' => $pending['old_url'],
					'new_url' => $pending['new_url'],
				)
			);
			return array(
				'pending'  => false,
				'approved' => true,
			);
		}

		if ( 'keep' === $decision ) {
			$this->settings->remember_code( (string) $pending['code_hash'] );
			$this->clear();
			$this->log->record(
				'hub.switch_refused',
				array(
					'type'      => self::TYPE_SWITCH,
					'master_id' => $pending['master_id'],
				)
			);
			return array(
				'pending' => false,
				'kept'    => $current,
			);
		}
		if ( 'switch' !== $decision ) {
			return self::wrong_decision();
		}

		$box  = SecretBox::from_wordpress();
		$code = null === $box ? null : $box->decrypt( (string) ( $pending['code_box'] ?? '' ) );
		if ( null === $code ) {
			return new WP_Error( 'eorb_pairing_invalid', __( 'Ask the new main site for a new code.', 'editorialorbit' ), array( 'status' => 400 ) );
		}

		$result = $pair( $code, (int) ( $pending['acts_as_user_id'] ?? 0 ) );
		if ( is_wp_error( $result ) ) {
			if ( 'eorb_master_unreachable' === $result->get_error_code() ) {
				return new WP_Error(
					'eorb_master_unreachable',
					sprintf(
						/* translators: 1: new main site, 2: current main site. */
						__( "Couldn't reach %1\$s. Nothing changed. You're still connected to %2\$s.", 'editorialorbit' ),
						Identity::normalise( (string) $pending['master_url'] ),
						$current
					),
					array( 'status' => 502 )
				);
			}
			return $result;
		}

		$this->clear();

		return $result;
	}

	/**
	 * Posts that came from a main site (one meta query).
	 *
	 * @param string $master_id Main site ID.
	 */
	public function posts_from( string $master_id ): int {
		if ( '' === $master_id ) {
			return 0;
		}

		$query = new \WP_Query(
			array(
				'post_type'              => 'any',
				'post_status'            => 'any',
				'fields'                 => 'ids',
				'posts_per_page'         => 1,
				'no_found_rows'          => false,
				'update_post_meta_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one count on the switch screen.
					array(
						'key'     => PublicationReceiver::META_ORIGIN,
						'value'   => '{"master_id":"' . $master_id . '"', // Linked posts only; an unlinked origin starts with "previous".
						'compare' => 'LIKE',
					),
				),
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Unlink the old main site's posts: their origin moves to `previous`, and the remote ID
	 * goes, so only the content stays (EO-HUB-020).
	 *
	 * @param string $master_id The old main site.
	 * @return int Posts unlinked.
	 */
	public function unlink_posts( string $master_id ): int {
		$count = 0;
		$found = 0;
		do {
			$ids = get_posts(
				array(
					'post_type'      => 'any',
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => 100,
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- once, on a switch.
						array(
							'key'     => PublicationReceiver::META_ORIGIN,
							'value'   => '{"master_id":"' . $master_id . '"', // Linked posts only; an unlinked origin starts with "previous".
							'compare' => 'LIKE',
						),
					),
				)
			);
			foreach ( $ids as $post_id ) {
				$origin = json_decode( (string) get_post_meta( (int) $post_id, PublicationReceiver::META_ORIGIN, true ), true );
				update_post_meta( (int) $post_id, PublicationReceiver::META_ORIGIN, wp_slash( (string) wp_json_encode( array( 'previous' => $origin ), JSON_UNESCAPED_SLASHES ) ) );
				delete_post_meta( (int) $post_id, PublicationReceiver::META_REMOTE_ID );
				++$count;
			}
			$found = count( $ids );
		} while ( 100 === $found );

		return $count;
	}

	/**
	 * Forget the pending request.
	 */
	public function clear(): void {
		$this->settings->set( self::SETTING, null );
	}

	/**
	 * The new side as the screen shows it (no code material).
	 *
	 * @param array<string, mixed> $pending Pending request.
	 * @return array<string, mixed>
	 */
	private static function public_side( array $pending ): array {
		if ( self::TYPE_MOVED === $pending['type'] ) {
			return array(
				'url'         => (string) $pending['new_url'],
				'old_url'     => (string) $pending['old_url'],
				'environment' => (string) $pending['environment'],
			);
		}

		return array(
			'name'        => (string) $pending['master_name'],
			'url'         => (string) $pending['master_url'],
			'environment' => (string) $pending['master_environment'],
		);
	}

	/**
	 * `400` for a decision that doesn't fit the request.
	 */
	private static function wrong_decision(): WP_Error {
		return new WP_Error( 'rest_invalid_param', __( 'That choice doesn\'t fit this request.', 'editorialorbit' ), array( 'status' => 400 ) );
	}
}
