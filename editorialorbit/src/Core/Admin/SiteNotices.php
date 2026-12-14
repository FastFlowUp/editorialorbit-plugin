<?php
/**
 * Notices from WordPress and other plugins on EditorialOrbit screens (R280).
 *
 * Core prints `admin_notices` above every admin page. On our screens they are kept,
 * not hidden: they're collected and shown in one quiet "Notices" disclosure above the
 * page header, closed by default and open when any of them is an error.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the notices printed on an EditorialOrbit screen and renders them folded.
 */
final class SiteNotices {

	/**
	 * Notice markup collected on this request.
	 *
	 * @var string
	 */
	private string $html = '';

	/**
	 * Page banners collected on this request: printed above the fold, never inside it
	 * (SCR-CORE-06: one page banner, e.g. "This site's address changed").
	 *
	 * @var string
	 */
	private string $page_banners = '';

	/**
	 * Whether output is being collected.
	 *
	 * @var bool
	 */
	private bool $collecting = false;

	/**
	 * Start collecting on this screen's request (called from its `load-` hook).
	 */
	public function collect(): void {
		if ( false !== has_action( 'admin_notices', array( $this, 'start' ) ) ) {
			return;
		}

		add_action( 'admin_notices', array( $this, 'start' ), PHP_INT_MIN );
		add_action( 'all_admin_notices', array( $this, 'stop' ), PHP_INT_MAX );
		add_action( 'admin_footer', array( $this, 'release' ), PHP_INT_MIN );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_styles' ), 20 );
	}

	/**
	 * `admin_notices` (first): buffer what the notice hooks print.
	 */
	public function start(): void {
		if ( $this->collecting ) {
			return;
		}

		$this->collecting = true;
		ob_start();
	}

	/**
	 * `all_admin_notices` (last): keep the buffered notices for the screen to print.
	 */
	public function stop(): void {
		if ( ! $this->collecting ) {
			return;
		}

		$this->collecting = false;
		$html             = (string) ob_get_clean();

		$this->page_banners .= implode( '', self::page_banners( $html ) );
		$this->html         .= (string) preg_replace( self::PAGE_BANNER, '', $html );
	}

	/**
	 * Markers around a page banner a plugin area prints on `admin_notices`.
	 */
	private const PAGE_BANNER = '/<!--eorb-page-banner-->.*?<!--\/eorb-page-banner-->/s';

	/**
	 * The page banners in some notice markup.
	 *
	 * @param string $html Notice markup.
	 * @return list<string>
	 */
	public static function page_banners( string $html ): array {
		return preg_match_all( self::PAGE_BANNER, $html, $matches ) ? array_values( $matches[0] ) : array();
	}

	/**
	 * `admin_footer` (first): if `all_admin_notices` never ran, print what was buffered
	 * as it is, so no notice is lost and no output buffer is left open.
	 */
	public function release(): void {
		if ( ! $this->collecting ) {
			return;
		}

		$this->collecting = false;
		ob_end_flush();
	}

	/**
	 * How many visible notices were collected.
	 *
	 * @param string $html Notice markup.
	 */
	public static function count( string $html ): int {
		$count = preg_match_all( '/<div\b[^>]*\bclass\s*=\s*(["\'])([^"\']*)\1/i', $html, $matches );
		if ( ! $count ) {
			return 0;
		}

		$visible = 0;
		foreach ( $matches[2] as $classes ) {
			$list = preg_split( '/\s+/', strtolower( trim( $classes ) ) );
			$list = is_array( $list ) ? $list : array();
			if ( array() === array_intersect( $list, array( 'notice', 'updated', 'error', 'update-nag' ) ) ) {
				continue;
			}
			if ( in_array( 'hidden', $list, true ) || in_array( 'inline', $list, true ) ) {
				continue;
			}
			++$visible;
		}

		return $visible;
	}

	/**
	 * Whether any collected notice is an error, which keeps the disclosure open.
	 *
	 * @param string $html Notice markup.
	 */
	public static function has_error( string $html ): bool {
		return 1 === preg_match( '/class\s*=\s*(["\'])[^"\']*\b(notice-error|error)\b[^"\']*\1/i', $html );
	}

