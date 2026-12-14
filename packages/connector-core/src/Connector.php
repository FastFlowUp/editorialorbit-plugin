<?php
/**
 * Boots connector-core on a site (the copy Registry picked).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore;

use EditorialOrbit\ConnectorCore\Pairing\Pairing;
use EditorialOrbit\ConnectorCore\Previews\PreviewCopies;
use EditorialOrbit\ConnectorCore\Previews\PreviewExclusion;
use EditorialOrbit\ConnectorCore\Previews\PreviewLink;
use EditorialOrbit\ConnectorCore\Receive\FieldMapper;
use EditorialOrbit\ConnectorCore\Receive\LinkedPicture;
use EditorialOrbit\ConnectorCore\Receive\MediaSideloader;
use EditorialOrbit\ConnectorCore\Receive\PublicationReceiver;
use EditorialOrbit\ConnectorCore\Receive\SeoFallback;
use EditorialOrbit\ConnectorCore\Rest\ConnectorController;
use EditorialOrbit\ConnectorCore\Rest\RequestVerifier;
use EditorialOrbit\ConnectorCore\Rest\ResponseSigner;
use EditorialOrbit\ConnectorCore\Rest\WebhookAdminController;
use EditorialOrbit\ConnectorCore\Signing\NonceStore;
use EditorialOrbit\ConnectorCore\Site\Health;
use EditorialOrbit\ConnectorCore\Site\Log;
use EditorialOrbit\ConnectorCore\Site\Settings;
use EditorialOrbit\ConnectorCore\Webhooks\EventLog;
use EditorialOrbit\ConnectorCore\Webhooks\WebhookDispatcher;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the site side: signed routes (`/connector/*`) with signed answers, the failed-webhook
 * routes, webhooks out, SEO fallback tags, linked media, and, when the host owns previews (the
 * Connector plugin), the `eorb-preview` status, its exclusions, the signed preview page and the
 * daily `eorb_preview_sweep`. Nothing here sends a request before the site is paired
 * (EO-HUB-007): webhooks, the sweep and the version check all start only once paired.
 */
final class Connector {

	public const SWEEP_JOB = 'eorb_preview_sweep';

	/**
	 * The booted instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Host.
	 *
	 * @var Host
	 */
	public readonly Host $host;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	public readonly Settings $settings;

	/**
	 * Log.
	 *
	 * @var Log
	 */
	public readonly Log $log;

	/**
	 * Signed-request check.
	 *
	 * @var RequestVerifier
	 */
	public readonly RequestVerifier $verifier;

	/**
	 * Pairing.
	 *
	 * @var Pairing
	 */
	public readonly Pairing $pairing;

	/**
	 * Webhook events.
	 *
	 * @var EventLog
	 */
	public readonly EventLog $events;

	/**
	 * Webhooks out.
	 *
	 * @var WebhookDispatcher
	 */
	public readonly WebhookDispatcher $webhooks;

	/**
	 * Media.
	 *
	 * @var MediaSideloader
	 */
	public readonly MediaSideloader $media;

	/**
	 * SEO and fields.
	 *
	 * @var FieldMapper
	 */
	public readonly FieldMapper $fields;

	/**
	 * Health.
	 *
	 * @var Health
	 */
	public readonly Health $health;

	/**
	 * Preview links.
	 *
	 * @var PreviewLink
	 */
	public readonly PreviewLink $preview_links;

	/**
	 * Preview exclusions (when the host owns previews).
	 *
	 * @var PreviewExclusion|null
	 */
	public ?PreviewExclusion $preview_exclusion = null;

	/**
	 * Build the services.
	 *
	 * @param Host $host Host.
	 */
	private function __construct( Host $host ) {
		$this->host          = $host;
		$this->settings      = new Settings();
		$this->log           = new Log();
		$this->verifier      = new RequestVerifier( $this->settings, new NonceStore(), $this->log );
		$this->pairing       = new Pairing( $this->settings, $this->log, $host );
		$this->events        = new EventLog();
		$this->health        = new Health( $this->settings, $host );
		$this->webhooks      = new WebhookDispatcher( $this->settings, $this->events, $this->log, $this->health );
		$this->media         = new MediaSideloader();
		$this->fields        = new FieldMapper();
		$settings            = $this->settings;
		$this->preview_links = new PreviewLink(
			static function () use ( $settings ): ?string {
				$keys = $settings->hub_keys();
				return null === $keys ? null : PreviewLink::derive_secret( $keys->secret_key );
			}
		);
	}

	/**
	 * Boot once.
	 *
	 * @param Host $host Host.
	 */
	public static function boot( Host $host ): self {
		if ( null === self::$instance ) {
			self::$instance = new self( $host );
			self::$instance->register();
		}

		return self::$instance;
	}

	/**
	 * The booted instance, or null.
	 */
	public static function instance(): ?self {
		return self::$instance;
	}

	/**
	 * The receiver for the paired main site.
	 */
	public function receiver(): PublicationReceiver {
		$pairing = $this->settings->pairing();

		return new PublicationReceiver( $this->log, $this->fields, $this->media, is_array( $pairing ) ? (string) ( $pairing['master_id'] ?? '' ) : '' );
	}

	/**
	 * Preview copies.
	 */
	public function previews(): PreviewCopies {
		return new PreviewCopies( $this->receiver(), $this->media, $this->preview_links, $this->log );
	}

	/**
	 * Hook everything in.
	 */
	private function register(): void {
		add_action(
			'rest_api_init',
			function (): void {
				( new ConnectorController( $this ) )->register_routes();
				( new WebhookAdminController( $this ) )->register_routes();
			}
		);

		( new ResponseSigner( $this->settings ) )->register();
		$this->media->register();
		( new LinkedPicture() )->register();
		( new SeoFallback() )->register();
		$this->webhooks->register();

		if ( $this->host->owns_previews ) {
			add_action( 'init', array( PreviewCopies::class, 'register_status' ), 5 );
			$this->preview_exclusion = new PreviewExclusion( $this->preview_links, $this->previews() );
			$this->preview_exclusion->register();
			add_action(
				self::SWEEP_JOB,
				function (): void {
					$this->previews()->sweep();
				}
			);
			add_action( 'init', array( $this, 'schedule_sweep' ), 20 );
			add_action( 'eorb_hub_paired', array( $this, 'schedule_sweep' ) );
		}
	}

	/**
	 * Schedule the daily preview sweep while paired.
	 */
	public function schedule_sweep(): void {
		if ( null !== $this->settings->pairing() && false === wp_next_scheduled( self::SWEEP_JOB ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::SWEEP_JOB );
		}
	}
}
