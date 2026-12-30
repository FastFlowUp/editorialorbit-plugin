<?php
/**
 * The main site's MasterClient, built on first use (M2-T34).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites;

use EditorialOrbit\Core\Media\AddressGuard;
use EditorialOrbit\Support\RemoteData;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Http\Reply;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Master\MasterClient;
use RuntimeException;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Sends signed requests to a site and sorts every answer into one of a few outcomes, so pushes,
 * previews, health checks and structure syncs report problems the same way
 * (connector-protocol.md §11):
 *
 * - `ok`: a signed 2xx.
 * - `unreachable`: no answer, a timeout or a 5xx → `site_unreachable`.
 * - `unpaired`: `401 eorb_connector_unpaired` → `site_unpaired`.
 * - `url_changed`: the clone rule → `site_url_changed`.
 * - `safe_mode`: `423 eorb_safe_mode` → `site_in_safe_mode`.
 * - `rejected`: any other 4xx (the body's code is kept).
 *
 * @phpstan-type Outcome array{kind: string, status: int, code: string, message: string, data: mixed}
 */
class SitesClient {

	/**
	 * The client.
	 *
	 * @var MasterClient|null
	 */
	private ?MasterClient $client = null;

	/**
	 * Build the factory.
	 *
	 * @param SitesSettings $settings Settings.
	 * @param \Closure|null $identity Returns `{environment, install_id}` of this site (R59).
	 * @phpstan-param (\Closure(): array{environment: string, install_id: string|null})|null $identity
	 */
	public function __construct( private SitesSettings $settings, private ?\Closure $identity = null ) {
	}

	/**
	 * The MasterClient.
	 *
	 * @throws RuntimeException `eorb_weak_salts`.
	 */
	public function client(): MasterClient {
		if ( null === $this->client ) {
			$this->client = new MasterClient( $this->settings->master_keys(), $this->settings->min_connector_core() );
		}
		if ( null === $this->identity ) {
			return $this->client;
		}

		// Read for every request: the environment can change during a request (a copy, a move).
		$identity = ( $this->identity )();

		return $this->client->with_identity( $identity['environment'], $identity['install_id'] );
	}

	/**
	 * Run a request on a site and sort the answer.
	 *
	 * @param Site     $site Site.
	 * @param callable $call The request.
	 * @phpstan-param callable(MasterClient, array{api: string, public_key: string, url: string, site_uuid: string|null, features: list<string>|null}): mixed $call
	 * @return Outcome
	 */
	public function call( Site $site, callable $call ): array {
		$ref = $site->ref();
		if ( null === $ref || ! $site->is_connected() ) {
			return self::outcome( 'unpaired', 401, 'eorb_connector_unpaired', __( 'This site isn’t connected.', 'editorialorbit' ), null );
		}
		$refused = self::address_refused( $site );
		if ( null !== $refused ) {
			return self::outcome( 'rejected', 403, 'eorb_site_address_blocked', $refused, null );
		}

		try {
			$reply = $call( $this->client(), $ref );
		} catch ( RuntimeException $error ) {
			return self::outcome( 'rejected', 400, 'eorb_weak_salts', __( 'Set unique WordPress salts or EORB_ENCRYPTION_KEY first.', 'editorialorbit' ), null );
		}

		return self::sort( $reply );
	}

	/**
	 * Sort an answer.
	 *
	 * @param mixed $reply Reply or WP_Error.
	 * @return Outcome
	 */
	public static function sort( $reply ): array {
		if ( $reply instanceof WP_Error ) {
			$code   = (string) $reply->get_error_code();
			$data   = $reply->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 502;
			if ( 'eorb_site_url_changed' === $code ) {
				return self::outcome( 'url_changed', 401, $code, __( 'This site’s address changed; connect it again.', 'editorialorbit' ), null );
			}
			if ( 'eorb_connector_bad_response' === $code ) {
				return self::outcome( 'rejected', 502, $code, __( 'The site’s answer wasn’t signed by the connected site.', 'editorialorbit' ), null );
			}

			return self::outcome( 'unreachable', $status, 'eorb_site_unreachable', $reply->get_error_message(), null );
		}

		if ( ! $reply instanceof Reply ) {
			return self::outcome( 'unreachable', 502, 'eorb_site_unreachable', __( 'The site didn’t answer.', 'editorialorbit' ), null );
		}

		$code    = RemoteData::text( $reply->error_code() ?? '', 100 );
		$message = is_array( $reply->data ) && is_string( $reply->data['message'] ?? null ) ? RemoteData::text( $reply->data['message'], 1000 ) : '';

		if ( $reply->ok() ) {
			return self::outcome( 'ok', $reply->status, '', '', $reply->data );
		}
		if ( 401 === $reply->status && 'eorb_connector_unpaired' === $code ) {
			return self::outcome( 'unpaired', 401, $code, '' !== $message ? $message : __( 'The site no longer trusts this site.', 'editorialorbit' ), $reply->data );
		}
		if ( 401 === $reply->status && 'eorb_site_url_changed' === $code ) {
			return self::outcome( 'url_changed', 401, $code, $message, $reply->data );
		}
		if ( 423 === $reply->status || 'eorb_safe_mode' === $code ) {
			return self::outcome( 'safe_mode', $reply->status, 'eorb_safe_mode', $message, $reply->data );
		}
		if ( $reply->status >= 500 || 0 === $reply->status ) {
			/* translators: %d: HTTP status code. */
			return self::outcome( 'unreachable', $reply->status, 'eorb_site_unreachable', '' !== $message ? $message : sprintf( __( 'The site answered with an error (%d).', 'editorialorbit' ), $reply->status ), $reply->data );
		}

		return self::outcome( 'rejected', $reply->status, '' !== $code ? $code : 'eorb_site_refused', '' !== $message ? $message : __( 'The site refused the request.', 'editorialorbit' ), $reply->data );
	}

