<?php
/**
 * Pairing on the site side (connector-protocol.md §3, EO-HUB-001).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Pairing;

use Closure;
use EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Crypto\SecretBox;
use EditorialOrbit\ConnectorCore\Host;
use EditorialOrbit\ConnectorCore\Http\Endpoint;
use EditorialOrbit\ConnectorCore\Http\SignedClient;
use EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\ConnectorCore\Receive\FieldMapper;
use EditorialOrbit\ConnectorCore\Schema\Schemas;
use EditorialOrbit\ConnectorCore\Site\Log;
use EditorialOrbit\ConnectorCore\Site\Settings;
use EditorialOrbit\ConnectorCore\Version;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Pair: check the code (signature, version, expiry, not spent here), check the acts-as user
 * (`edit_others_posts` and `publish_posts`, plus `eorb_publish` on a full-plugin site), make a
 * new Ed25519 key pair and a new `site_uuid`, send the signed `pair/complete` to the main site,
 * verify its signed answer, then store the pairing (secret key encrypted) and log `hub.paired`.
 * Nothing is stored unless every step passes. A code from the main site this site is already
 * paired with re-pairs in place with new keys; a code from another main site doesn't pair: it
 * waits in `pending_switch` for this site's admin (MainSiteSwitch, SCR-HUB-08, EO-HUB-020).
 *
 * Revoke: a signed `revoke` to the main site (best effort, 5 s), then the pairing is deleted.
 */
final class Pairing {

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
	 * Host.
	 *
	 * @var Host
	 */
	private Host $host;

	/**
	 * Current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Switch and move approvals.
	 *
	 * @var MainSiteSwitch|null
	 */
	private ?MainSiteSwitch $switches = null;

	/**
	 * Build the service.
	 *
	 * @param Settings     $settings Settings.
	 * @param Log          $log      Log.
	 * @param Host         $host     Host.
	 * @param Closure|null $clock    Returns Unix time.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( Settings $settings, Log $log, Host $host, ?Closure $clock = null ) {
		$this->settings = $settings;
		$this->log      = $log;
		$this->host     = $host;
		$this->clock    = $clock ?? static fn(): int => time();
	}

	/**
	 * Switch and move approvals (EO-HUB-020).
	 */
	public function switches(): MainSiteSwitch {
		if ( null === $this->switches ) {
			$this->switches = new MainSiteSwitch( $this->settings, $this->log, $this->clock );
		}

		return $this->switches;
	}

	/**
	 * Finish a switch the site admin approved: pair with the new main site (nothing changes if
	 * that fails), then tell the old one (best effort, with the old keys) and unlink its posts.
	 *
	 * @param string $code            The held code.
	 * @param int    $acts_as_user_id Acts-as user.
	 * @return array<string, mixed>|WP_Error
	 */
	public function pair_switching( string $code, int $acts_as_user_id ): array|WP_Error {
		$old      = $this->settings->pairing();
		$old_keys = $this->settings->hub_keys();
		$old_pk   = $this->settings->master_public_key();

		$result = $this->pair( $code, $acts_as_user_id, true );
		if ( is_wp_error( $result ) || null === $old ) {
			return $result;
		}

		$notified = false;
		if ( null !== $old_keys && null !== $old_pk && is_string( $old['master_api'] ?? null ) ) {
			$reply    = ( new SignedClient( $old_keys, $this->clock ) )->send(
				'POST',
				$old['master_api'],
				Endpoint::MASTER_REVOKE,
				array( 'reason' => 'switched' ),
				$old_pk,
				Identity::headers( (string) ( $old['site_uuid'] ?? '' ), home_url( '/' ) ),
				array(),
				5
			);
			$notified = ! is_wp_error( $reply ) && $reply->ok();
		}
		$unlinked = $this->switches()->unlink_posts( (string) ( $old['master_id'] ?? '' ) );

		$this->log->record(
			'hub.master_switched',
			array(
				'from'            => $old['master_url'] ?? null,
				'to'              => $result['master']['url'] ?? null,
				'master_notified' => $notified,
				'posts_unlinked'  => $unlinked,
			)
		);

		return $result + array(
			'old_master_notified' => $notified,
			'old_master'          => Identity::normalise( (string) ( $old['master_url'] ?? '' ) ),
		);
	}

