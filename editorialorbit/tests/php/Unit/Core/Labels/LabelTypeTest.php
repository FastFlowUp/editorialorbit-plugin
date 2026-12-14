<?php
/**
 * The label type value: rows, taxonomy names and object types.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Labels;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-SET-006.
 *
 * @covers \EditorialOrbit\Core\Labels\LabelType
 */
final class LabelTypeTest extends TestCase {

	/**
	 * A stored row becomes a typed label type; `task` and `campaign` aren't post types.
	 */
	public function test_from_row(): void {
		$type = LabelType::from_row(
			array(
				'id'                 => '4',
				'slug'               => 'audience',
				'name'               => 'Audience',
				'taxonomy'           => 'eorb_lbl_audience',
				'is_mapped'          => '0',
				'single_value'       => '1',
				'required'           => '1',
				'required_at_upload' => '0',
				'helper_text'        => 'Who it is for.',
				'object_types'       => '["post","attachment","task","campaign"]',
				'is_public'          => '0',
				'include_in_feeds'   => '1',
				'is_protected'       => '0',
				'show_by_default'    => '1',
				'position'           => '2',
				'deleted_at'         => null,
			)
		);

		$this->assertSame( 4, $type->id );
		$this->assertTrue( $type->show_by_default );
		$this->assertTrue( $type->single_value );
		$this->assertTrue( $type->include_in_feeds );
		$this->assertFalse( $type->is_public );
		$this->assertFalse( $type->is_deleted() );
		$this->assertSame( array( 'post', 'attachment' ), $type->post_types() );
		$this->assertTrue( $type->applies_to( 'task' ) );
		$this->assertFalse( $type->applies_to( 'page' ) );
	}

	/**
	 * Bad JSON in `object_types` reads as none.
	 */
	public function test_bad_object_types_read_as_empty(): void {
		$type = LabelType::from_row(
			array(
				'id'           => 1,
				'object_types' => '{oops',
				'deleted_at'   => '2026-12-04 10:00:00',
			)
		);

		$this->assertSame( array(), $type->object_types );
		$this->assertTrue( $type->is_deleted() );
		$this->assertFalse( $type->show_by_default, 'Rows from before schema version 2 read as off (R257).' );
	}

	/**
	 * Slugs of 1 to 23 lower-case letters, digits or underscores keep the taxonomy name
	 * within 32 characters (R70).
	 *
	 * @covers TC-SET-006d
	 */
	public function test_slug_rule_fits_the_taxonomy_limit(): void {
		$this->assertSame( 1, preg_match( LabelTypeRegistry::SLUG_PATTERN, 'content_pillar' ) );
		$this->assertSame( 0, preg_match( LabelTypeRegistry::SLUG_PATTERN, 'Pillar!' ) );
		$this->assertSame( 0, preg_match( LabelTypeRegistry::SLUG_PATTERN, '' ) );
		$this->assertSame( 0, preg_match( LabelTypeRegistry::SLUG_PATTERN, str_repeat( 'a', 24 ) ) );

		$longest = LabelType::taxonomy_for( str_repeat( 'a', 23 ) );
		$this->assertSame( 32, strlen( $longest ) );
	}
}
