<?php
/**
 * `permission_callback` of the signed site routes (connector-protocol.md §4–§5).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Rest;

use Closure;
use EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\ConnectorCore\Pairing\MainSiteSwitch;
use EditorialOrbit\ConnectorCore\Signing\Headers;
use EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\ConnectorCore\Signing\SignatureError;
use EditorialOrbit\ConnectorCore\Signing\Verifier;
use EditorialOrbit\ConnectorCore\Site\Context;
use EditorialOrbit\ConnectorCore\Site\Log;
use EditorialOrbit\ConnectorCore\Site\Settings;
use WP_Error;
use WP_REST_Request;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Unpaired: `401 eorb_connector_unpaired`. Paired: Verifier against the main site's stored key
 * (`key_id` must be the paired `master_key_id`), then the route runs as the acts-as user
 * (`wp_set_current_user`), so WordPress's own capability checks still apply; an acts-as user who
 * was deleted or lost `edit_others_posts`/`publish_posts` gives `403 eorb_acts_as_invalid`.
 * Refusals are logged as `hub.request_refused` (code and route only). A request the publishing
 * relay forwards may carry an older signature with the cloud's countersignature (relay_key()).
 */
final class RequestVerifier {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Replay cache.
	 *
	 * @var NonceStore
	 */
	private NonceStore $nonces;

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
	 * Answers already given, per request object.
	 *
	 * @var \WeakMap<object, mixed>|null
	 */
	private static ?\WeakMap $checked = null;

	/**
	 * Build the check.
	 *
	 * @param Settings     $settings Settings.
	 * @param NonceStore   $nonces   Replay cache.
	 * @param Log          $log      Log.
	 * @param Closure|null $clock    Returns Unix time.
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( Settings $settings, NonceStore $nonces, Log $log, ?Closure $clock = null ) {
		$this->settings = $settings;
		$this->nonces   = $nonces;
		$this->log      = $log;
		$this->clock    = $clock ?? static fn(): int => time();
	}

	/**
	 * Set the clock (tests).
	 *
	 * @param Closure $clock Returns Unix time.
	 * @phpstan-param Closure(): int $clock
	 */
	public function set_clock( Closure $clock ): void {
		$this->clock = $clock;
	}