	/**
	 * Read a code for the confirm screen without spending it.
	 *
	 * @param string $code Pairing code.
	 * @return array{master_id: string, master_name: string, master_url: string, expires_at: string}|WP_Error
	 */
	public function inspect( string $code ): array|WP_Error {
		$parsed = $this->checked( $code );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		return array(
			'master_id'   => $parsed['master_id'],
			'master_name' => $parsed['master_name'],
			'master_url'  => $parsed['master_url'],
			'expires_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $parsed['exp'] ),
		);
	}

	/**
	 * Pair with the main site that issued a code.
	 *
	 * @param string $code            Pairing code.
	 * @param int    $acts_as_user_id User the main site's requests run as.
	 * @param bool   $switching       The site admin approved a switch (pair_switching()).
	 * @return array<string, mixed>|WP_Error `{paired: true, repaired, master}`, or `{paired: false, switch_pending: true, new}` for a code from another main site.
	 */
	public function pair( string $code, int $acts_as_user_id, bool $switching = false ): array|WP_Error {
		$parsed = $this->checked( $code );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$user = $this->acts_as_error( $acts_as_user_id );
		if ( is_wp_error( $user ) ) {
			return $user;
		}

		$current  = $this->settings->pairing();
		$repaired = null !== $current;
		$known_pk = $this->settings->master_public_key();
		if ( null !== $current && ( $current['master_id'] ?? null ) === $parsed['master_id'] && null !== $known_pk && ! hash_equals( $known_pk, $parsed['master_pk'] ) ) {
			// Anyone can sign a code with their own key and copy the paired main site's ID, name
			// and address into it: a re-pair must come from the key we already trust (R701).
			return new WP_Error(
				'eorb_pairing_key_mismatch',
				sprintf(
					/* translators: %s: main site address. */
					__( "This code says it comes from %s, but it isn't signed with that main site's security key. Nothing changed. Ask for a new code on the main site, or disconnect first if the main site was set up again.", 'editorialorbit' ),
					self::host_of( $parsed['master_url'] )
				),
				array( 'status' => 409 )
			);
		}
		if ( null !== $current && ( $current['master_id'] ?? null ) !== $parsed['master_id'] ) {
			if ( ! $switching ) {
				// One main site at a time: the admin decides on the switch screen (EO-HUB-020).
				return $this->switches()->hold( $parsed, $code, $user->ID );
			}
			$repaired = false;
		}

		if ( null === SecretBox::from_wordpress() ) {
			return new WP_Error( 'eorb_weak_salts', __( 'Set unique WordPress salts or EORB_ENCRYPTION_KEY first.', 'editorialorbit' ), array( 'status' => 400 ) );
		}

		$keys      = KeyPair::generate();
		$site_uuid = wp_generate_uuid4();
		$body      = array(
			'nonce'                  => $parsed['nonce'],
			'hub_url'                => home_url( '/' ),
			'hub_api'                => rest_url(),
			'hub_pk'                 => Base64Url::encode( $keys->public_key ),
			'hub_name'               => mb_substr( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ), 0, 200 ),
			'hub_icon_url'           => get_site_icon_url( 64 ) ? get_site_icon_url( 64 ) : null,
			'site_uuid'              => $site_uuid,
			'acts_as'                => array(
				'id'   => $user->ID,
				'name' => $user->display_name,
			),
			'connector_version'      => $this->host->plugin_version,
			'connector_core_version' => Version::VERSION,
			'plugin'                 => $this->host->plugin,
			'seo_plugin'             => FieldMapper::detect_seo_plugin(),
			'locale'                 => get_locale(),
			'protocol'               => Version::PROTOCOL_MAX,
		);

		$reply = ( new SignedClient( $keys, $this->clock ) )->send(
			'POST',
			$parsed['api'],
			Endpoint::MASTER_PAIR_COMPLETE,
			$body,
			$parsed['master_pk'],
			Identity::headers( $site_uuid, home_url( '/' ) )
		);

		if ( is_wp_error( $reply ) ) {
			return new WP_Error(
				'eorb_master_unreachable',
				sprintf(
					/* translators: %s: main site address. */
					__( "Couldn't reach %s. Nothing changed.", 'editorialorbit' ),
					self::host_of( $parsed['master_url'] )
				),
				array( 'status' => 502 )
			);
		}

