<?php
/**
 * The import folders under uploads (EO-IMP-008, IMP rule 6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Every run gets `uploads/editorialorbit/imports/{random 32}/`, holding the bundle, its
 * unpacked files, the run state and the reports. The `imports` folder and each run folder
 * carry an `index.php` and a deny-all `.htaccess`, so nothing in them is served: reports are
 * only streamed through `GET /import/{id}/report` (TC-IMP-008c).
 */
class ImportStorage {

	/**
	 * Folder under uploads.
	 */
	public const BASE = 'editorialorbit/imports';

	/**
	 * Deny-all rules for Apache (2.2 and 2.4).
	 */
	private const HTACCESS = "# EditorialOrbit import files are private.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";

	/**
	 * Base folder override (tests).
	 *
	 * @var string|null
	 */
	private ?string $base;

	/**
	 * Build the storage.
	 *
	 * @param string|null $base Absolute base folder; uploads/editorialorbit/imports when null.
	 */
	public function __construct( ?string $base = null ) {
		$this->base = null === $base ? null : rtrim( $base, '/\\' );
	}

	/**
	 * The base folder, created and protected.
	 *
	 * @throws RuntimeException When it can't be created.
	 */
	public function base(): string {
		if ( null === $this->base ) {
			$uploads    = wp_upload_dir( null, false );
			$this->base = rtrim( (string) $uploads['basedir'], '/\\' ) . '/' . self::BASE;
		}

		if ( ! is_dir( $this->base ) && ! wp_mkdir_p( $this->base ) ) {
			throw new RuntimeException( 'The import folder could not be created.' );
		}
		self::protect( $this->base ); // Only this folder: its parent also holds public Media Library files (MediaFolder).

		return $this->base;
	}

	/**
	 * Create a new run folder with a random 32-character name.
	 *
	 * @throws RuntimeException When it can't be created.
	 */
	public function create_run_dir(): string {
		$base = $this->base();
		do {
			$dir = $base . '/' . bin2hex( random_bytes( 16 ) );
		} while ( file_exists( $dir ) );

		if ( ! wp_mkdir_p( $dir ) ) {
			throw new RuntimeException( 'The import folder could not be created.' );
		}
		self::protect( $dir );

		return $dir;
	}

	/**
	 * Whether a path sits inside the import base folder (no traversal).
	 *
	 * @param string $path Absolute path.
	 */
	public function contains( string $path ): bool {
		$base = realpath( $this->base() );
		$real = realpath( $path );

		return false !== $base && false !== $real && ( $real === $base || str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) );
	}

	/**
	 * Add `index.php` and a deny-all `.htaccess` to a folder.
	 *
	 * @param string $dir Folder.
	 */
	public static function protect( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a guard file in our own folder.
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a guard file in our own folder.
			file_put_contents( $dir . '/.htaccess', self::HTACCESS );
		}
	}

	/**
	 * Delete a file or a folder with everything in it. Only inside the import base folder.
	 *
	 * @param string $path Path.
	 */
	public function delete( string $path ): void {
		if ( '' === $path || ! file_exists( $path ) || ! $this->contains( $path ) ) {
			return;
		}
		self::remove( $path );
	}

	/**
	 * Remove a path recursively (symlinks are unlinked, never followed).
	 *
	 * @param string $path Path.
	 */
	private static function remove( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			wp_delete_file( $path );
			// wp_delete_file() skips files it can't delete through the filter; unlink a link.
			if ( is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removing a link inside our own folder.
				unlink( $path );
			}
			return;
		}

		$entries = scandir( $path );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			self::remove( $path . '/' . $entry );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own temporary folder.
		rmdir( $path );
	}
}