	/**
	 * Check a request, once. WordPress asks again for the same request object:
	 * `rest_send_allow_header()` runs the permission callback of every method on the route to
	 * build the `Allow` header. The first answer is kept, so the nonce isn't spent twice and no
	 * false "replay" refusal is logged for every signed request (R584).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function check( WP_REST_Request $request ): bool|WP_Error {
		$checked       = self::$checked ?? new \WeakMap();
		self::$checked = $checked;
		$known         = $checked->offsetExists( $request ) ? $checked->offsetGet( $request ) : null;
		if ( true === $known || $known instanceof WP_Error ) {
			return $known;
		}
		$result = $this->verify( $request );
		$checked->offsetSet( $request, $result );

		return $result;
	}

	/**
	 * Check a request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	private function verify( WP_REST_Request $request ): bool|WP_Error {
		$pairing = $this->settings->pairing();
		$master  = $this->settings->master_public_key();
		$keys    = $this->settings->hub_keys();
		if ( null === $pairing || null === $master || null === $keys ) {
			return $this->refuse( SignatureError::unpaired(), $request );
		}

		$master_key_id = (string) $pairing['master_key_id'];
		$verifier      = new Verifier( static fn( string $id ): ?string => $id === $master_key_id ? $master : null, $this->nonces, $this->clock, static fn(): ?array => self::relay_key() );
		$result        = $verifier->verify_request(
			$request->get_method(),
			$request->get_route(),
			$request->get_query_params(),
			(string) $request->get_body(),
			$request->get_headers()
		);
		if ( $result instanceof SignatureError ) {
			return $this->refuse( $result, $request );
		}

		$staging = $this->staging_rule( $result->environment, $request );
		if ( $staging instanceof WP_Error ) {
			return $staging;
		}

		// The main site said it moved: until this site's admin approves the new address, its
		// writes wait (EO-HUB-020). Reads and the move routes still answer.
		if ( 'GET' !== $request->get_method() && ! str_ends_with( $request->get_route(), '/connector/master-moved' )
			&& MainSiteSwitch::TYPE_MOVED === ( $this->settings->get( MainSiteSwitch::SETTING )['type'] ?? null ) ) {
			return new WP_Error( 'eorb_master_move_pending', __( "This site hasn't approved the main site's new address yet.", 'editorialorbit' ), array( 'status' => 409 ) );
		}

		$user_id = is_int( $pairing['acts_as_user_id'] ?? null ) ? $pairing['acts_as_user_id'] : 0;
		$user    = get_userdata( $user_id );
		if ( ! $user instanceof WP_User || ! user_can( $user, 'edit_others_posts' ) || ! user_can( $user, 'publish_posts' ) ) {
			return new WP_Error( 'eorb_acts_as_invalid', __( 'The person posts are created as can no longer publish here.', 'editorialorbit' ), array( 'status' => 403 ) );
		}

		wp_set_current_user( $user->ID );
		Context::begin( $keys, $result->nonce, $request->get_route() );

		$min = Headers::get( $request->get_headers(), Headers::MIN_CONNECTOR_CORE );
		if ( null !== $min && 1 === preg_match( '/^\d+\.\d+\.\d+$/', $min ) && ( $pairing['min_connector_core'] ?? null ) !== $min ) {
			$this->settings->update_pairing( array( 'min_connector_core' => $min ) );
		}
		$this->settings->touch_contact( ( $this->clock )() );

		return true;
	}

	/**
	 * The keys a relayed request's countersignature may verify with (R431, R612): the cloud
	 * keys this site pinned when it connected to EditorialOrbit Cloud (two during a key
	 * rotation), from the host plugin through `eorb_hub_relay_key` (raw 32 bytes each); none,
	 * the default, refuses relayed requests as stale.
	 *
	 * @return list<string>|null
	 */
	public static function relay_key(): ?array {
		/**
		 * Filters the public keys that may countersign relayed requests (publishing relay).
		 *
		 * @param string|string[]|null $keys Raw 32-byte Ed25519 public key(s), or null.
		 */
		$keys = array_values( array_filter( (array) apply_filters( 'eorb_hub_relay_key', null ), static fn( $k ): bool => is_string( $k ) && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $k ) ) );

		return array() === $keys ? null : $keys;
	}

	/**
	 * Step 6, staging never publishes to production (EO-HUB-019): a production site refuses a
	 * write signed by a main site whose `X-EO-Environment` isn't `production`, unless its admin
	 * ticked "Accept content from a staging main site"; each accepted one is logged with
	 * `environment_override = 1`. Reads (health, structure) still answer, so the main site can
	 * see the site. An older main site that sends no environment is left to its own rule.
	 *
	 * @param string|null     $environment The signed sender environment.
	 * @param WP_REST_Request $request     Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function staging_rule( ?string $environment, WP_REST_Request $request ): ?WP_Error {
		if ( null === $environment || 'production' === $environment || 'GET' === $request->get_method() || 'production' !== Identity::environment() ) {
			return null;
		}

		if ( $this->settings->accept_staging_master() ) {
			$this->log->record(
				'hub.environment_override',
				array(
					'route'                => $request->get_route(),
					'environment'          => $environment,
					'environment_override' => 1,
				)
			);
			return null;
		}

		$this->log->record(
			'hub.request_refused',
			array(
				'code'        => 'eorb_staging_to_production',
				'route'       => $request->get_route(),
				'environment' => $environment,
			)
		);

		return new WP_Error( 'eorb_staging_to_production', __( 'This is a production site, and the main site sending this is a staging site. Nothing was changed.', 'editorialorbit' ), array( 'status' => 403 ) );
	}

	/**
	 * A refusal as a REST error.
	 *
	 * @param SignatureError  $error   Refusal.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function refuse( SignatureError $error, WP_REST_Request $request ): WP_Error {
		if ( SignatureError::UNPAIRED !== $error->code || $this->settings->is_paired() ) {
			$this->log->record(
				'hub.request_refused',
				array(
					'code'  => $error->code,
					'route' => $request->get_route(),
				)
			);
		}

		return new WP_Error( $error->code, $error->message, array( 'status' => $error->status ) );
	}
}
