<?php
/**
 * SCR-CORE-06: the "address changed" page banner, the copy and staging banners, and the
 * restored toast (EO-CORE-018, EO-CORE-019).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Admin\OwnScreens;
use EditorialOrbit\Core\Notifications\AdminBarItem;

defined( 'ABSPATH' ) || exit;

/**
 * Rendered by PHP on `admin_notices` p0 from the option, so it never waits for JavaScript:
 * the markup uses Orbit UI's Banner classes, and the `instance` entry then mounts the same
 * Banner with its button, the "What's paused" fold (from `GET /instance`) and the
 * "What is this site?" dialog (SCR-CORE-07). One page banner at a time: while this one shows,
 * `eorb_page_banner` answers `instance`, so the Pause banner and license notices step aside.
 *
 * Who sees what: administrators (`eorb_manage_settings`) the full banner; other
 * EditorialOrbit users the read-only line in safe mode; everyone else nothing.
 */
class InstanceBanner {

	public const ENTRY = 'instance';

	/**
	 * User meta: `{instance: timestamp, alerted: safe-mode start, restored: timestamp}`.
	 */
	public const DISMISSED_META = 'eorb_banner_dismissed';

	/**
	 * A copy banner comes back after this long while publishing is paused.
	 */
	public const COPY_DISMISS_SECONDS = 604800;

	/**
	 * The identity.
	 *
	 * @var InstanceService
	 */
	private InstanceService $service;

	/**
	 * Script loader.
	 *
	 * @var AssetLoader|null
	 */
	private ?AssetLoader $assets;

	/**
	 * The state for this request, worked out once.
	 *
	 * @var array<string, mixed>|null|false
	 */
	private $state = false;

	/**
	 * Build the banner.
	 *
	 * @param InstanceService  $service The identity.
	 * @param AssetLoader|null $assets  Script loader.
	 */
	public function __construct( InstanceService $service, ?AssetLoader $assets = null ) {
		$this->service = $service;
		$this->assets  = $assets;
	}

	/**
	 * Hook wp-admin.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ), 0 );
		add_action( 'network_admin_notices', array( $this, 'render' ), 0 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_filter( 'eorb_page_banner', array( $this, 'page_banner' ) );
	}

	/**
	 * What the banner shows for the current user, or null for nothing.
	 *
	 * @return array<string, mixed>|null
	 */
	public function state(): ?array {
		if ( false !== $this->state ) {
			return $this->state;
		}

		$this->state = $this->build_state();

		return $this->state;
	}

	/**
	 * `eorb_page_banner`: `instance` while this banner shows (most severe wins, R62c).
	 *
	 * @param mixed $banner The page banner so far.
	 * @return mixed
	 */
	public function page_banner( $banner ) {
		$state = $this->state();

		return null !== $state && in_array( $state['kind'], array( 'paused', 'paused_readonly', 'copy' ), true ) ? 'instance' : $banner;
	}

	/**
	 * `admin_enqueue_scripts`: the banner's script when there's a banner, a toast, or the
	 * dialog was asked for with `?eorb_dialog=instance`.
	 */
	public function enqueue(): void {
		if ( null === $this->assets || ! self::here() || null === $this->state() ) {
			return;
		}

		$this->assets->enqueue_entry( self::ENTRY );
	}

	/**
	 * `admin_notices` p0.
	 */
	public function render(): void {
		$state = self::here() ? $this->state() : null;
		if ( null === $state ) {
			return;
		}

		$this->remember_seen( $state );

		$markup = '';
		if ( null !== $state['banner'] ) {
			$markup = self::fallback( $state['banner'] );
		}

		printf(
			'<!--eorb-page-banner--><div id="eo-instance-banner" class="eo-root eo-instance-banner" data-eo-instance="%1$s">%2$s</div><!--/eorb-page-banner-->',
			esc_attr( (string) wp_json_encode( $state ) ),
			$markup // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in fallback().
		);
	}

	/**
	 * EditorialOrbit screens only (Guideline 11, R1002): Home, Plan and the rest are where the
	 * paused publishing matters, and a link with `eorb_dialog` opens the dialog there.
	 */
	private static function here(): bool {
		return OwnScreens::current();
	}

	/**
	 * Hide the copy or staging banner for a user (`POST /instance/dismiss-banner`).
	 *
	 * @param int $user_id User.
	 */
	public static function dismiss( int $user_id ): void {
		$meta             = self::meta( $user_id );
		$meta['instance'] = time();
		update_user_meta( $user_id, self::DISMISSED_META, $meta );
	}

