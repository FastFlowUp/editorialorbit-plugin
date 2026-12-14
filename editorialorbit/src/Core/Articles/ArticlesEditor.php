<?php
/**
 * Related posts and the meaningful update where posts are edited (EO-CORE-023, EO-CORE-024).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Articles;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * - REST fields on every public post type in `wp/v2`: `eorb_updated_at` (read-only, ISO 8601
 *   UTC or null) and `eorb_meaningful_update` (write `true` with a save to stamp the post;
 *   always reads `false`), which the block editor's switch sends with Update.
 * - The block editor (any post opened in WordPress's editor, detached ones included): the
 *   `article-tools` script adds **Related posts** (picks) and the **Meaningful update** switch.
 * - The classic editor: a "Meaningful update" checkbox in the Publish box of published posts.
 */
class ArticlesEditor {

	public const ENTRY          = 'article-tools';
	public const FIELD_UPDATED  = 'eorb_updated_at';
	public const FIELD_MEANING  = 'eorb_meaningful_update';
	private const NONCE_ACTION  = 'eorb_meaningful_update';
	private const NONCE_FIELD   = 'eorb_meaningful_update_nonce';
	private const CLASSIC_FIELD = 'eorb_meaningful_update';

	/**
	 * Build the integration.
	 *
	 * @param UpdatedDate $updated Updated date.
	 * @param string      $root    Plugin folder, with a trailing slash.
	 * @param string      $url     Plugin URL, with a trailing slash.
	 */
	public function __construct( private UpdatedDate $updated, private string $root, private string $url ) {}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_fields' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor' ) );
		add_action( 'post_submitbox_misc_actions', array( $this, 'classic_checkbox' ) );
		add_action( 'save_post', array( $this, 'classic_save' ), 20, 2 );
	}

	/**
	 * Public post types (not attachments).
	 *
	 * @return list<string>
	 */
	public static function post_types(): array {
		return array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
	}

	/**
	 * `rest_api_init`: the two fields.
	 */
	public function register_fields(): void {
		$types = self::post_types();

		register_rest_field(
			$types,
			self::FIELD_UPDATED,
			array(
				'get_callback' => fn( array $post ): ?string => UpdatedDate::iso( $this->updated->stamped( (int) ( $post['id'] ?? 0 ) ) ),
				'schema'       => array(
					'description' => __( 'When the post was last marked as meaningfully updated (UTC), or null.', 'editorialorbit' ),
					'type'        => array( 'string', 'null' ),
					'format'      => 'date-time',
					'context'     => array( 'view', 'edit', 'embed' ),
					'readonly'    => true,
				),
			)
		);

		register_rest_field(
			$types,
			self::FIELD_MEANING,
			array(
				'get_callback'    => static fn(): bool => false,
				'update_callback' => function ( $value, $post ) {
					if ( true === $value && $post instanceof WP_Post && current_user_can( 'edit_post', $post->ID ) ) {
						$this->updated->stamp( $post->ID, get_current_user_id() );
					}
					return true;
				},
				'schema'          => array(
					'description' => __( 'Send true with a save to mark this update as meaningful; readers then see the new Updated date.', 'editorialorbit' ),
					'type'        => 'boolean',
					'context'     => array( 'edit' ),
				),
			)
		);
	}

	/**
	 * `enqueue_block_editor_assets`: the Related posts panel and the Meaningful update switch.
	 */
	public function enqueue_block_editor(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();
		if ( null === $screen || 'post' !== $screen->base || ! $post instanceof WP_Post || ! in_array( $post->post_type, self::post_types(), true ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		$asset_file = $this->root . 'build/' . self::ENTRY . '.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset  = require $asset_file;
		$asset  = is_array( $asset ) ? $asset : array();
		$handle = 'editorialorbit-' . self::ENTRY;

		wp_enqueue_script(
			$handle,
			$this->url . 'build/' . self::ENTRY . '.js',
			isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array(),
			isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION,
			true
		);
		wp_set_script_translations( $handle, 'editorialorbit', $this->root . 'languages' );
		wp_add_inline_script(
			$handle,
			'window.editorialOrbitArticleTools = ' . wp_json_encode(
				array(
					'postId'   => $post->ID,
					'maxPicks' => RelatedPosts::MAX_PICKS,
				)
			) . ';',
			'before'
		);
		if ( is_readable( $this->root . 'build/' . self::ENTRY . '.css' ) ) {
			wp_enqueue_style( $handle, $this->url . 'build/' . self::ENTRY . '.css', array(), isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : EORB_VERSION );
		}
	}

	/**
	 * `post_submitbox_misc_actions`: the checkbox on published posts (classic editor).
	 *
	 * @param mixed $post Post being edited.
	 */
	public function classic_checkbox( $post ): void {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! in_array( $post->post_type, self::post_types(), true ) ) {
			return;
		}
		$stamped = $this->updated->stamped( $post->ID );
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<div class="misc-pub-section eorb-meaningful-update"><label><input type="checkbox" name="' . esc_attr( self::CLASSIC_FIELD ) . '" value="1" /> ';
		echo esc_html__( 'Meaningful update', 'editorialorbit' ) . '</label>';
		echo '<p class="description">';
		if ( null !== $stamped ) {
			echo esc_html(
				sprintf(
					/* translators: %s: date of the last meaningful update. */
					__( 'Readers see the new date when you update. Last marked %s.', 'editorialorbit' ),
					(string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $stamped . ' UTC' ) )
				)
			);
		} else {
			echo esc_html__( 'Readers see the new date when you update. Leave off for typo fixes.', 'editorialorbit' );
		}
		echo '</p></div>';
	}

	/**
	 * `save_post` 20: stamp when the classic checkbox was ticked.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post.
	 */
	public function classic_save( $post_id, $post = null ): void {
		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a nonce, checked below.
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? wp_unslash( $_POST[ self::NONCE_FIELD ] ) : '';
		if ( ! is_string( $nonce ) || '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}
		if ( empty( $_POST[ self::CLASSIC_FIELD ] ) || ! current_user_can( 'edit_post', (int) $post_id ) ) {
			return;
		}

		$this->updated->stamp( (int) $post_id, get_current_user_id() );
	}
}
