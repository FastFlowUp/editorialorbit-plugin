<?php
/**
 * This site as a destination of another main site (M2-T46, EO-HUB-001, EO-SET-013, R315).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Destination;

use EditorialOrbit\Modules\ConnectedSite\SiteMode;
use EditorialOrbit\Modules\Workflows\Editor\FeaturedImage\ThumbnailAltFilter;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Connector;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Host;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Previews\PreviewLink;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Receive\PublicationReceiver;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * With the Sites module on, or on a connected site, the plugin boots its copy of
 * connector-core as a destination (`Host` `editorialorbit-pro` on the wire, unchanged;
 * capability `eorb_manage_integrations`; `owns_previews = false`: Core registers
 * `eorb-preview` and renders copies). When it boots:
 *
 * - the site routes (`/connector/*`) and the site's own `/pairing` routes are registered
 *   (DestinationPairingController), so Settings › Sites & feeds can pair with a main site,
 *   including the `&eorb_pair={code}` connect link;
 * - the free plugin's signed preview links also accept the connector's key
 *   (`eorb_preview_link_secrets`, HKDF of the site's secret key), so copies the main site
 *   makes here open;
 * - the main site's approval counts as this site's (`eorb_gate_approved_elsewhere`) for a post
 *   with `_eorb_hub_origin` and a recorded `_eorb_hub_approval` (EO-HUB-002, R315), and what
 *   connector requests change is logged with source `hub`.
 */
final class DestinationSide {

	/**
	 * Whether the receiving side booted.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Boot this site's receiving side: on a main site with Sites on (it can itself be a
	 * destination) and on a connected site. Once per request; there is one copy of
	 * connector-core, so no Registry (M7-T08).
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		$connector = Connector::boot(
			new Host(
				Host::PRO,
				defined( 'EORB_VERSION' ) ? (string) EORB_VERSION : '0.0.0',
				'eorb_manage_integrations',
				false,
				// Health `workflows_on`: a connected site runs no editorial modules.
				static fn(): bool => ! SiteMode::is_connected()
			)
		);

		// The alt text and caption a main site sent for a post's featured image are printed with
		// it here too: a connected site runs no Workflows module (EO-WF-042, R791).
		ThumbnailAltFilter::register_once();

		add_action(
			'rest_api_init',
			static function () use ( $connector ): void {
				( new DestinationPairingController( $connector ) )->register_routes();
			}
		);
		// The copies a main site keeps here are swept daily, 48 hours after their last preview, as
		// on the old Connector (Core renders them; connector-core keeps them, M7-T08).
		add_action(
			Connector::SWEEP_JOB,
			static function () use ( $connector ): void {
				$connector->previews()->sweep();
			}
		);
		add_action( 'init', array( $connector, 'schedule_sweep' ), 20 );
		add_action( 'eorb_hub_paired', array( $connector, 'schedule_sweep' ) );
		add_filter( 'eorb_preview_link_secrets', array( self::class, 'preview_secrets' ) );
		add_filter( 'eorb_gate_approved_elsewhere', array( self::class, 'approved_by_main_site' ), 10, 2 );
		add_filter( 'eorb_activity_entry', array( self::class, 'hub_source' ) );
		add_action( 'eorb_hub_publication_received', array( self::class, 'apply_approved_status' ), 10, 2 );
	}

	/**
	 * `eorb_hub_publication_received`: the post was saved before its approval meta existed, so
	 * this site's approval check refused the status the main site asked for. Now that
	 * `_eorb_hub_approval` is stored, ask again (TC-HUB-002d); without an approval the post stays
	 * as the check left it (TC-HUB-002e).
	 *
	 * @param mixed $post_id Post.
	 * @param mixed $payload Payload.
	 */
	public static function apply_approved_status( $post_id, $payload = null ): void {
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof WP_Post || ! is_array( $payload ) || ! is_array( $payload['approval'] ?? null ) ) {
			return;
		}
		$wanted = (string) ( $payload['status'] ?? '' );
		if ( ! in_array( $wanted, array( 'publish', 'future' ), true ) || in_array( $post->post_status, array( 'publish', 'future' ), true ) ) {
			return;
		}

		$schedule = is_string( $payload['schedule'] ?? null ) ? strtotime( $payload['schedule'] ) : false;
		$changes  = array(
			'ID'          => $post->ID,
			'post_status' => false !== $schedule && $schedule > time() ? 'future' : 'publish',
		);
		if ( false !== $schedule ) {
			$changes['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $schedule );
			$changes['post_date']     = get_date_from_gmt( $changes['post_date_gmt'] );
			$changes['edit_date']     = true;
		}
		wp_update_post( wp_slash( $changes ) );

		$saved = get_post( $post->ID );
		if ( $saved instanceof WP_Post ) {
			update_post_meta( $post->ID, '_eorb_hub_local_hash', PublicationReceiver::local_hash( $saved ) );
		}
	}

	/**
	 * Whether the receiving side booted in this request.
	 */
	public static function booted(): bool {
		return self::$booted;
	}

	/**
	 * `eorb_preview_link_secrets`: the connector's preview key while paired.
	 *
	 * @param mixed $secrets Secrets.
	 * @return mixed
	 */
	public static function preview_secrets( $secrets ) {
		$connector = Connector::instance();
		$keys      = null === $connector ? null : $connector->settings->hub_keys();
		if ( ! is_array( $secrets ) || null === $keys ) {
			return $secrets;
		}
		$secrets[] = PreviewLink::derive_secret( $keys->secret_key );

		return $secrets;
	}

	/**
	 * `eorb_gate_approved_elsewhere`: the main site approved this post (EO-HUB-002).
	 *
	 * @param mixed $approved Approved so far.
	 * @param mixed $post     Post.
	 * @return mixed
	 */
	public static function approved_by_main_site( $approved, $post = null ) {
		if ( true === $approved || ! $post instanceof WP_Post || $post->ID <= 0 ) {
			return $approved;
		}
		$origin   = get_post_meta( $post->ID, '_eorb_hub_origin', true );
		$approval = get_post_meta( $post->ID, '_eorb_hub_approval', true );
		if ( is_string( $approval ) ) {
			$approval = json_decode( $approval, true );
		}
		$connector = Connector::instance();

		return '' !== $origin && is_array( $approval ) && is_string( $approval['approved_at'] ?? null ) && '' !== $approval['approved_at']
			&& null !== $connector && $connector->settings->is_paired();
	}

	/**
	 * `eorb_activity_entry`: entries written while serving the main site come from `hub`.
	 *
	 * @param mixed $entry Entry.
	 * @return mixed
	 */
	public static function hub_source( $entry ) {
		if ( ! is_array( $entry ) || ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return $entry;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared only.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( (string) $_SERVER['REQUEST_URI'] ) : '';
		if ( str_contains( $uri, 'editorialorbit/v1/connector/' ) && ! str_contains( $uri, 'connector/v1/' ) ) {
			$entry['source'] = 'hub';
		}

		return $entry;
	}
}
