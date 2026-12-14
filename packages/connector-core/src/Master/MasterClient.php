<?php
/**
 * The main site's signed requests to a paired site (connector-protocol.md §5, §10).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Master;

use Closure;
use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Http\Reply;
use EditorialOrbit\ConnectorCore\Http\SignedClient;
use EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\ConnectorCore\Signing\SignatureError;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Builds on SignedClient with the main site's key pair. Every request carries
 * `X-EO-Min-Connector-Core` (not signed, §4) and is answered by a signed reply from the site's
 * key; an unsigned 2xx is `502 eorb_connector_bad_response`, no answer
 * `502 eorb_connector_unreachable`. The clone rule (§2, EO-HUB-017) runs on every answer: a reply
 * whose `X-EO-Site-UUID` or `X-EO-Site-Url` no longer matches what the main site registered is
 * `401 eorb_site_url_changed` (Identity::clone_error()).
 *
 * A site is described by `{api, public_key (raw 32 bytes), url, site_uuid}`. Remote IDs and task keys
 * go into the route as they are (they only hold `[A-Za-z0-9_.:-]`, §5), so the signed route and
 * the route the site matches are the same string.
 *
 * @phpstan-type SiteRef array{api: string, public_key: string, url: string, site_uuid?: string|null, features?: list<string>|null}
 */
final class MasterClient {

	public const HEALTH       = '/editorialorbit/v1/connector/health';
	public const STRUCTURE    = '/editorialorbit/v1/connector/structure';
	public const PUBLICATIONS = '/editorialorbit/v1/connector/publications/';
	public const PREVIEWS     = '/editorialorbit/v1/connector/previews/';
	public const MEDIA        = '/editorialorbit/v1/connector/media';
	public const EVENTS       = '/editorialorbit/v1/connector/events';
	public const REVOKE       = '/editorialorbit/v1/connector/revoke';
	public const MOVED        = '/editorialorbit/v1/connector/master-moved';
	public const MOVED_STATUS = '/editorialorbit/v1/connector/master-moved/status';

	/**
	 * The signing client.
	 *
	 * @var SignedClient
	 */
	private SignedClient $client;

	/**
	 * Lowest connector-core the main site accepts, sent in every request.
	 *
	 * @var string|null
	 */
	private ?string $min_core;

	/**
	 * Headers added to every request (`X-EO-Environment`, `X-EO-Install-Id`, R59).
	 *
	 * @var array<string, string>
	 */
	private array $extra_headers;

	/**
	 * The main site's environment (`X-EO-Environment`, R59a), or null to send none.
	 *
	 * @var string|null
	 */
	private ?string $environment = null;

	/**
	 * The main site's install ID (`X-EO-Install-Id`).
	 *
	 * @var string|null
	 */
	private ?string $install_id = null;

	/**
	 * Build a client.
	 *
	 * @param KeyPair               $keys          The main site's keys.
	 * @param string|null           $min_core      `min_connector_core`.
	 * @param Closure|null          $clock         Unix time.
	 * @param array<string, string> $extra_headers More headers on every request.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( KeyPair $keys, ?string $min_core = null, ?Closure $clock = null, array $extra_headers = array() ) {
		$this->client        = new SignedClient( $keys, $clock );
		$this->min_core      = $min_core;
		$this->extra_headers = $extra_headers;
	}

	/**
	 * A copy that sends `X-EO-Environment` and `X-EO-Install-Id` (instances.md §5). The
	 * environment is signed only for a site whose health lists the `env` feature (R353).
	 *
	 * @param string      $environment Main site's environment.
	 * @param string|null $install_id  Main site's install ID.
	 */
	public function with_identity( string $environment, ?string $install_id ): self {
		$client              = clone $this;
		$client->environment = $environment;
		$client->install_id  = $install_id;

		return $client;
	}

