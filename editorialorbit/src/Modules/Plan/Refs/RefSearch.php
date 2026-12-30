<?php
/**
 * Reference search in the admin bar (EO-PLAN-032, hooks.md `admin_bar_menu`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Refs;

use EditorialOrbit\Core\Admin\OwnScreens;
use EditorialOrbit\Core\Refs;
use WP_Admin_Bar;

defined( 'ABSPATH' ) || exit;

/**
 * Typing `TSK-41` (or `CPN-3`) and pressing Enter opens it:
 *
 * - In wp-admin, node `eo-ref-search` holds a small GET form to `admin-post.php?action=eorb_open_ref`,
 *   which redirects to the task or campaign page, or shows "No task or campaign TSK-999".
 *   It works without JavaScript.
 * - On the front end, WordPress's own admin bar search (`?s=TSK-41`) redirects the same way
 *   for signed-in users who can see the object; anything else stays a normal search.
 *
 * Opening a page changes nothing, so the form carries no nonce; every lookup checks the
 * user's capabilities (RefResolver).
 */
final class RefSearch {

	public const NODE_ID = 'eo-ref-search';

	public const ACTION = 'eorb_open_ref';

	/**
	 * The resolver.
	 *
	 * @var RefResolver
	 */
	private RefResolver $resolver;

	/**
	 * Build the search.
	 *
	 * @param RefResolver $resolver The resolver.
	 */
	public function __construct( RefResolver $resolver ) {
		$this->resolver = $resolver;
	}

	/**
	 * `admin_bar_menu` (82, left of "+ New" and the bell): the form, on EditorialOrbit screens only.
	 *
	 * @param WP_Admin_Bar $admin_bar The admin bar.
	 */
	public function add_node( WP_Admin_Bar $admin_bar ): void {
		if ( ! OwnScreens::current() || ! current_user_can( 'eorb_view_plan' ) ) {
			return;
		}

		$label = __( 'Open a task by its reference, such as TSK-41', 'editorialorbit' );
		$form  = '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="get" class="eo-ref-search" role="search">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />'
			. '<label class="screen-reader-text" for="eo-ref-search-input">' . esc_html( $label ) . '</label>'
			. '<input type="search" id="eo-ref-search-input" name="ref" class="eo-ref-search__input" placeholder="' . esc_attr__( 'TSK-…', 'editorialorbit' ) . '" title="' . esc_attr( $label ) . '" autocomplete="off" spellcheck="false" maxlength="24" />'
			. '</form>';

		$admin_bar->add_node(
			array(
				'id'     => self::NODE_ID,
				'parent' => 'top-secondary',
				'title'  => $form,
				'meta'   => array(
					'class'    => 'eo-ref-search-node',
					'tabindex' => -1,
				),
			)
		);
	}

	/**
	 * `admin_enqueue_scripts`: the form's few styles, on the admin bar's own stylesheet.
	 */
	public function enqueue_styles(): void {
		if ( ! OwnScreens::current() || ! is_admin_bar_showing() || ! current_user_can( 'eorb_view_plan' ) ) {
			return;
		}

		wp_add_inline_style(
			'admin-bar',
			'#wpadminbar .eo-ref-search-node,#wpadminbar .eo-ref-search-node:hover,#wpadminbar .eo-ref-search-node .ab-item,#wpadminbar .eo-ref-search-node:hover .ab-item{height:32px;padding:0 6px;background:transparent}'
			. '#wpadminbar .eo-ref-search{display:flex;align-items:center;height:32px}'
			. '#wpadminbar .eo-ref-search__input{box-sizing:border-box;width:96px;height:24px;min-height:0;margin:0;padding:0 8px;border:1px solid #DADCE2;border-bottom-color:#848E9E;border-radius:6px;background:#fff;box-shadow:none;color:inherit;font:12px/22px "JetBrains Mono",ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;text-transform:uppercase;transition:width .15s ease}'
			. '#wpadminbar .eo-ref-search__input::placeholder{color:#5F6E85;opacity:1;text-transform:none}'
			. '#wpadminbar .eo-ref-search__input:hover{border-color:#848E9E}'
			. '#wpadminbar .eo-ref-search__input:focus{width:132px;border-color:#6D3FD6;outline:2px solid #6D3FD6;outline-offset:1px}'
			. '@media (prefers-reduced-motion:reduce){#wpadminbar .eo-ref-search__input{transition:none}}'
			. '@media screen and (max-width:782px){#wpadminbar .eo-ref-search-node{display:none}}'
		);
	}

	/**
	 * Where a typed reference goes, or null when nothing matches.
	 *
	 * @param string $raw What was typed.
	 */
	public function target( string $raw ): ?string {
		$resolved = $this->resolver->resolve( $raw );

		return null === $resolved ? null : $resolved['url'];
	}

	/**
	 * `admin_post_eorb_open_ref`: open the reference, or say it wasn't found.
	 */
	public function open(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- opening a page changes nothing; RefResolver checks capabilities.
		$raw    = isset( $_GET['ref'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ref'] ) ) : '';
		$target = $this->target( $raw );

		if ( null !== $target ) {
			wp_safe_redirect( $target );
			exit;
		}

		wp_die(
			esc_html( RefResolver::not_found_message( '' === trim( $raw ) ? '—' : $raw ) ),
			esc_html__( 'Reference not found', 'editorialorbit' ),
			array(
				'response'  => 404,
				'back_link' => true,
			)
		);
	}

	/**
	 * `template_redirect`: a front-end search for a reference opens it (signed-in users only).
	 */
	public function front_search(): void {
		if ( ! is_search() || ! is_user_logged_in() ) {
			return;
		}

		$query = (string) get_search_query( false );
		if ( 1 !== preg_match( Refs::PATTERN, $query ) ) {
			return;
		}

		$target = $this->target( $query );
		if ( null !== $target ) {
			wp_safe_redirect( $target );
			exit;
		}
	}
}