		if ( ! $reply->ok() ) {
			$code_name = $reply->error_code();
			if ( in_array( $code_name, array( 'eorb_pairing_expired', 'eorb_pairing_used', 'eorb_pairing_invalid' ), true ) ) {
				$this->settings->remember_code( PairingCode::nonce_hash( $parsed['nonce'] ) );
				return self::code_error( (string) $code_name );
			}

			return new WP_Error( 'eorb_pairing_refused', __( 'The main site refused the pairing. Ask for a new code.', 'editorialorbit' ), array( 'status' => 502 ) );
		}

		$data = $reply->data;
		if ( ! $reply->verified || ! is_array( $data ) || array() !== Schemas::validate( 'pair-complete-response', $data )
			|| KeyPair::key_id( $parsed['master_pk'] ) !== $data['master_key_id']
			|| $data['accepted_protocol'] < Version::PROTOCOL_MIN || $data['accepted_protocol'] > Version::PROTOCOL_MAX ) {
			return new WP_Error( 'eorb_pairing_refused', __( "The main site's answer couldn't be verified. Nothing changed.", 'editorialorbit' ), array( 'status' => 502 ) );
		}

		$now = ( $this->clock )();
		$this->settings->remember_code( PairingCode::nonce_hash( $parsed['nonce'] ) );
		$saved = $this->settings->save_pairing(
			array(
				'master_id'          => $parsed['master_id'],
				'master_url'         => $parsed['master_url'],
				'master_name'        => $parsed['master_name'],
				'master_api'         => $parsed['api'],
				'master_key_id'      => $data['master_key_id'],
				'master_public_key'  => Base64Url::encode( $parsed['master_pk'] ),
				'hub_id'             => $data['hub_id'],
				'site_uuid'          => $site_uuid,
				'acts_as_user_id'    => $user->ID,
				'paired_at'          => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
				'protocol_version'   => (int) $data['accepted_protocol'],
				'min_connector_core' => is_string( $data['min_connector_core'] ?? null ) ? $data['min_connector_core'] : null,
				'last_contact_at'    => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			),
			$keys
		);
		if ( ! $saved ) {
			return new WP_Error( 'eorb_weak_salts', __( 'Set unique WordPress salts or EORB_ENCRYPTION_KEY first.', 'editorialorbit' ), array( 'status' => 400 ) );
		}

		$this->log->record(
			'hub.paired',
			array(
				'master_id'  => $parsed['master_id'],
				'master_url' => $parsed['master_url'],
				'acts_as'    => $user->ID,
				'repaired'   => $repaired,
			)
		);

		$summary = $this->master_summary();

		/**
		 * Fires after this site paired (or re-paired) with a main site.
		 *
		 * @param array<string, mixed> $master Main site summary.
		 */
		do_action( 'eorb_hub_paired', $summary );

