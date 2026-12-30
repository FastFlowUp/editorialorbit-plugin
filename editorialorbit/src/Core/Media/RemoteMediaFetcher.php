<?php
/**
 * Add an image from a link: fetch it safely, preview it, add it to the Library (R66, EO-WF-044).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Media;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Security\ExternalRequests;
use EditorialOrbit\Support\Dates;
use Throwable;
use WP_Error;
use WP_Http;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * The one place where a user controls an outgoing request (security.md §5b). Every hop is checked
 * by AddressGuard and pinned to the checked address (`CURLOPT_RESOLVE` on `http_api_curl`);
 * redirects are followed by hand, at most 3; `wp_safe_remote_get` streams to `uploads/editorialorbit/tmp/`
 * with a 10-second timeout and stops just past the maximum upload size; the type is read from
 * the bytes. Nothing reaches the Library until import(). 20 fetches per user per 10 minutes.
 */
final class RemoteMediaFetcher {

	/**
	 * Cleanup job for one preview.
	 */
	public const CLEANUP_HOOK = 'eorb_remote_media_cleanup';

	/**
	 * Activity action of every fetch.
	 */
	public const ACTIVITY = 'media.fetched_from_url';

	/**
	 * Seconds before the download gives up.
	 */
	public const TIMEOUT = 10;

	/**
	 * Redirects followed, at most.
	 */
	public const MAX_REDIRECTS = 3;

	/**
	 * Fetches per user per window.
	 */
	public const RATE_LIMIT = 20;

	/**
	 * Rate-limit window in seconds.
	 */
	public const RATE_WINDOW = 10 * MINUTE_IN_SECONDS;

	/**
	 * Longest side of the preview, in pixels.
	 */
	public const PREVIEW_SIZE = 600;

	/**
	 * Image types that can be added from a link (R60: WordPress's web image types until Image
	 * optimisation's Settings › Images list exists; SVG comes with IMG's SVG setting, M3).
	 *
	 * @var list<string>
	 */
	public const IMAGE_TYPES = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' );

	/**
	 * Redirect statuses.
	 *
	 * @var list<int>
	 */
	private const REDIRECTS = array( 301, 302, 303, 307, 308 );

	/**
	 * Address rules.
	 *
	 * @var AddressGuard
	 */
	private AddressGuard $guard;

	/**
	 * Temporary files.
	 *
	 * @var RemoteMediaStore
	 */
	private RemoteMediaStore $store;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Jobs.
	 *
	 * @var JobScheduler
	 */
	private JobScheduler $jobs;

	/**
	 * The `EORB_DISABLE_EXTERNAL_REQUESTS` switch.
	 *
	 * @var ExternalRequests
	 */
	private ExternalRequests $external;

	/**
	 * Makes the request: `fn( string $url, array $args ): array|WP_Error` (`wp_safe_remote_get`).
	 *
	 * @var Closure
	 */
	private Closure $http;

	/**
	 * Limits of the request in flight, read by the `http_api_curl` callback.
	 *
	 * @var array{max_bytes: int}|null
	 */
	private ?array $in_flight = null;

	/**
	 * Whether the request in flight was stopped for passing the size limit.
	 *
	 * @var bool
	 */
	private bool $stopped_for_size = false;

	/**
	 * Build the fetcher.
	 *
	 * @param AddressGuard     $guard    Address rules.
	 * @param RemoteMediaStore $store    Temporary files.
	 * @param ActivityLogger   $activity Activity log.
	 * @param JobScheduler     $jobs     Jobs.
	 * @param ExternalRequests $external The kill switch.
	 * @param Closure|null     $http     `fn( string $url, array $args ): array|WP_Error`.
	 */
	public function __construct( AddressGuard $guard, RemoteMediaStore $store, ActivityLogger $activity, JobScheduler $jobs, ExternalRequests $external, ?Closure $http = null ) {
		$this->guard    = $guard;
		$this->store    = $store;
		$this->activity = $activity;
		$this->jobs     = $jobs;
		$this->external = $external;
		$this->http     = $http ?? static fn( string $url, array $args ) => wp_safe_remote_get( $url, $args );
	}

