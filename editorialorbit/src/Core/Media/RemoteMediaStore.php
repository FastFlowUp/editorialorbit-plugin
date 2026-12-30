<?php
/**
 * Temporary files for link previews: `uploads/editorialorbit/tmp/` (security.md §5b, jobs.md).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads land in `uploads/editorialorbit/tmp/{token}.part` and become `{token}.{ext}` once their type
 * is known. The folder holds a deny-all `.htaccess` and an empty `index.php`; tokens are 32
 * random letters and digits. What the preview found is kept in the transient
 * `eorb_remote_{token}` for 15 minutes; `eorb_remote_media_cleanup` deletes both, and the daily
 * `eorb_cleanup` deletes any file older than an hour.
 */
final class RemoteMediaStore {

	/**
	 * Folder name under uploads.
	 */
	public const FOLDER = 'editorialorbit/tmp';

	/**
	 * Transient prefix.
	 */
	public const TRANSIENT_PREFIX = 'eorb_remote_';

	/**
	 * How long a preview can be imported, in seconds.
	 */
	public const TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Files older than this are deleted by the daily sweep, in seconds.
	 */
	public const SWEEP_AGE = HOUR_IN_SECONDS;

	/**
	 * A new random token.
	 */
	public function new_token(): string {
		return wp_generate_password( 32, false, false );
	}

	/**
	 * Whether a value looks like a token (it is used in file names).
	 *
	 * @param mixed $token Value.
	 */
	public static function is_token( $token ): bool {
		return is_string( $token ) && 1 === preg_match( '/^[A-Za-z0-9]{32}$/', $token );
	}

	/**
	 * The folder, created with its deny files on first use.
	 *
	 * @return string Absolute path without a trailing slash, or '' when it can't be made.
	 */
	public function folder(): string {
		$uploads = wp_upload_dir( null, false );
		$base    = is_array( $uploads ) && empty( $uploads['error'] ) ? (string) $uploads['basedir'] : '';
		if ( '' === $base ) {
			return '';
		}

		$folder = wp_normalize_path( trailingslashit( $base ) . self::FOLDER );
		if ( ! is_dir( $folder ) && ! wp_mkdir_p( $folder ) ) {
			return '';
		}

		$deny = array(
			'.htaccess' => "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'index.php' => "<?php\n// Silence is golden.\n",
		);
		foreach ( $deny as $name => $body ) {
			if ( ! file_exists( $folder . '/' . $name ) ) {
				file_put_contents( $folder . '/' . $name, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a small file in our own folder.
			}
		}

		return $folder;
	}

	/**
	 * The download path of a token.
	 *
	 * @param string $token Token.
	 */
	public function part_path( string $token ): string {
		return $this->folder() . '/' . $token . '.part';
	}

	/**
	 * Keep what a preview found.
	 *
	 * @param string               $token Token.
	 * @param array<string, mixed> $data  `{user_id, file, mime, width, height, bytes, filename, host, source_url, expires}`.
	 */
	public function remember( string $token, array $data ): void {
		set_transient( self::TRANSIENT_PREFIX . $token, $data, self::TTL );
	}

	/**
	 * What a preview found, or null when it expired or was cleaned up.
	 *
	 * @param string $token Token.
	 * @return array<string, mixed>|null
	 */
	public function recall( string $token ): ?array {
		if ( ! self::is_token( $token ) ) {
			return null;
		}

		$data = get_transient( self::TRANSIENT_PREFIX . $token );
		if ( ! is_array( $data ) || (int) ( $data['expires'] ?? 0 ) < time() ) {
			return null;
		}

		$file = (string) ( $data['file'] ?? '' );
		if ( '' === $file || ! is_file( $file ) || ! str_starts_with( wp_normalize_path( $file ), $this->folder() . '/' ) ) {
			return null;
		}

		return $data;
	}

	/**
	 * Delete a token's files and transient. Safe to call when they are already gone.
	 *
	 * @param string $token Token.
	 */
	public function forget( string $token ): void {
		if ( ! self::is_token( $token ) ) {
			return;
		}

		delete_transient( self::TRANSIENT_PREFIX . $token );

		$folder = $this->folder();
		if ( '' === $folder ) {
			return;
		}

		foreach ( (array) glob( $folder . '/' . $token . '*' ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Delete a file of the folder (a failed download).
	 *
	 * @param string $file Absolute path.
	 */
	public function delete_file( string $file ): void {
		if ( '' !== $file && is_file( $file ) && str_starts_with( wp_normalize_path( $file ), $this->folder() . '/' ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * The daily sweep: delete files older than an hour, never the deny files.
	 *
	 * @param int|null $now Current Unix time (tests).
	 * @return int Files deleted.
	 */
	public function sweep( ?int $now = null ): int {
		$folder = $this->folder();
		if ( '' === $folder ) {
			return 0;
		}

		$now     = $now ?? time();
		$deleted = 0;
		foreach ( (array) glob( $folder . '/*' ) as $file ) {
			if ( ! is_string( $file ) || ! is_file( $file ) || in_array( basename( $file ), array( '.htaccess', 'index.php' ), true ) ) {
				continue;
			}
			$modified = (int) filemtime( $file );
			if ( $modified + self::SWEEP_AGE <= $now ) {
				wp_delete_file( $file );
				++$deleted;
			}
		}

		return $deleted;
	}
}