		return array(
			'paired'   => true,
			'repaired' => $repaired,
			'master'   => $summary,
		);
	}

	/**
	 * Revoke from this site: tell the main site (best effort), then forget the pairing.
	 *
	 * @param string $reason Why (`site_admin`, `uninstall`).
	 * @return array{revoked: true, master_notified: bool}|WP_Error
	 */
	public function revoke( string $reason = 'site_admin' ): array|WP_Error {
		$pairing = $this->settings->pairing();
		if ( null === $pairing ) {
			return new WP_Error( 'eorb_not_paired', __( "This site isn't paired.", 'editorialorbit' ), array( 'status' => 404 ) );
		}

		$notified = false;
		$keys     = $this->settings->hub_keys();
		$master   = $this->settings->master_public_key();
		if ( null !== $keys && null !== $master && is_string( $pairing['master_api'] ?? null ) ) {
			$reply    = ( new SignedClient( $keys, $this->clock ) )->send(
				'POST',
				$pairing['master_api'],
				Endpoint::MASTER_REVOKE,
				array( 'reason' => $reason ),
				$master,
				Identity::headers( (string) ( $pairing['site_uuid'] ?? '' ), home_url( '/' ) ),
				array(),
				5
			);
			$notified = ! is_wp_error( $reply ) && $reply->ok();
		}

		$this->forget( 'site', $reason, $notified );

		return array(
			'revoked'         => true,
			'master_notified' => $notified,
		);
	}

	/**
	 * The main site revoked (signed `POST /connector/revoke`).
	 *
	 * @param string $reason Reason the main site gave.
	 */
	public function revoked_by_master( string $reason ): void {
		$this->forget( 'master', $reason, true );
	}

	/**
	 * Change pairing preferences: acts-as user, sharing author emails.
	 *
	 * @param array<string, mixed> $changes `acts_as_user_id?: int`, `share_author_emails?: bool`.
	 * @return array<string, mixed>|WP_Error The new summary.
	 */
	public function update( array $changes ): array|WP_Error {
		$logged = array();
		if ( array_key_exists( 'acts_as_user_id', $changes ) ) {
			if ( null === $this->settings->pairing() ) {
				return new WP_Error( 'eorb_not_paired', __( "This site isn't paired.", 'editorialorbit' ), array( 'status' => 404 ) );
			}
			$user = $this->acts_as_error( (int) $changes['acts_as_user_id'] );
			if ( is_wp_error( $user ) ) {
				return $user;
			}
			$this->settings->update_pairing( array( 'acts_as_user_id' => $user->ID ) );
			$logged['acts_as'] = $user->ID;
		}
		if ( array_key_exists( 'share_author_emails', $changes ) ) {
			$this->settings->set( 'share_author_emails', true === $changes['share_author_emails'] );
			$logged['share_author_emails'] = true === $changes['share_author_emails'];
		}
		if ( array_key_exists( 'accept_staging_master', $changes ) ) {
			// "Accept content from a staging main site" (EO-HUB-019); the change is logged (TC-HUB-019g).
			$this->settings->set( 'accept_staging_master', true === $changes['accept_staging_master'] );
			$logged['accept_staging_master'] = true === $changes['accept_staging_master'];
		}
		if ( array() !== $logged ) {
			$this->log->record( 'hub.settings_changed', $logged );
		}

		return $this->master_summary();
	}

	/**
	 * Summary of the main site for screens and `GET /pairing`.
	 *
	 * @return array<string, mixed>
	 */
	public function master_summary(): array {
		$pairing = $this->settings->pairing();
		if ( null === $pairing ) {
			return array();
		}

		$user_id = is_int( $pairing['acts_as_user_id'] ?? null ) ? $pairing['acts_as_user_id'] : 0;
		$user    = get_userdata( $user_id );

		return array(
			'name'         => (string) ( $pairing['master_name'] ?? '' ),
			'url'          => (string) ( $pairing['master_url'] ?? '' ),
			'paired_at'    => (string) ( $pairing['paired_at'] ?? '' ),
			'acts_as_user' => array(
				'id'   => $user_id,
				'name' => $user instanceof WP_User ? $user->display_name : '',
			),
		);
	}

	/**
	 * Users who may be chosen as acts-as (for the screen's select).
	 *
	 * @return list<array{id: int, name: string}>
	 */
	public function eligible_users(): array {
		$ids = get_users(
			array(
				'capability' => 'edit_others_posts',
				'number'     => 200,
				'orderby'    => 'display_name',
				'fields'     => 'ID',
			)
		);

		$out = array();
		foreach ( $ids as $id ) {
			$user = get_userdata( (int) $id );
			if ( $user instanceof WP_User && null === $this->acts_as_error_message( $user->ID ) ) {
				$out[] = array(
					'id'   => $user->ID,
					'name' => $user->display_name,
				);
			}
		}

		return $out;
	}

	/**
	 * The acts-as user, or a field error.
	 *
	 * @param int $user_id User ID.
	 */
	private function acts_as_error( int $user_id ): WP_User|WP_Error {
		$message = $this->acts_as_error_message( $user_id );
		if ( null !== $message ) {
			return new WP_Error(
				'eorb_acts_as_invalid',
				$message,
				array(
					'status' => 400,
					'params' => array( 'acts_as_user_id' => $message ),
				)
			);
		}

		$user = get_userdata( $user_id );

		return $user instanceof WP_User ? $user : new WP_Error( 'eorb_acts_as_invalid', '', array( 'status' => 400 ) );
	}

	/**
	 * Why a user can't be the acts-as user, or null.
	 *
	 * @param int $user_id User ID.
	 */
	private function acts_as_error_message( int $user_id ): ?string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof WP_User ) {
			return __( 'Choose who posts from the main site are created as.', 'editorialorbit' );
		}

		$needed = array( 'edit_others_posts', 'publish_posts' );
		if ( Host::PRO === $this->host->plugin ) {
			$needed[] = 'eorb_publish';
		}
		foreach ( $needed as $capability ) {
			if ( ! user_can( $user, $capability ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- eorb_publish is the full plugin's capability.
				return __( "This person can't edit and publish other people's posts. Choose an Editor or an Administrator.", 'editorialorbit' );
			}
		}

		return null;
	}

	/**
	 * Parse a code and refuse invalid, newer-version, expired or spent ones.
	 *
	 * @param string $code Code.
	 * @return array{v: int, master_id: string, master_url: string, master_name: string, master_pk: string, api: string, nonce: string, exp: int}|WP_Error
	 */
	private function checked( string $code ): array|WP_Error {
		$parsed = PairingCode::parse( $code );
		if ( 'version' === $parsed ) {
			return new WP_Error( 'eorb_pairing_invalid', __( 'This code comes from a newer EditorialOrbit. Update EditorialOrbit Connector and try again.', 'editorialorbit' ), array( 'status' => 400 ) );
		}
		if ( ! is_array( $parsed ) ) {
			return self::code_error( 'eorb_pairing_invalid' );
		}
		if ( $this->settings->code_used( PairingCode::nonce_hash( $parsed['nonce'] ) ) ) {
			return self::code_error( 'eorb_pairing_used' );
		}
		if ( PairingCode::is_expired( $parsed, ( $this->clock )() ) ) {
			return self::code_error( 'eorb_pairing_expired' );
		}
		// The code names the main site, and pair/complete goes to its `api`: both must be the
		// same host and port, so a code can't show one site's name and send this site's new
		// key to another (R701).
		if ( self::host_key( $parsed['api'] ) !== self::host_key( $parsed['master_url'] ) ) {
			return self::code_error( 'eorb_pairing_invalid' );
		}

		return $parsed;
	}

	/**
	 * A code error.
	 *
	 * @param string $code `eorb_pairing_expired`, `eorb_pairing_used` or `eorb_pairing_invalid`.
	 */
	private static function code_error( string $code ): WP_Error {
		$messages = array(
			'eorb_pairing_expired' => __( 'This code has expired. Ask for a new one on the main site.', 'editorialorbit' ),
			'eorb_pairing_used'    => __( 'This code was already used. Ask for a new one on the main site.', 'editorialorbit' ),
			'eorb_pairing_invalid' => __( "This pairing code isn't valid. Copy it again from the main site.", 'editorialorbit' ),
		);

		return new WP_Error( $code, $messages[ $code ] ?? $messages['eorb_pairing_invalid'], array( 'status' => 400 ) );
	}

	/**
	 * Forget the pairing and log it.
	 *
	 * @param string $by       `site` or `master`.
	 * @param string $reason   Reason.
	 * @param bool   $notified Whether the other side knows.
	 */
	private function forget( string $by, string $reason, bool $notified ): void {
		$pairing = $this->settings->pairing();
		$this->settings->delete_pairing();
		wp_clear_scheduled_hook( 'eorb_preview_sweep' );

		$this->log->record(
			'hub.revoked',
			array(
				'by'              => $by,
				'reason'          => mb_substr( $reason, 0, 200 ),
				'master_id'       => is_array( $pairing ) ? ( $pairing['master_id'] ?? null ) : null,
				'master_notified' => $notified,
			)
		);

		/**
		 * Fires after the pairing was deleted on this site.
		 *
		 * @param string $by `site` or `master`.
		 */
		do_action( 'eorb_hub_revoked', $by );
	}

	/**
	 * Host and port of an address (`lumen.com:443`), lower case.
	 *
	 * @param string $url Address.
	 */
	private static function host_key( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		$port   = (int) ( $parts['port'] ?? ( 'http' === $scheme ? 80 : 443 ) );

		return strtolower( (string) $parts['host'] ) . ':' . $port;
	}

	/**
	 * The host of an address, for messages.
	 *
	 * @param string $url Address.
	 */
	private static function host_of( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		return is_string( $host ) ? $host : $url;
	}
}