	/**
	 * A signed request to a site, not sent: the publishing relay forwards it unchanged (R612).
	 *
	 * @param string       $method Method.
	 * @param array        $site   Site.
	 * @param string       $route  Route on the site.
	 * @param array|null   $body   JSON body.
	 * @param array<mixed> $query  Query.
	 * @phpstan-param SiteRef $site
	 * @phpstan-param array<mixed>|null $body
	 * @return array{method: string, path: string, query: array<mixed>, headers: array<string, string>, body: string}
	 */
	public function prepare( string $method, array $site, string $route, ?array $body = null, array $query = array() ): array {
		$headers = $this->extra_headers;
		if ( null !== $this->min_core && '' !== $this->min_core ) {
			$headers[ Headers::MIN_CONNECTOR_CORE ] = $this->min_core;
		}
		$client = $this->client;
		if ( null !== $this->environment && isset( $site['features'] ) ) {
			$client = $client->with_identity( $this->environment, $this->install_id, in_array( 'env', $site['features'], true ) );
		}

		return $client->prepare( $method, $route, $body, $headers, $query );
	}

	/**
	 * Send a signed request to a site and check its answer.
	 *
	 * @param string       $method  Method.
	 * @param array        $site    Site.
	 * @param string       $route   Route on the site.
	 * @param array|null   $body    JSON body.
	 * @param array<mixed> $query   Query.
	 * @param int          $timeout Seconds.
	 * @phpstan-param SiteRef $site
	 * @phpstan-param array<mixed>|null $body
	 */
	public function request( string $method, array $site, string $route, ?array $body = null, array $query = array(), int $timeout = SignedClient::TIMEOUT ): Reply|WP_Error {
		$headers = $this->extra_headers;
		if ( null !== $this->min_core && '' !== $this->min_core ) {
			$headers[ Headers::MIN_CONNECTOR_CORE ] = $this->min_core;
		}

		// The environment header goes only to a site whose features are known: signed for one
		// that lists `env` (connector-core 1.1 verifies it whenever it is present), unsigned for
		// an older one that ignores it (R353, TC-HUB-019h).
		$client = $this->client;
		if ( null !== $this->environment && isset( $site['features'] ) ) {
			$client = $client->with_identity( $this->environment, $this->install_id, in_array( 'env', $site['features'], true ) );
		}

		$reply = $client->send( $method, $site['api'], $route, $body, $site['public_key'], $headers, $query, $timeout );
		if ( $reply instanceof WP_Error ) {
			return $reply;
		}

		if ( $reply->verified ) {
			$clone = self::clone_check( $site, $reply );
			if ( null !== $clone ) {
				return new WP_Error( $clone->code, $clone->message, array( 'status' => $clone->status ) );
			}
		}

		return $reply;
	}

	/**
	 * `GET /connector/health`.
	 *
	 * @param array $site Site.
	 * @phpstan-param SiteRef $site
	 */
	public function health( array $site ): Reply|WP_Error {
		return $this->request( 'GET', $site, self::HEALTH, null, array(), 10 );
	}

	/**
	 * `GET /connector/structure`.
	 *
	 * @param array $site    Site.
	 * @param array $include Parts; all when empty.
	 * @param int   $page    Page.
	 * @phpstan-param SiteRef $site
	 * @phpstan-param list<string> $include
	 */
	public function structure( array $site, array $include = array(), int $page = 1 ): Reply|WP_Error { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.includeFound -- matches the API's include parameter.
		$query = array();
		if ( array() !== $include ) {
			$query['include'] = array_values( $include );
		}
		if ( $page > 1 ) {
			$query['page'] = $page;
		}

		return $this->request( 'GET', $site, self::STRUCTURE, null, $query );
	}

	/**
	 * `PUT /connector/publications/{remote_id}`.
	 *
	 * @param array                $site      Site.
	 * @param string               $remote_id Remote ID.
	 * @param array<string, mixed> $payload   Publication payload.
	 * @phpstan-param SiteRef $site
	 */
	public function put_publication( array $site, string $remote_id, array $payload ): Reply|WP_Error {
		return $this->request( 'PUT', $site, self::PUBLICATIONS . $remote_id, $payload, array(), 60 );
	}

	/**
	 * `DELETE /connector/publications/{remote_id}?mode=`.
	 *
	 * @param array  $site      Site.
	 * @param string $remote_id Remote ID.
	 * @param string $mode      `unpublish` or `trash`.
	 * @phpstan-param SiteRef $site
	 */
	public function delete_publication( array $site, string $remote_id, string $mode = 'unpublish' ): Reply|WP_Error {
		return $this->request( 'DELETE', $site, self::PUBLICATIONS . $remote_id, null, array( 'mode' => $mode ) );
	}

