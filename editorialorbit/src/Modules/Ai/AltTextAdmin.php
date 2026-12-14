<?php
/**
 * Alt text in wp-admin (EO-AI-005, SCR-AI-02): "Suggest alt text" in the attachment details,
 * the Media bulk action and Media › Alt text suggestions.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai;

use Closure;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Modules\Ai\Jobs\AltTextBatchJob;
use EditorialOrbit\Modules\Governance\BrandRules\BrandRulesServiceProvider;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * - Attachment details (the Media modal and the edit screen) get a **Suggest alt text** button
 *   under the alt text field; the suggestion lands in the field and is saved only when the
 *   person saves (TC-AI-005b). Disabled with "Your selected model can't read images" when the
 *   model can't (TC-AI-005i).
 * - Media › Library (list view) gets the bulk action **Suggest alt text** (1–50 images, 5 per
 *   job); the notice links to the review page.
 * - **Media › Alt text suggestions** (`upload.php?page=eorb-alt-text`) lists the pending ones
 *   with Accept (edited or not), Reject and Retry (SCR-AI-02, R473).
 */
final class AltTextAdmin {

	public const PAGE   = 'eorb-alt-text';
	public const ACTION = 'eorb_ai_alt_text';

	/**
	 * Build it.
	 *
	 * @param Closure $supports `fn(): bool` the chosen model reads images.
	 * @param Closure $assets   `fn(): ?AssetLoader`.
	 * @param Closure $jobs     `fn(): ?JobScheduler`.
	 * @phpstan-param Closure(): bool $supports
	 * @phpstan-param Closure(): ?AssetLoader $assets
	 * @phpstan-param Closure(): ?JobScheduler $jobs
	 */
	public function __construct( private Closure $supports, private Closure $assets, private Closure $jobs ) {
	}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'attachment_fields_to_edit', array( $this, 'field' ), 20, 2 );
		add_filter( 'bulk_actions-upload', array( $this, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_notices', array( $this, 'bulk_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 30 );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue_media' ) );
	}

	/**
	 * `attachment_fields_to_edit`: the button under the alt text field.
	 *
	 * @param mixed $fields Fields.
	 * @param mixed $post   Attachment.
	 * @return mixed
	 */
	public function field( $fields, $post ) {
		if ( ! is_array( $fields ) || ! $post instanceof WP_Post || ! wp_attachment_is_image( $post ) || ! current_user_can( 'eorb_use_ai' ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $fields;
		}
		$ok = ( $this->supports )();

		$fields['eorb_ai_alt'] = array(
			'label' => '',
			'input' => 'html',
			'html'  => sprintf(
				'<button type="button" class="button eo-ai-alt-suggest" data-attachment="%1$d"%2$s>%3$s</button> <span class="eo-ai-alt-status" aria-live="polite">%4$s</span>',
				(int) $post->ID,
				$ok ? '' : ' disabled',
				esc_html__( 'Suggest alt text', 'editorialorbit' ),
				$ok ? '' : esc_html__( 'Your selected model can\'t read images', 'editorialorbit' )
			),
		);

		return $fields;
	}

	/**
	 * `bulk_actions-upload`.
	 *
	 * @param mixed $actions Actions.
	 * @return mixed
	 */
	public function bulk_actions( $actions ) {
		if ( is_array( $actions ) && current_user_can( 'eorb_use_ai' ) && ( $this->supports )() ) {
			$actions[ self::ACTION ] = __( 'Suggest alt text', 'editorialorbit' );
		}

		return $actions;
	}

	/**
	 * `handle_bulk_actions-upload`: queue 5 images per job.
	 *
	 * @param mixed $redirect Redirect URL.
	 * @param mixed $action   Action.
	 * @param mixed $ids      Attachment IDs.
	 * @return mixed
	 */
	public function handle_bulk( $redirect, $action, $ids ) {
		if ( self::ACTION !== $action || ! is_string( $redirect ) || ! current_user_can( 'eorb_use_ai' ) ) {
			return $redirect;
		}
		$jobs = ( $this->jobs )();
		$ids  = array_values( array_filter( array_map( 'intval', (array) $ids ), static fn( int $id ): bool => current_user_can( 'edit_post', $id ) && wp_attachment_is_image( $id ) ) );
		if ( null === $jobs || array() === $ids || count( $ids ) > 50 || ! ( $this->supports )() ) {
			return add_query_arg( 'eorb_alt_queued', 'refused', $redirect );
		}
		AltTextBatchJob::start( get_current_user_id(), count( $ids ) );
		foreach ( array_chunk( $ids, AltTextBatchJob::BATCH ) as $chunk ) {
			$jobs->schedule_single(
				time(),
				AltTextBatchJob::HOOK,
				array(
					'ids'     => $chunk,
					'user_id' => get_current_user_id(),
				),
				'ai',
				false
			);
		}

		return add_query_arg( 'eorb_alt_queued', count( $ids ), $redirect );
	}

	/**
	 * After the bulk action.
	 */
	public function bulk_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display flag set by our redirect.
		$queued = isset( $_GET['eorb_alt_queued'] ) ? sanitize_key( wp_unslash( $_GET['eorb_alt_queued'] ) ) : '';
		if ( '' === $queued ) {
			return;
		}
		if ( 'refused' === $queued ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html__( 'Select 1 to 50 images. Alt text suggestions need a model that reads images.', 'editorialorbit' ) );
			return;
		}
		printf(
			'<div class="notice notice-success is-dismissible"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of images. */
					_n( 'Suggesting alt text for %d image.', 'Suggesting alt text for %d images.', (int) $queued, 'editorialorbit' ),
					(int) $queued
				)
			),
			esc_url( admin_url( 'upload.php?page=' . self::PAGE ) ),
			esc_html__( 'Review the suggestions', 'editorialorbit' )
		);
	}

	/**
	 * Media › Alt text suggestions.
	 */
	public function menu(): void {
		if ( ! current_user_can( 'eorb_use_ai' ) ) {
			return;
		}
		add_submenu_page(
			'upload.php',
			__( 'Alt text suggestions', 'editorialorbit' ),
			__( 'Alt text suggestions', 'editorialorbit' ),
			'eorb_use_ai',
			self::PAGE,
			static function (): void {
				echo '<div class="wrap"><div id="eo-ai-alt-review"></div></div>';
			}
		);
	}

	/**
	 * `admin_enqueue_scripts`: the review page, and the button on the edit screen and Media.
	 *
	 * @param mixed $hook Screen hook.
	 */
	public function enqueue( $hook ): void {
		if ( ! current_user_can( 'eorb_use_ai' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::PAGE === $page || in_array( $hook, array( 'upload.php', 'post.php' ), true ) ) {
			$this->load();
		}
	}

	/**
	 * `wp_enqueue_media`: the button in every Media modal.
	 */
	public function enqueue_media(): void {
		if ( current_user_can( 'eorb_use_ai' ) ) {
			$this->load();
		}
	}

	/**
	 * Enqueue the bundle once.
	 */
	private function load(): void {
		$assets = ( $this->assets )();
		if ( null === $assets || wp_script_is( 'editorialorbit-ai-alt-text', 'enqueued' ) ) {
			return;
		}
		BrandRulesServiceProvider::after( $assets, 'ai-alt-text', 'wp-api-fetch' );
		wp_add_inline_script(
			'editorialorbit-ai-alt-text',
			'window.eorbAiAlt = ' . wp_json_encode( array( 'supports' => ( $this->supports )() ) ) . ';',
			'before'
		);
	}
}
