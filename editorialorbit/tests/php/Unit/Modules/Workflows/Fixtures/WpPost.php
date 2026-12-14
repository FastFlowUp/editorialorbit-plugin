<?php
/**
 * A minimal WP_Post for the unit suite, loaded only when WordPress's isn't.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Squiz.Commenting.VariableComment.Missing -- stands in for the core class.

/**
 * The fields the publish gate reads.
 */
#[AllowDynamicProperties]
final class WP_Post {

	public $ID          = 0;
	public $post_type   = 'post';
	public $post_status = 'draft';
	public $post_author = 0;

	/**
	 * Build from fields.
	 *
	 * @param object $post Fields.
	 */
	public function __construct( $post ) {
		foreach ( get_object_vars( $post ) as $key => $value ) {
			$this->$key = $value;
		}
	}
}