	/**
	 * Whether "From a link" is turned off on this site.
	 */
	public function disabled(): bool {
		return $this->external->disabled();
	}

	/**
	 * `POST /media/from-url/preview`: download the image and describe it; nothing is added to the
	 * Library.
	 *
	 * @param string $url     Address the user typed.
	 * @param int    $user_id Who asks.
	 * @return array{token: string, preview_data_url: string|null, mime: string, width: int, height: int, bytes: int, filename: string, host: string, final_url: string, expires_at: string|null}
	 * @throws RestError `403 eorb_external_requests_disabled`, `429 eorb_rate_limited`, `400 eorb_url_invalid`,
	 *                   `403 eorb_url_blocked`, `413 eorb_remote_too_large`, `415 eorb_remote_type_not_allowed`,
	 *                   `504 eorb_remote_timeout`, `502 eorb_remote_failed`.
	 */
	public function preview( string $url, int $user_id ): array {
		if ( $this->disabled() ) {
			throw new RestError( ExternalRequests::ERROR_CODE, __( 'Adding images from a link is turned off on this site.', 'editorialorbit' ), 403 );
		}

		if ( ! $this->count_fetch( $user_id ) ) {
			throw new RestError( 'eorb_rate_limited', __( 'You\'ve added a lot of images from links. Try again in a few minutes.', 'editorialorbit' ), 429, array( 'retry_after' => self::RATE_WINDOW ) );
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$file = '';
		try {
			$result = $this->download( $url );
			$file   = $result['file'];
			$found  = $this->describe( $result, $user_id );
		} catch ( RestError $error ) {
			$this->store->delete_file( $file );
			$this->log( $host, $error->error_code() );
			throw $error;
		}

		$this->log( $found['host'], 'ok', array( 'bytes' => $found['bytes'] ) );

		return $found;
	}

	/**
	 * `POST /media/from-url/import`: add a previewed image to the Library through
	 * `media_handle_sideload` (so the upload pipeline runs), with alt text, caption, title and
	 * `_eorb_source_url`.
	 *
	 * @param string $token   Preview token.
	 * @param int    $user_id Who asks (must be who previewed).
	 * @param string $alt     Alt text, 1–250 characters.
	 * @param string $caption Caption.
	 * @param string $title   Title (default: the file name).
	 * @return array{attachment_id: int, url: string, mime: string, width: int, height: int, alt: string}
	 * @throws RestError `404 eorb_token_expired`, `400 eorb_featured_alt_required`, `400 rest_invalid_param`, `500 eorb_import_failed`.
	 */
	public function import( string $token, int $user_id, string $alt, string $caption = '', string $title = '' ): array {
		$data = $this->store->recall( $token );
		if ( null === $data || (int) ( $data['user_id'] ?? 0 ) !== $user_id ) {
			throw new RestError( 'eorb_token_expired', __( 'This preview has expired. Get the image again.', 'editorialorbit' ), 404 );
		}

		$alt = trim( sanitize_text_field( $alt ) );
		if ( '' === $alt ) {
			$message = __( 'Alt text is required. Describe what the image shows for people who can\'t see it.', 'editorialorbit' );
			throw new RestError( 'eorb_featured_alt_required', $message, 400, array( 'params' => array( 'alt' => $message ) ) );
		}
		if ( mb_strlen( $alt ) > 250 ) {
			$message = __( 'Keep the alt text to 250 characters or fewer.', 'editorialorbit' );
			throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( 'alt' => $message ) ) );
		}
		$caption = trim( wp_kses( $caption, array( 'a' => array( 'href' => true ) ) ) );
		$title   = trim( sanitize_text_field( $title ) );

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$filename = sanitize_file_name( (string) $data['filename'] );
		$id       = media_handle_sideload(
			array(
				'name'     => $filename,
				'tmp_name' => (string) $data['file'],
			),
			0,
			'' === $title ? null : $title,
			array( 'post_excerpt' => $caption )
		);
		$this->store->forget( $token );

		if ( $id instanceof WP_Error ) {
			throw new RestError( 'eorb_import_failed', __( 'We couldn\'t add this image to the Library. Try again.', 'editorialorbit' ), 500 );
		}