	/**
	 * The disclosure markup, or the notices unchanged when none of them is a visible
	 * notice (so nothing a plugin printed is ever lost).
	 */
	public function render(): string {
		$html = $this->html;
		if ( '' === trim( $html ) ) {
			return $this->page_banners;
		}

		$count = self::count( $html );
		if ( 0 === $count ) {
			return $this->page_banners . $html;
		}

		return $this->page_banners . sprintf(
			'<details class="eo-site-notices"%1$s><summary class="eo-site-notices__summary"><span class="eo-site-notices__label">%2$s</span><span class="eo-site-notices__count">%3$s</span></summary><div class="eo-site-notices__body"><hr class="wp-header-end" />%4$s</div></details>',
			self::has_error( $html ) ? ' open' : '',
			esc_html__( 'Notices from WordPress and other plugins', 'editorialorbit' ),
			esc_html( number_format_i18n( $count ) ),
			$html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- notice markup printed by core and plugins on their own hooks, passed through unchanged.
		);
	}

	/**
	 * `admin_enqueue_scripts`: the disclosure's few styles, on Orbit UI's stylesheet.
	 */
	public function enqueue_styles(): void {
		wp_add_inline_style( AssetLoader::UI_HANDLE, self::css() );
	}

	/**
	 * The disclosure's styles: a quiet 13px line on the canvas, notices below it.
	 */
	public static function css(): string {
		return '.eo-screen>.eo-site-notices{margin:16px 0 0;font-family:var(--eo-font-family-sans,sans-serif)}'
			. '.eo-site-notices__summary{display:inline-flex;gap:8px;align-items:center;min-height:28px;margin-inline-start:-8px;padding:0 10px 0 8px;border-radius:8px;color:var(--eo-color-ink-2,#566881);font-size:13px;line-height:1.5;cursor:pointer;list-style:none}'
			. '.eo-site-notices__summary::-webkit-details-marker{display:none}'
			. '.eo-site-notices__summary::before{content:"";width:6px;height:6px;margin:0 2px;border-right:1.5px solid currentColor;border-bottom:1.5px solid currentColor;transform:rotate(-45deg);transition:transform .15s ease}'
			. '.eo-site-notices[open]>.eo-site-notices__summary::before{transform:rotate(45deg)}'
			. '.eo-site-notices__summary:hover{background:var(--eo-color-surface-2,#F3F4F6);color:var(--eo-color-ink,#0F172A)}'
			. '.eo-site-notices__summary:focus-visible{outline:2px solid var(--eo-focus-color,#6D3FD6);outline-offset:2px}'
			. '.eo-site-notices__count{min-width:18px;padding:0 6px;border-radius:999px;background:var(--eo-color-surface-2,#F3F4F6);color:var(--eo-color-ink-2,#566881);font-size:12px;font-weight:500;line-height:18px;text-align:center;font-variant-numeric:tabular-nums}'
			. '.eo-site-notices__summary:hover .eo-site-notices__count{background:#fff}'
			. '.eo-site-notices__body{padding:4px 0 0}'
			. '.eo-site-notices__body>.wp-header-end{display:none}'
			. '.eo-site-notices__body :is(.notice,.updated,.error,.update-nag){box-sizing:border-box;margin:8px 0 0;padding:8px 16px;border:1px solid var(--eo-color-notice-info-border,#D9E1EC);border-radius:10px;background:var(--eo-color-notice-info-bg,#F2F5F9);box-shadow:none;color:var(--eo-color-ink,#0F172A);font-size:13px}'
			. '.eo-site-notices__body :is(.notice-warning,.update-nag){border-color:var(--eo-color-notice-warning-border,#F1DFB6);background:var(--eo-color-notice-warning-bg,#FBF5E8)}'
			. '.eo-site-notices__body :is(.notice-error,.error){border-color:var(--eo-color-notice-error-border,#F2CDC7);background:var(--eo-color-notice-error-bg,#FBEFED)}'
			. '.eo-site-notices__body :is(.notice-success,.updated){border-color:var(--eo-color-notice-success-border,#CDE7D8);background:var(--eo-color-notice-success-bg,#EEF7F2)}'
			. '.eo-site-notices__body :is(.notice,.updated,.error) p{margin:4px 0;padding:0;font-size:13px;line-height:1.5}'
			. '.eo-site-notices__body .notice-dismiss{top:50%;transform:translateY(-50%)}'
			. '@media (prefers-reduced-motion:reduce){.eo-site-notices__summary::before{transition:none}}';
	}
}
