<?php
/**
 * The hidden folder taxonomy `eorb_folder` on attachments (EO-LIB-001, data-model.md §3.17).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Folders;

defined( 'ABSPATH' ) || exit;

/**
 * Hierarchical, one term per attachment, no core UI, in REST so the media modal can read it.
 * Terms stay in the database while Library is off (LIB rule 3).
 */
final class FolderTaxonomy {

	public const TAXONOMY = 'eorb_folder';

	/**
	 * Register the taxonomy (`init`).
	 */
	public static function register(): void {
		if ( taxonomy_exists( self::TAXONOMY ) ) {
			return;
		}

		register_taxonomy(
			self::TAXONOMY,
			array( 'attachment' ),
			array(
				'labels'                => array(
					'name'          => __( 'Folders', 'editorialorbit' ),
					'singular_name' => __( 'Folder', 'editorialorbit' ),
				),
				'public'                => false,
				'publicly_queryable'    => false,
				'hierarchical'          => true,
				'show_ui'               => false,
				'show_in_menu'          => false,
				'show_in_nav_menus'     => false,
				'show_tagcloud'         => false,
				'show_in_quick_edit'    => false,
				'show_admin_column'     => false,
				'show_in_rest'          => true,
				'query_var'             => false,
				'rewrite'               => false,
				// Attachments are `inherit`, so count every object, not only published ones.
				'update_count_callback' => '_update_generic_term_count',
				'capabilities'          => array(
					'manage_terms' => 'eorb_manage_library',
					'edit_terms'   => 'eorb_manage_library',
					'delete_terms' => 'eorb_manage_library',
					'assign_terms' => 'eorb_manage_library',
				),
			)
		);
	}
}