		$id = (int) $id;
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		update_post_meta( $id, '_eorb_source_url', esc_url_raw( (string) $data['source_url'] ) );

		$meta = wp_get_attachment_metadata( $id );

		return array(
			'attachment_id' => $id,
			'url'           => (string) wp_get_attachment_url( $id ),
			'mime'          => (string) get_post_mime_type( $id ),
			'width'         => is_array( $meta ) ? (int) $meta['width'] : (int) $data['width'],
			'height'        => is_array( $meta ) ? (int) $meta['height'] : (int) $data['height'],
			'alt'           => $alt,
		);
	}

	/**
	 * Fetch an image from a link straight into the Library, for a posts import (EO-PLAN-042):
	 * the same address, redirect, time, size and type rules as preview(), then import(). The
	 * import's batches pace the fetches, so the per-person limit of "From a link" doesn't apply.
	 *
	 * @param string $url     Address from the spreadsheet.
	 * @param int    $user_id Who runs the import.
	 * @param string $alt     Alt text, 1–250 characters.
	 * @param string $title   Title (default: the file name).
	 * @return array{attachment_id: int, url: string, mime: string, width: int, height: int, alt: string}
	 * @throws RestError As preview() and import(), except `429`.
	 */
	public function sideload( string $url, int $user_id, string $alt, string $title = '' ): array {
		if ( $this->disabled() ) {
			throw new RestError( ExternalRequests::ERROR_CODE, __( 'Adding images from a link is turned off on this site.', 'editorialorbit' ), 403 );
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$file = '';
		try {
			$result = $this->download( $url );
			$file   = $result['file'];
			$found  = $this->describe( $result, $user_id );
		} catch ( RestError $error ) {
			$this->store->delete_file( $file );
			$this->log( $host, $error->error_code() );
			throw $error;
		}

		$this->log( $found['host'], 'ok', array( 'bytes' => $found['bytes'] ) );

		return $this->import( $found['token'], $user_id, $alt, '', $title );
	}

	/**
	 * An image already in this site's Library for an address, so it isn't fetched again: one of
	 * the site's own files (attachment_url_to_postid()), or one fetched before from the same
	 * address (`_eorb_source_url`, compared without the query). 0 when there is none. Used by
	 * the posts import and by intake (EO-PLAN-042, EO-CLD-033).
	 *
	 * @param string $url Image address.
	 */
	public static function library_image( string $url ): int {
		$url = trim( $url );
		if ( '' === $url || ! in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ) {
			return 0;
		}

		$id = attachment_url_to_postid( $url );
		if ( $id > 0 && wp_attachment_is_image( $id ) ) {
			return $id;
		}

		$source = self::without_query( $url );
		if ( '' === $source ) {
			return 0;
		}
		$found = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => false,
				'meta_key'         => '_eorb_source_url', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- reuse an image fetched before.
				'meta_value'       => $source, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
			)
		);

		return isset( $found[0] ) ? (int) $found[0] : 0;
	}

	/**
	 * `eorb_remote_media_cleanup`: delete a preview that wasn't imported (a no-op when gone).
	 *
	 * @param array<string, mixed> $payload `{token}`.
	 */
	public function cleanup( array $payload ): void {
		$token = $payload['token'] ?? '';
		if ( RemoteMediaStore::is_token( $token ) ) {
			$this->store->forget( (string) $token );
		}
	}

	/**
	 * Part of `eorb_cleanup`: delete any temporary file older than an hour.
	 *
	 * @return int Files deleted.
	 */
	public function sweep(): int {
		return $this->store->sweep();
	}

	/**
	 * `http_api_curl`: for our request in flight, connect to the checked address, allow only
	 * HTTP and HTTPS, and stop the transfer as soon as it passes the size limit.
	 *
	 * @param mixed $handle cURL handle.
	 * @param mixed $args   Request arguments.
	 * @param mixed $url    Address.
	 */
	public function pin_connection( $handle, $args = array(), $url = '' ): void {
		unset( $url );
		if ( null === $this->in_flight || ! is_array( $args ) || ! isset( $args['eorb_remote_media'] ) || ! ( $handle instanceof \CurlHandle ) ) {
			return;
		}

		$pin = $args['eorb_remote_media']['resolve'] ?? '';
		// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- the request is made by WordPress; this only adds the SSRF options to its handle.
		if ( is_string( $pin ) && '' !== $pin ) {
			curl_setopt( $handle, CURLOPT_RESOLVE, array( $pin ) );
		}
		if ( defined( 'CURLOPT_PROTOCOLS_STR' ) ) {
			curl_setopt( $handle, CURLOPT_PROTOCOLS_STR, 'http,https' );
		} elseif ( defined( 'CURLOPT_PROTOCOLS' ) ) {
			curl_setopt( $handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS );
		}

		$max = $this->in_flight['max_bytes'];
		curl_setopt( $handle, CURLOPT_MAXFILESIZE, $max );
		curl_setopt( $handle, CURLOPT_NOPROGRESS, false );
		curl_setopt(
			$handle,
			defined( 'CURLOPT_XFERINFOFUNCTION' ) ? (int) constant( 'CURLOPT_XFERINFOFUNCTION' ) : CURLOPT_PROGRESSFUNCTION,
			function ( $curl, $download_total, $downloaded ) use ( $max ): int {
				unset( $curl, $download_total );
				if ( $downloaded > $max ) {
					$this->stopped_for_size = true;
					return 1;
				}
				return 0;
			}
		);
		// phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_setopt
	}

	/**
	 * The `curl_setopt` resolve entry that pins a host to a checked address (`host:port:address`).
	 *
	 * @param string $host Host name.
	 * @param int    $port Port.
	 * @param string $ip   Checked address.
	 */
	public static function resolve_entry( string $host, int $port, string $ip ): string {
		$address = false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? '[' . $ip . ']' : $ip;

		return $host . ':' . $port . ':' . $address;
	}

	/**
	 * Request limits after the `eorb_remote_media_args` filter, which can only lower them.
	 *
	 * @param string $url Address.
	 * @return array{timeout: int, limit_response_size: int, redirects: int}
	 */
	public function limits( string $url ): array {
		$defaults = array(
			'timeout'             => self::TIMEOUT,
			'limit_response_size' => self::max_bytes(),
			'redirects'           => self::MAX_REDIRECTS,
		);

		/**
		 * Filters the limits of "Add an image from a link" (EO-WF-044). Values can only be lowered.
		 *
		 * @param array<string, int> $args Limits: `timeout`, `limit_response_size`, `redirects`.
		 * @param string             $url  The address.
		 */
		$filtered = (array) apply_filters( 'eorb_remote_media_args', $defaults, $url );

		$limits = $defaults;
		foreach ( $defaults as $key => $default ) {
			$value = $filtered[ $key ] ?? $default;
			if ( is_numeric( $value ) ) {
				$limits[ $key ] = max( 'redirects' === $key ? 0 : 1, min( $default, (int) $value ) );
			}
		}

		return $limits;
	}

	/**
	 * The maximum image size in bytes (Settings › Images comes with Image optimisation, M3).
	 */
	public static function max_bytes(): int {
		return max( 1, (int) wp_max_upload_size() );
	}

	/**
	 * Image types this user can add from a link.
	 *
	 * @return list<string>
	 */
	public static function allowed_types(): array {
		$allowed = array_values( get_allowed_mime_types() );

		return array_values( array_intersect( self::IMAGE_TYPES, $allowed ) );
	}

	/**
	 * Follow the address hop by hop and stream the final answer to a temporary file.
	 *
	 * @param string $url Address.
	 * @return array{file: string, token: string, url: string, host: string, redirects: int}
	 * @throws RestError See preview().
	 */
	private function download( string $url ): array {
		$limits  = $this->limits( $url );
		$token   = $this->store->new_token();
		$file    = $this->store->part_path( $token );
		$current = $url;
		$hops    = 0;

		if ( '' === $this->store->folder() ) {
			throw self::failed( __( 'The site couldn\'t save the image for a preview. Check that the uploads folder is writable.', 'editorialorbit' ) );
		}

		while ( true ) {
			$target = $this->guard->check( $current );
			if ( ! self::pins_with_curl( $target ) ) {
				// Without the cURL transport the connection can't be pinned to the checked address.
				throw self::failed( __( 'This server can\'t fetch images from links safely (cURL is missing).', 'editorialorbit' ) );
			}

			$response = $this->request( $target, $file, $limits );

			if ( $response instanceof WP_Error ) {
				$this->store->delete_file( $file );
				throw $this->request_error( $response, $limits['limit_response_size'] );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( in_array( $code, self::REDIRECTS, true ) ) {
				$this->store->delete_file( $file );
				$location = wp_remote_retrieve_header( $response, 'location' );
				$location = is_array( $location ) ? (string) end( $location ) : (string) $location;
				if ( '' === $location ) {
					throw self::failed();
				}
				if ( $hops >= $limits['redirects'] ) {
					throw self::failed( __( 'That address redirects too many times.', 'editorialorbit' ) );
				}
				$current = WP_Http::make_absolute_url( $location, $current );
				++$hops;
				continue;
			}

			if ( 200 !== $code ) {
				$this->store->delete_file( $file );
				throw self::failed();
			}

			$length = wp_remote_retrieve_header( $response, 'content-length' );
			$length = is_array( $length ) ? (string) end( $length ) : (string) $length;
			$size   = is_file( $file ) ? (int) filesize( $file ) : 0;
			if ( ( is_numeric( $length ) && (int) $length > $limits['limit_response_size'] ) || $size > $limits['limit_response_size'] ) {
				$this->store->delete_file( $file );
				throw self::too_large( $limits['limit_response_size'] );
			}
			if ( 0 === $size ) {
				$this->store->delete_file( $file );
				throw self::not_an_image();
			}

			return array(
				'file'      => $file,
				'token'     => $token,
				'url'       => $current,
				'host'      => $target['host'],
				'redirects' => $hops,
			);
		}
	}

	/**
	 * Whether WordPress will send this hop with cURL, the only transport that runs the
	 * `http_api_curl` pin. Another transport (cURL failing its test or refused through
	 * `use_curl_transport`) would resolve the host again, so DNS rebinding could slip through.
	 *
	 * @param array{url: string, scheme: string, host: string, port: int, ips: list<string>, pin: string} $target Checked hop.
	 */
	private static function pins_with_curl( array $target ): bool {
		if ( ! function_exists( 'curl_init' ) ) {
			return false;
		}

		$transport = _wp_http_get_object()->_get_first_available_transport( array( 'ssl' => 'https' === $target['scheme'] ), $target['url'] );

		return 'WP_Http_Curl' === $transport;
	}

	/**
	 * One request, pinned to the checked address.
	 *
	 * @param array{url: string, scheme: string, host: string, port: int, ips: list<string>, pin: string} $target Checked hop.
	 * @param string                                                                                      $file   Where to stream it.
	 * @param array{timeout: int, limit_response_size: int, redirects: int}                               $limits Limits.
	 * @return array<string, mixed>|WP_Error
	 */
	private function request( array $target, string $file, array $limits ) {
		$literal = null !== AddressGuard::literal_ip( $target['host'] );
		$args    = array(
			'timeout'             => $limits['timeout'],
			'redirection'         => 0,
			'sslverify'           => true,
			'user-agent'          => ExternalRequests::USER_AGENT,
			'stream'              => true,
			'filename'            => $file,
			// One byte more than allowed, so a file that passes the limit can be told apart.
			'limit_response_size' => $limits['limit_response_size'] + 1,
			'headers'             => array( 'Accept' => 'image/avif,image/webp,image/png,image/jpeg,image/gif;q=0.9,*/*;q=0.1' ),
			'eorb_remote_media'   => array(
				'resolve' => $literal ? '' : self::resolve_entry( $target['host'], $target['port'], $target['pin'] ),
				'pin'     => $target['pin'],
				'ips'     => $target['ips'],
			),
		);

		$this->in_flight        = array( 'max_bytes' => $limits['limit_response_size'] );
		$this->stopped_for_size = false;
		add_action( 'http_api_curl', array( $this, 'pin_connection' ), PHP_INT_MAX, 3 );
		try {
			$response = ( $this->http )( $target['url'], $args );
		} catch ( Throwable $error ) {
			$response = new WP_Error( 'http_request_failed', $error->getMessage() );
		} finally {
			remove_action( 'http_api_curl', array( $this, 'pin_connection' ), PHP_INT_MAX );
			$this->in_flight = null;
		}

		return is_array( $response ) || $response instanceof WP_Error ? $response : self::failed()->to_wp_error();
	}

	/**
	 * Turn a failed request into the route's error.
	 *
	 * @param WP_Error $error     Error.
	 * @param int      $max_bytes Size limit.
	 */
	private function request_error( WP_Error $error, int $max_bytes ): RestError {
		if ( ExternalRequests::ERROR_CODE === $error->get_error_code() ) {
			return new RestError( ExternalRequests::ERROR_CODE, __( 'Adding images from a link is turned off on this site.', 'editorialorbit' ), 403 );
		}

		$message = $error->get_error_message();
		$curl    = 1 === preg_match( '/cURL error (\d+)/i', $message, $match ) ? (int) $match[1] : 0;

		if ( $this->stopped_for_size || 63 === $curl ) {
			return self::too_large( $max_bytes );
		}
		if ( 28 === $curl || false !== stripos( $message, 'timed out' ) ) {
			return new RestError( 'eorb_remote_timeout', __( 'The site didn\'t answer in time.', 'editorialorbit' ), 504 );
		}

		return self::failed();
	}

	/**
	 * Check the bytes, rename the file, make the preview, remember it and schedule its cleanup.
	 *
	 * @param array{file: string, token: string, url: string, host: string, redirects: int} $result  Download.
	 * @param int                                                                           $user_id Who asked.
	 * @return array{token: string, preview_data_url: string|null, mime: string, width: int, height: int, bytes: int, filename: string, host: string, final_url: string, expires_at: string|null}
	 * @throws RestError `415 eorb_remote_type_not_allowed`.
	 */
	private function describe( array $result, int $user_id ): array {
		$part = $result['file'];
		$mime = (string) wp_get_image_mime( $part );
		if ( '' === $mime || ! in_array( $mime, self::allowed_types(), true ) ) {
			throw self::not_an_image();
		}

		$size = wp_getimagesize( $part );
		if ( ! is_array( $size ) || (int) $size[0] <= 0 || (int) $size[1] <= 0 ) {
			throw self::not_an_image();
		}

		$extension = (string) wp_get_default_extension_for_mime_type( $mime );
		$file      = substr( $part, 0, -strlen( '.part' ) ) . '.' . $extension;
		if ( ! @rename( $part, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- our own temporary file.
			throw self::failed();
		}

		$bytes   = (int) filesize( $file );
		$expires = time() + RemoteMediaStore::TTL;
		$data    = array(
			'user_id'    => $user_id,
			'file'       => $file,
			'mime'       => $mime,
			'width'      => (int) $size[0],
			'height'     => (int) $size[1],
			'bytes'      => $bytes,
			'filename'   => self::file_name( $result['url'], $extension ),
			'host'       => $result['host'],
			'source_url' => self::without_query( $result['url'] ),
			'expires'    => $expires,
		);

		$this->store->remember( $result['token'], $data );
		$this->jobs->schedule_single( $expires, self::CLEANUP_HOOK, array( 'token' => $result['token'] ), 'core', false );

		return array(
			'token'            => $result['token'],
			'preview_data_url' => $this->preview_data_url( $file, $mime, $result['token'] ),
			'mime'             => $mime,
			'width'            => $data['width'],
			'height'           => $data['height'],
			'bytes'            => $bytes,
			'filename'         => $data['filename'],
			'host'             => $result['host'],
			'final_url'        => $data['source_url'],
			'expires_at'       => Dates::to_iso( gmdate( 'Y-m-d H:i:s', $expires ) ),
		);
	}

	/**
	 * A 600-pixel JPEG of the image as a data URL, so the browser never loads the address; null
	 * when the server's image editor can't read the type.
	 *
	 * @param string $file  Image.
	 * @param string $mime  Its type.
	 * @param string $token Token (names the preview file).
	 */
	private function preview_data_url( string $file, string $mime, string $token ): ?string {
		$editor = wp_get_image_editor( $file, array( 'mime_type' => $mime ) );
		if ( $editor instanceof WP_Error ) {
			return null;
		}

		$size = $editor->get_size();
		if ( max( (int) $size['width'], (int) $size['height'] ) > self::PREVIEW_SIZE ) {
			$resized = $editor->resize( self::PREVIEW_SIZE, self::PREVIEW_SIZE, false );
			if ( $resized instanceof WP_Error ) {
				return null;
			}
		}
		$editor->set_quality( 80 );

		$target = dirname( $file ) . '/' . $token . '-preview.jpg';
		$saved  = $editor->save( $target, 'image/jpeg' );
		if ( $saved instanceof WP_Error || ! is_file( (string) $saved['path'] ) ) {
			return null;
		}

		$bytes = file_get_contents( (string) $saved['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own temporary file.
		wp_delete_file( (string) $saved['path'] );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a data URL for the preview.
		return false === $bytes ? null : 'data:image/jpeg;base64,' . base64_encode( $bytes );
	}

	/**
	 * Count a fetch against the user's limit.
	 *
	 * @param int $user_id User.
	 * @return bool Whether it is within the limit.
	 */
	private function count_fetch( int $user_id ): bool {
		$key   = 'eorb_remote_rl_' . $user_id;
		$now   = time();
		$entry = get_transient( $key );
		if ( ! is_array( $entry ) || (int) ( $entry['start'] ?? 0 ) + self::RATE_WINDOW <= $now ) {
			$entry = array(
				'count' => 0,
				'start' => $now,
			);
		}

		++$entry['count'];
		set_transient( $key, $entry, max( 1, (int) $entry['start'] + self::RATE_WINDOW - $now ) );

		return $entry['count'] <= self::RATE_LIMIT;
	}

	/**
	 * Log a fetch with the host and the result, never the address.
	 *
	 * @param string               $host   Host.
	 * @param string               $result `ok` or the error code.
	 * @param array<string, mixed> $extra  More meta.
	 */
	private function log( string $host, string $result, array $extra = array() ): void {
		if ( 'eorb_rate_limited' === $result ) {
			return;
		}

		$this->activity->log(
			self::ACTIVITY,
			'attachment',
			0,
			array(
				'meta' => array(
					'host'   => substr( sanitize_text_field( $host ), 0, 255 ),
					'result' => $result,
				) + $extra,
			)
		);
	}

	/**
	 * A safe file name from the address's last path part, with the extension of the real type.
	 *
	 * @param string $url       Final address.
	 * @param string $extension Extension of the real type.
	 */
	private static function file_name( string $url, string $extension ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$name = sanitize_file_name( rawurldecode( wp_basename( $path ) ) );
		$name = (string) preg_replace( '/\.[A-Za-z0-9]{1,5}$/', '', $name );
		$name = trim( substr( $name, 0, 100 ), '.-_' );

		return ( '' === $name ? 'image' : $name ) . '.' . $extension;
	}

	/**
	 * The address without its query string and fragment (they can hold tokens).
	 *
	 * @param string $url Address.
	 */
	private static function without_query( string $url ): string {
		$cut = strcspn( $url, '?#' );

		return esc_url_raw( substr( $url, 0, $cut ), array( 'http', 'https' ) );
	}

	/**
	 * `502 eorb_remote_failed`.
	 *
	 * @param string|null $message Message.
	 */
	private static function failed( ?string $message = null ): RestError {
		return new RestError( 'eorb_remote_failed', $message ?? __( 'We couldn\'t get an image from that address. Check it opens in your browser.', 'editorialorbit' ), 502 );
	}

	/**
	 * `413 eorb_remote_too_large`.
	 *
	 * @param int $max_bytes Limit.
	 */
	private static function too_large( int $max_bytes ): RestError {
		/* translators: %s: size such as "10 MB". */
		return new RestError( 'eorb_remote_too_large', sprintf( __( 'This image is bigger than %s.', 'editorialorbit' ), size_format( $max_bytes ) ), 413 );
	}

	/**
	 * `415 eorb_remote_type_not_allowed`.
	 */
	private static function not_an_image(): RestError {
		return new RestError( 'eorb_remote_type_not_allowed', __( 'This link isn\'t an image you can add here. Use JPEG, PNG, WebP or AVIF.', 'editorialorbit' ), 415 );
	}
}
