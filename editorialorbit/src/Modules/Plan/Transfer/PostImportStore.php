<?php
/**
 * Where posts imports keep their file, settings and progress (EO-PLAN-042).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Transfer;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- files in our own uploads folder.

/**
 * Each import is one option, `eorb_post_import_<id>` (not autoloaded), and its files sit in
 * `uploads/editorialorbit/post-imports/` behind deny files under random names: the uploaded
 * CSV and the report. The list of imports is the option `eorb_post_imports` (newest first,
 * at most 20). Imports older than KEEP_DAYS are deleted by the daily cleanup.
 *
 * @phpstan-type ImportState array<string, mixed>
 */
final class PostImportStore {

	/**
	 * Option prefix of one import.
	 */
	private const PREFIX = 'eorb_post_import_';

	/**
	 * Option with the list of imports.
	 */
	public const INDEX = 'eorb_post_imports';

	/**
	 * Imports listed and kept.
	 */
	public const KEEP = 20;

	/**
	 * Days an import and its files are kept.
	 */
	public const KEEP_DAYS = 7;

	/**
	 * A new import ID.
	 */
	public function new_id(): string {
		return strtolower( wp_generate_password( 16, false ) );
	}

	/**
	 * Whether a string is an import ID.
	 *
	 * @param string $id ID.
	 */
	public static function is_id( string $id ): bool {
		return 1 === preg_match( '/^[a-z0-9]{16}$/', $id );
	}

	/**
	 * One import, or null.
	 *
	 * @param string $id Import ID.
	 * @return ImportState|null
	 */
	public function get( string $id ): ?array {
		if ( ! self::is_id( $id ) ) {
			return null;
		}
		$state = get_option( self::PREFIX . $id, null );

		return is_array( $state ) ? $state : null;
	}

	/**
	 * Save an import.
	 *
	 * @param array<string, mixed> $state Import.
	 */
	public function save( array $state ): void {
		$id = (string) $state['id'];
		if ( false === get_option( self::PREFIX . $id, false ) ) {
			add_option( self::PREFIX . $id, $state, '', false );
			$index = array_values( array_filter( (array) get_option( self::INDEX, array() ), 'is_string' ) );
			array_unshift( $index, $id );
			foreach ( array_slice( $index, self::KEEP ) as $old ) {
				$this->delete( (string) $old );
			}
			update_option( self::INDEX, array_slice( $index, 0, self::KEEP ), false );
			return;
		}
		update_option( self::PREFIX . $id, $state, false );
	}

	/**
	 * Delete an import and its files.
	 *
	 * @param string $id Import ID.
	 */
	public function delete( string $id ): void {
		$state = $this->get( $id );
		if ( null !== $state ) {
			foreach ( array( 'file', 'report' ) as $key ) {
				$path = $this->path( (string) ( $state[ $key ] ?? '' ) );
				if ( null !== $path && file_exists( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}
		delete_option( self::PREFIX . $id );
		delete_option( 'eorb_post_import_lock_' . $id );
		$index = array_values( array_diff( array_filter( (array) get_option( self::INDEX, array() ), 'is_string' ), array( $id ) ) );
		update_option( self::INDEX, $index, false );
	}

	/**
	 * The imports, newest first.
	 *
	 * @return list<ImportState>
	 */
	public function all(): array {
		$out = array();
		foreach ( (array) get_option( self::INDEX, array() ) as $id ) {
			$state = is_string( $id ) ? $this->get( $id ) : null;
			if ( null !== $state ) {
				$out[] = $state;
			}
		}

		return $out;
	}

	/**
	 * Delete imports older than KEEP_DAYS (part of `eorb_cleanup`).
	 *
	 * @return int Imports deleted.
	 */
	public function cleanup(): int {
		$deleted = 0;
		foreach ( $this->all() as $state ) {
			if ( (int) ( $state['created_at'] ?? 0 ) < time() - self::KEEP_DAYS * DAY_IN_SECONDS && ! in_array( $state['status'] ?? '', array( 'running', 'queued' ), true ) ) {
				$this->delete( (string) $state['id'] );
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Take a one-at-a-time lock for an import's batch (a lock older than 5 minutes is taken over).
	 *
	 * @param string $id Import ID.
	 */
	public function lock( string $id ): bool {
		$name = 'eorb_post_import_lock_' . $id;
		if ( add_option( $name, (string) time(), '', false ) ) {
			return true;
		}
		if ( time() - (int) get_option( $name, 0 ) < 300 ) {
			return false;
		}
		update_option( $name, (string) time(), false );

		return true;
	}

	/**
	 * Let go of the lock.
	 *
	 * @param string $id Import ID.
	 */
	public function unlock( string $id ): void {
		delete_option( 'eorb_post_import_lock_' . $id );
	}

	/**
	 * The folder, created with its deny files; null when uploads aren't writable.
	 */
	public function folder(): ?string {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}

		$folder = trailingslashit( (string) $uploads['basedir'] ) . 'editorialorbit/post-imports/';
		if ( ! is_dir( $folder ) && ! wp_mkdir_p( $folder ) ) {
			return null;
		}

		$deny = array(
			'index.php' => "<?php\n// Silence is golden.\n",
			'.htaccess' => "# Imports are read through the REST API only.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
		);
		foreach ( $deny as $name => $contents ) {
			if ( ! file_exists( $folder . $name ) ) {
				file_put_contents( $folder . $name, $contents );
			}
		}

		return $folder;
	}

	/**
	 * The absolute path of a stored file name, only inside the folder.
	 *
	 * @param string $name Stored file name.
	 */
	public function path( string $name ): ?string {
		$folder = $this->folder();
		if ( null === $folder || '' === $name || basename( $name ) !== $name || 1 !== preg_match( '/^[A-Za-z0-9]{32}\.csv$/', $name ) ) {
			return null;
		}

		return $folder . $name;
	}

	/**
	 * A new random file name.
	 */
	public static function random_name(): string {
		return wp_generate_password( 32, false ) . '.csv';
	}
}
