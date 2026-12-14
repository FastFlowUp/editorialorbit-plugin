<?php
/**
 * Schema tests: the 46 free Stage 1 tables in dbDelta format.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Database;

use EditorialOrbit\Core\Database\Schema;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Unit-level checks behind TC-CORE-004 (the integration case reads the real tables).
 *
 * @covers TC-CORE-004
 */
final class SchemaTest extends TestCase {

	/**
	 * Data-model index #1–23 and #26–48, in order (R74).
	 */
	private const EXPECTED = array(
		'eorb_tasks',
		'eorb_task_campaigns',
		'eorb_campaigns',
		'eorb_workflows',
		'eorb_workflow_versions',
		'eorb_steps',
		'eorb_workflow_runs',
		'eorb_step_runs',
		'eorb_briefs',
		'eorb_comments',
		'eorb_activity',
		'eorb_saved_views',
		'eorb_label_types',
		'eorb_object_terms',
		'eorb_fields',
		'eorb_field_values',
		'eorb_assets_meta',
		'eorb_collections',
		'eorb_collection_items',
		'eorb_asset_usage',
		'eorb_metrics_daily',
		'eorb_ai_usage',
		'eorb_notifications',
		'eorb_import_runs',
		'eorb_import_map',
		'eorb_exports',
		'eorb_contents',
		'eorb_content_versions',
		'eorb_watchers',
		'eorb_task_links',
		'eorb_attachments',
		'eorb_templates',
		'eorb_preview_copies',
		'eorb_metrics_dims',
		'eorb_reports',
		'eorb_brand_terms',
		'eorb_integration_errors',
		'eorb_feeds',
		'eorb_teams',
		'eorb_team_members',
		'eorb_step_reviews',
		'eorb_check_results',
		'eorb_disclosure_rules',
		'eorb_ai_provenance',
		'eorb_content_decay',
		'eorb_auth_tokens',
	);

	public function test_schema_has_exactly_the_46_free_tables(): void {
		$this->assertSame( self::EXPECTED, Schema::table_names() );
		$this->assertCount( 46, Schema::tables( 'wp_', '' ) );
	}

	public function test_parked_intake_tables_are_not_created(): void {
		$this->assertNotContains( 'eorb_intake_forms', Schema::table_names() );
		$this->assertNotContains( 'eorb_intake_requests', Schema::table_names() );
	}

	public function test_prefix_and_charset_are_substituted(): void {
		$tables = Schema::tables( 'wp_3_', 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci' );

		$this->assertStringStartsWith( "CREATE TABLE wp_3_eorb_tasks (\n", $tables['eorb_tasks'] );
		$this->assertStringEndsWith( ') DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci', $tables['eorb_tasks'] );
		$this->assertStringNotContainsString( '{prefix}', implode( "\n", $tables ) );
		$this->assertStringNotContainsString( '{charset_collate}', implode( "\n", $tables ) );
	}

	/**
	 * Every table follows the dbDelta rules of data-model.md §1.
	 *
	 * @dataProvider statements
	 *
	 * @param string $name Table name.
	 * @param string $sql  CREATE TABLE statement.
	 */
	public function test_statement_follows_dbdelta_rules( string $name, string $sql ): void {
		$this->assertMatchesRegularExpression( '/^  PRIMARY KEY  \(/m', $sql, "$name: PRIMARY KEY needs two spaces" );
		$this->assertDoesNotMatchRegularExpression( '/FOREIGN KEY|\bINDEX\b|CURRENT_TIMESTAMP|\bjson\b/i', $sql, "$name: forbidden construct" );

		$columns = array();
		$lines   = explode( "\n", $sql );

		foreach ( array_slice( $lines, 1, -1 ) as $line ) {
			$line = trim( $line, " \t," );

			$this->assertStringNotContainsString( '`', $line, "$name: backtick" );

			if ( preg_match( '/^(?:PRIMARY KEY|UNIQUE KEY \S+|KEY \S+)\s+\(([^)]+)\)$/', $line, $key ) ) {
				$this->assertDoesNotMatchRegularExpression( '/^KEY usage /', $line, "$name: reserved key name (R75)" );
				foreach ( explode( ',', $key[1] ) as $column ) {
					$this->assertArrayHasKey( $column, $columns, "$name: key on unknown column $column" );

					if ( preg_match( '/^varchar\((\d+)\)/', $columns[ $column ], $size ) ) {
						$this->assertLessThanOrEqual( 191, (int) $size[1], "$name: indexed varchar $column longer than 191" );
					}
				}
				continue;
			}

			[ $column, $definition ] = explode( ' ', $line, 2 );
			$columns[ $column ]      = $definition;

			if ( str_ends_with( $column, '_id' ) && str_starts_with( $definition, 'bigint' ) ) {
				$this->assertStringStartsWith( 'bigint(20) unsigned', $definition, "$name.$column: IDs are bigint(20) unsigned" );
			}
		}
	}

	/**
	 * Every table, as data-provider rows.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function statements(): array {
		$rows = array();

		foreach ( Schema::tables( 'wp_', 'DEFAULT CHARACTER SET utf8mb4' ) as $name => $sql ) {
			$rows[ $name ] = array( $name, $sql );
		}

		return $rows;
	}

	public function test_locale_columns_are_in_the_initial_schema(): void {
		$tables = Schema::tables( 'wp_', '' );

		foreach ( array( 'eorb_tasks', 'eorb_contents' ) as $name ) {
			$this->assertStringContainsString( 'locale varchar(20) NULL DEFAULT NULL,', $tables[ $name ] );
			$this->assertStringContainsString( 'translation_group bigint(20) unsigned NULL DEFAULT NULL,', $tables[ $name ] );
		}

		$this->assertStringContainsString( 'KEY translation_group (translation_group)', $tables['eorb_tasks'] );
	}
}