	/**
	 * `POST /connector/publications/{remote_id}/resolve`.
	 *
	 * @param array                     $site      Site.
	 * @param string                    $remote_id Remote ID.
	 * @param string                    $winner    `master` or `hub`.
	 * @param array<string, mixed>|null $payload   Publication payload (for `master`).
	 * @phpstan-param SiteRef $site
	 */
	public function resolve( array $site, string $remote_id, string $winner, ?array $payload = null ): Reply|WP_Error {
		$body = array( 'winner' => $winner );
		if ( null !== $payload ) {
			$body['payload'] = $payload;
		}

		return $this->request( 'POST', $site, self::PUBLICATIONS . $remote_id . '/resolve', $body, array(), 60 );
	}

	/**
	 * `PUT /connector/previews/{task_key}`.
	 *
	 * @param array                $site     Site.
	 * @param string               $task_key `{master_id}:{task_id}`.
	 * @param array<string, mixed> $payload  Publication payload.
	 * @phpstan-param SiteRef $site
	 */
	public function put_preview( array $site, string $task_key, array $payload ): Reply|WP_Error {
		return $this->request( 'PUT', $site, self::PREVIEWS . $task_key, $payload, array(), 60 );
	}

	/**
	 * `DELETE /connector/previews/{task_key}`.
	 *
	 * @param array  $site     Site.
	 * @param string $task_key Task key.
	 * @phpstan-param SiteRef $site
	 */
	public function delete_preview( array $site, string $task_key ): Reply|WP_Error {
		return $this->request( 'DELETE', $site, self::PREVIEWS . $task_key );
	}

	/**
	 * `GET /connector/events?since_event_id=`.
	 *
	 * @param array       $site  Site.
	 * @param string|null $since Last event received.
	 * @phpstan-param SiteRef $site
	 */
	public function events( array $site, ?string $since = null ): Reply|WP_Error {
		return $this->request( 'GET', $site, self::EVENTS, null, null === $since || '' === $since ? array() : array( 'since_event_id' => $since ) );
	}

	/**
	 * `POST /connector/revoke` (best effort, 5 s).
	 *
	 * @param array  $site   Site.
	 * @param string $reason Reason.
	 * @phpstan-param SiteRef $site
	 */
	public function revoke( array $site, string $reason = '' ): Reply|WP_Error {
		return $this->request( 'POST', $site, self::REVOKE, array( 'reason' => $reason ), array(), 5 );
	}

	/**
	 * `POST /connector/master-moved` (EO-HUB-020): this main site's new address, signed with the
	 * key the site already trusts.
	 *
	 * @param array                $site Site.
	 * @param array<string, mixed> $body `{master_id, old_url, new_url, install_id, environment}`.
	 * @phpstan-param SiteRef $site
	 */
	public function master_moved( array $site, array $body ): Reply|WP_Error {
		return $this->request( 'POST', $site, self::MOVED, $body, array(), 10 );
	}

	/**
	 * `GET /connector/master-moved/status`: `{pending, approved_at?}`.
	 *
	 * @param array $site Site.
	 * @phpstan-param SiteRef $site
	 */
	public function master_moved_status( array $site ): Reply|WP_Error {
		return $this->request( 'GET', $site, self::MOVED_STATUS, null, array(), 10 );
	}

	/**
	 * The clone rule on a verified answer: the site's UUID and address must still be the ones
	 * registered. Older sites that send neither header pass.
	 *
	 * @param array $site  Site.
	 * @param Reply $reply Answer.
	 * @phpstan-param SiteRef $site
	 */
	public static function clone_check( array $site, Reply $reply ): ?SignatureError {
		$uuid = $reply->headers[ strtolower( Headers::SITE_UUID ) ] ?? '';
		$url  = $reply->headers[ strtolower( Headers::SITE_URL ) ] ?? '';

		$expected_uuid = (string) ( $site['site_uuid'] ?? '' );
		if ( '' !== $uuid && '' !== $expected_uuid && ! hash_equals( $expected_uuid, $uuid ) ) {
			return Identity::clone_error();
		}
		if ( '' !== $url && '' !== $site['url'] && Identity::url_changed( $site['url'], $url ) ) {
			return Identity::clone_error();
		}

		return null;
	}
}
