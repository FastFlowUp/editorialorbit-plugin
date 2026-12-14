<?php
/**
 * The Campaigns screens: the list (SCR-PLAN-07) and the campaign page (SCR-PLAN-08).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Admin;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignLabels;

defined( 'ABSPATH' ) || exit;

/**
 * The free plugin owns the menu item and the page (`admin.php?page=eorb-campaigns`, shown only
 * while `plan_pro` is on) and prints the mount node with its boot data. This class loads Pro's
 * bundle into it: `campaign-detail` when the URL has `campaign={id}`, else `campaigns`.
 *
 * The bundle also gets `window.editorialOrbitCampaigns` with the label types that apply to
 * campaigns (for the form). Built only on this screen, inside `admin_enqueue_scripts`.
 *
 * On the free Plan page (`admin.php?page=eorb-plan`) it loads `campaign-hierarchy`, which
 * fills the List's "Show campaign hierarchy" slot (M1-T103, EO-PLAN-026;
 * `window.editorialOrbit.plan.registerListHierarchy`, plan/views/list/hierarchy-slot.js).
 */
final class CampaignScreens {

	public const PAGE = 'eorb-campaigns';

	public const LIST_ENTRY = 'campaigns';

	public const DETAIL_ENTRY = 'campaign-detail';

	public const HIERARCHY_ENTRY = 'campaign-hierarchy';

	public const PLAN_PAGE = 'eorb-plan';

	/**
	 * Labels on campaigns.
	 *
	 * @var CampaignLabels
	 */
	private CampaignLabels $labels;

	/**
	 * Build the loader.
	 *
	 * @param CampaignLabels $labels Labels on campaigns.
	 */
	public function __construct( CampaignLabels $labels ) {
		$this->labels = $labels;
	}

	/**
	 * The entry for the current request, or '' when this isn't the Campaigns screen.
	 *
	 * @param array<string, mixed> $query The query string (`$_GET`).
	 */
	public static function entry_for( array $query ): string {
		$page = isset( $query['page'] ) && is_string( $query['page'] ) ? sanitize_key( $query['page'] ) : '';
		if ( self::PAGE !== $page ) {
			return '';
		}

		$campaign = isset( $query['campaign'] ) && is_scalar( $query['campaign'] ) ? absint( $query['campaign'] ) : 0;

		return $campaign > 0 ? self::DETAIL_ENTRY : self::LIST_ENTRY;
	}

	/**
	 * The Pro entry for the free Plan page, or '' elsewhere.
	 *
	 * @param array<string, mixed> $query The query string (`$_GET`).
	 */
	public static function plan_entry_for( array $query ): string {
		$page = isset( $query['page'] ) && is_string( $query['page'] ) ? sanitize_key( $query['page'] ) : '';

		return self::PLAN_PAGE === $page ? self::HIERARCHY_ENTRY : '';
	}

	/**
	 * `admin_enqueue_scripts`: the screen's bundle and its styles.
	 */
	public function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which screen to load.
		$query = wp_unslash( $_GET );
		$entry = self::entry_for( $query );
		$entry = '' === $entry ? self::plan_entry_for( $query ) : $entry;
		if ( '' === $entry || ! current_user_can( 'eorb_view_plan' ) || ! defined( 'EORB_PATH' ) || ! defined( 'EORB_FILE' ) ) {
			return;
		}

		$dir        = EORB_PATH . 'build/';
		$asset_file = $dir . $entry . '.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}

		$asset  = require $asset_file;
		$deps   = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$ver    = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION;
		$url    = plugins_url( 'build/', EORB_FILE );
		$handle = 'editorialorbit-' . $entry;

		wp_enqueue_script( $handle, $url . $entry . '.js', $deps, $ver, array( 'in_footer' => true ) );
		wp_set_script_translations( $handle, 'editorialorbit', EORB_PATH . 'languages' );
		AssetLoader::translate_chunks( $handle, is_array( $asset ) ? $asset : array(), 'editorialorbit', EORB_PATH . 'languages' );
		if ( self::HIERARCHY_ENTRY === $entry ) {
			$this->enqueue_styles( $dir, $url, $entry, $handle, $deps, $ver );
			return;
		}
		$data = array( 'labelTypes' => $this->labels->form_types() );
		if ( self::DETAIL_ENTRY === $entry ) {
			// The Files panel checks size before uploading (EO-PLAN-028); the route checks again.
			$can_upload      = current_user_can( 'eorb_manage_campaigns' ) && current_user_can( 'upload_files' );
			$data['uploads'] = array(
				'max_size'   => wp_max_upload_size(),
				'can_upload' => $can_upload,
			);
			if ( $can_upload ) {
				wp_enqueue_media(); // "Add from Media Library".
			}
			if ( current_user_can( 'eorb_manage_campaigns' ) ) {
				// The Members dialog offers roles as members (EO-PLAN-024).
				$data['roles'] = array();
				foreach ( wp_roles()->get_names() as $slug => $name ) {
					$data['roles'][] = array(
						'slug' => (string) $slug,
						'name' => translate_user_role( (string) $name ),
					);
				}
			}
		}
		wp_add_inline_script(
			$handle,
			'window.editorialOrbitCampaigns = ' . wp_json_encode( $data ) . ';',
			'before'
		);

		$this->enqueue_styles( $dir, $url, $entry, $handle, $deps, $ver );
	}

	/**
	 * The bundle's stylesheet and those of the Orbit UI chunks it needs.
	 *
	 * @param string       $dir    Build folder path.
	 * @param string       $url    Build folder URL.
	 * @param string       $entry  Entry.
	 * @param string       $handle Script handle.
	 * @param array<mixed> $deps   Script dependencies.
	 * @param string       $ver    Version.
	 */
	private function enqueue_styles( string $dir, string $url, string $entry, string $handle, array $deps, string $ver ): void {
		// WordPress doesn't enqueue a script dependency's stylesheet: add the chunks' styles.
		foreach ( $deps as $dep ) {
			if ( is_string( $dep ) && 0 === strpos( $dep, 'editorialorbit-ui' ) && wp_style_is( $dep, 'registered' ) ) {
				wp_enqueue_style( $dep );
			}
		}

		if ( is_readable( $dir . $entry . '.css' ) ) {
			wp_enqueue_style( $handle, $url . $entry . '.css', wp_style_is( 'editorialorbit-ui', 'registered' ) ? array( 'editorialorbit-ui' ) : array(), $ver );
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}
	}
}