	/**
	 * Work out the state.
	 *
	 * @return array<string, mixed>|null
	 */
	private function build_state(): ?array {
		$user = wp_get_current_user();
		// A network administrator sees a subsite's banner too (EO-CORE-021).
		if ( ! AdminBarItem::is_editorial_user( $user ) && ! is_super_admin( (int) $user->ID ) ) {
			return null;
		}

		$instance = $this->service->get();
		if ( null === $instance ) {
			return null;
		}

		$manage = user_can( $user, 'eorb_manage_settings' );
		$meta   = self::meta( (int) $user->ID );
		$labels = NetworkDefaults::environment_labels();
		$safe   = $instance['safe_mode'];

		$state = array(
			'kind'         => null,
			'canManage'    => $manage,
			'banner'       => null,
			'first'        => false,
			'openDialog'   => false,
			'restored'     => null,
			'recorded'     => array(
				'url'         => InstanceIdentity::short( $instance['url'] ),
				'environment' => $instance['environment'],
			),
			'original'     => null === $instance['copy_of'] ? null : InstanceIdentity::short( $instance['copy_of']['url'] ),
			'environments' => $labels,
		);

		if ( $safe['on'] ) {
			$state['kind']   = $manage ? 'paused' : 'paused_readonly';
			$state['first']  = ( $meta['alerted'] ?? '' ) !== $safe['since'];
			$state['since']  = $safe['since'];
			$state['banner'] = array(
				'kind'   => $manage ? 'error' : 'warning',
				'text'   => $manage
					? InstanceService::changed_title( $instance, (string) $safe['seen_url'], (string) $safe['seen_environment'] )
					: __( 'Publishing is paused while an administrator checks this site.', 'editorialorbit' ),
				'button' => $manage ? __( 'Choose what this site is', 'editorialorbit' ) : null,
				'first'  => $state['first'],
			);
		} elseif ( InstanceService::ROLE_COPY === $instance['role'] && $manage ) {
			$staging   = $instance['copy_settings']['publishing'];
			$dismissed = (int) ( $meta['instance'] ?? 0 );
			$hidden    = $staging ? $dismissed > 0 : $dismissed > time() - self::COPY_DISMISS_SECONDS;
			if ( ! $hidden ) {
				$original        = (string) $state['original'];
				$state['kind']   = $staging ? 'staging' : 'copy';
				$state['banner'] = array(
					'kind'   => 'info',
					'text'   => $staging
						/* translators: %s: the original site's address. */
						? sprintf( __( 'Staging copy of %s. It won\'t publish to your production sites.', 'editorialorbit' ), $original )
						/* translators: %s: the original site's address. */
						: sprintf( __( 'This is a copy of %s. Publishing is paused.', 'editorialorbit' ), $original ),
					'button' => $staging ? null : __( 'Use as staging', 'editorialorbit' ),
					'first'  => false,
				);
			}
		}

		if ( $manage && null !== $safe['restored_at'] && ( (int) ( $meta['restored'] ?? 0 ) ) < (int) strtotime( $safe['restored_at'] . ' UTC' ) ) {
			$state['restored'] = sprintf(
				/* translators: %s: this site's address. */
				__( 'This site is back at %s. Publishing is on again.', 'editorialorbit' ),
				InstanceIdentity::short( (string) ( $safe['restored_url'] ?? $instance['url'] ) )
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- opens a dialog, changes nothing.
		$state['openDialog'] = $manage && isset( $_GET['eorb_dialog'] ) && 'instance' === sanitize_key( wp_unslash( $_GET['eorb_dialog'] ) );

		if ( null === $state['kind'] && null === $state['restored'] && ! $state['openDialog'] ) {
			return null;
		}

		return $state;
	}

	/**
	 * Remember the alert and the toast were shown, so later pages don't repeat them.
	 *
	 * @param array<string, mixed> $state The state.
	 */
	private function remember_seen( array $state ): void {
		$user_id = get_current_user_id();
		$meta    = self::meta( $user_id );
		$changed = false;
		if ( ! empty( $state['first'] ) && isset( $state['since'] ) ) {
			$meta['alerted'] = $state['since'];
			$changed         = true;
		}
		if ( null !== $state['restored'] ) {
			$meta['restored'] = time();
			$changed          = true;
		}
		if ( $changed ) {
			update_user_meta( $user_id, self::DISMISSED_META, $meta );
		}
	}

	/**
	 * The user's dismissals.
	 *
	 * @param int $user_id User.
	 * @return array<string, mixed>
	 */
	private static function meta( int $user_id ): array {
		$meta = get_user_meta( $user_id, self::DISMISSED_META, true );
		if ( is_string( $meta ) && '' !== $meta ) {
			$meta = json_decode( $meta, true );
		}

		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * The banner before JavaScript: Orbit UI's Banner markup, in a labelled region.
	 *
	 * @param array<string, mixed> $banner `{kind, text, button, first}`.
	 */
	private static function fallback( array $banner ): string {
		$kind   = (string) $banner['kind'];
		$id     = 'eo-instance-banner-text';
		$role   = 'error' === $kind && ! empty( $banner['first'] ) ? ' role="alert"' : '';
		$button = '';
		if ( is_string( $banner['button'] ) ) {
			$button = sprintf(
				'<div class="eo-banner__actions"><a class="eo-button eo-button--%1$s eo-button--sm" href="%2$s"><span class="eo-button__label">%3$s</span></a></div>',
				'error' === $kind ? 'primary' : 'secondary',
				esc_url( add_query_arg( 'eorb_dialog', 'instance' ) ),
				esc_html( $banner['button'] )
			);
		}

		return sprintf(
			'<section class="eo-banner-region" aria-labelledby="%1$s"><div class="eo-banner eo-banner--%2$s eo-banner--page"%3$s><span class="eo-glyph eo-glyph--%2$s eo-banner__glyph" aria-hidden="true"><span class="eo-glyph__mark">%4$s</span></span><div class="eo-banner__body" id="%1$s"><div class="eo-banner__text"><p>%5$s</p></div></div>%6$s</div></section>',
			esc_attr( $id ),
			esc_attr( $kind ),
			$role, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute.
			'info' === $kind ? 'i' : '!',
			esc_html( (string) $banner['text'] ),
			$button // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		);
	}
}