	/**
	 * The Integration Health code for an outcome, or null for `ok`.
	 *
	 * @param string $kind     Outcome kind.
	 * @param string $rejected Code to use for `rejected`.
	 */
	public static function error_code( string $kind, string $rejected = 'push_rejected' ): ?string {
		return match ( $kind ) {
			'ok'          => null,
			'unreachable' => 'site_unreachable',
			'unpaired'    => 'site_unpaired',
			'url_changed' => 'site_url_changed',
			'safe_mode'   => 'site_in_safe_mode',
			default       => $rejected,
		};
	}

	/**
	 * Why a site's API address may not be called, or null (R588). A connected site reports its own
	 * address and API address when it pairs, and the signed client lets that host through
	 * WordPress's "external hosts only" check. So the API must be on the site's own host; a
	 * link-local (cloud metadata), unspecified, multicast or broadcast address is never called;
	 * and a private, loopback or shared address only when the site's address says it is one
	 * (`localhost`, an IP, `.local`, `.test`, `.localhost`) or `eorb_sites_internal_address_allowed`
	 * allows it, so a public name can't be pointed at the main site's own network later.
	 *
	 * @param Site $site Site.
	 */
	public static function address_refused( Site $site ): ?string {
		$api = (string) $site->api_url;
		if ( '' === $api || Site::host_key( $api ) !== Site::host_key( $site->url ) ) {
			/* translators: %s: site name. */
			return sprintf( __( '%s gave an address on another host when it connected, so nothing is sent there. Connect it again from the site itself.', 'editorialorbit' ), $site->label() );
		}

		$host    = trim( strtolower( (string) wp_parse_url( $api, PHP_URL_HOST ) ), '[]' );
		$literal = false !== filter_var( $host, FILTER_VALIDATE_IP );
		$ips     = $literal ? array( $host ) : array_filter( (array) gethostbynamel( $host ) );
		$inside  = $literal || Site::is_local_address( $site->url );
		foreach ( $ips as $ip ) {
			if ( self::reserved_ip( (string) $ip ) ) {
				/* translators: %s: site name. */
				return sprintf( __( '%s’s address points to a reserved network address, so nothing is sent there.', 'editorialorbit' ), $site->label() );
			}
			/**
			 * Filters whether a connected site whose name resolves to a private, loopback or shared
			 * address may be called (an intranet site with a DNS name). Default: only when the
			 * address itself is an IP or a local name.
			 *
			 * @param bool   $allowed Allowed.
			 * @param Site   $site    Site.
			 * @param string $ip      The address it resolves to.
			 */
			if ( ! $inside && AddressGuard::is_blocked_ip( (string) $ip ) && ! apply_filters( 'eorb_sites_internal_address_allowed', false, $site, (string) $ip ) ) {
				/* translators: %s: site name. */
				return sprintf( __( '%s’s address now points into this site’s own network, so nothing is sent there.', 'editorialorbit' ), $site->label() );
			}
		}

		return null;
	}

	/**
	 * Link-local (incl. 169.254.169.254), unspecified, multicast or broadcast. Private and
	 * loopback addresses stay allowed: a main site may publish to sites on its own network.
	 *
	 * @param string $ip Address.
	 */
	private static function reserved_ip( string $ip ): bool {
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$long = (int) ip2long( $ip );
			foreach ( array( array( '169.254.0.0', 16 ), array( '0.0.0.0', 8 ), array( '224.0.0.0', 4 ), array( '255.255.255.255', 32 ) ) as $range ) {
				$mask = -1 << ( 32 - $range[1] );
				if ( ( $long & $mask ) === ( (int) ip2long( $range[0] ) & $mask ) ) {
					return true;
				}
			}
			return false;
		}
		$packed = inet_pton( $ip );
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return false;
		}
		if ( str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return self::reserved_ip( (string) inet_ntop( substr( $packed, 12 ) ) ); // IPv4-mapped.
		}
		$first  = ord( $packed[0] );
		$second = ord( $packed[1] );

		return str_repeat( "\0", 16 ) === $packed // ::
			|| 0xff === $first // ff00::/8 multicast.
			|| ( 0xfe === $first && 0x80 === ( $second & 0xc0 ) ) // fe80::/10 link-local.
			|| inet_pton( 'fd00:ec2::254' ) === $packed; // AWS metadata over IPv6.
	}

	/**
	 * Build an outcome.
	 *
	 * @param string $kind    Kind.
	 * @param int    $status  HTTP status.
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param mixed  $data    Body.
	 * @return Outcome
	 */
	private static function outcome( string $kind, int $status, string $code, string $message, $data ): array {
		return array(
			'kind'    => $kind,
			'status'  => $status,
			'code'    => $code,
			'message' => $message,
			'data'    => $data,
		);
	}
}
