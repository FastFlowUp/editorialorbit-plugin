<?php
/**
 * Shared set-up for the Library tests: the module loaded, roles installed, helpers for files.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Library;

use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Library\Folders\FolderService;
use EditorialOrbit\Modules\Library\Folders\FolderTaxonomy;
use EditorialOrbit\Modules\Library\LibraryServiceProvider;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * Base for the Library tests.
 */
abstract class LibraryTestCase extends RestTestCase {

	public function set_up(): void {
		global $wpdb;
		// Clean tables before the test's transaction (earlier runs may have committed rows).
		foreach ( array( 'assets_meta', 'collections', 'collection_items', 'asset_usage' ) as $table ) {
			$wpdb->query( 'TRUNCATE TABLE ' . $wpdb->prefix . 'eorb_' . $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- test set-up, before the test's transaction.
		}
		parent::set_up();

		$loaded = false;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof LibraryServiceProvider ) {
				$loaded = true;
			}
		}
		if ( ! $loaded ) {
			Plugin::instance()->add_provider( new LibraryServiceProvider() );
		}
		FolderTaxonomy::register();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * A user with a role, signed in.
	 *
	 * @param string $role Role.
	 */
	protected function sign_in( string $role ): int {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );

		return $user;
	}

	/**
	 * A service from the container.
	 *
	 * @template T of object
	 * @param string $id Class.
	 * @return T
	 */
	protected function get( string $id ) {
		return Plugin::instance()->container()->get( $id );
	}

	/**
	 * The folders service.
	 */
	protected function folders(): FolderService {
		return $this->get( FolderService::class );
	}

	/**
	 * The asset meta repository.
	 */
	protected function assets(): AssetMetaRepository {
		return $this->get( AssetMetaRepository::class );
	}

	/**
	 * An attachment row without a file.
	 *
	 * @param string $title Title.
	 */
	protected function attachment( string $title = 'dashboard-hero.png' ): int {
		return (int) self::factory()->attachment->create(
			array(
				'post_title'     => $title,
				'post_mime_type' => 'image/png',
				'file'           => $title,
			)
		);
	}

	/**
	 * A real uploaded image (a copy of canola.jpg).
	 *
	 * @param int $parent Parent post.
	 */
	protected function upload( int $parent = 0 ): int { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- descriptive parameter name.
		$copy = get_temp_dir() . 'eorb-lib-' . wp_generate_password( 6, false ) . '.jpg';
		copy( DIR_TESTDATA . '/images/canola.jpg', $copy );

		return (int) self::factory()->attachment->create_upload_object( $copy, $parent );
	}
}
