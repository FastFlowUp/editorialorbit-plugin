<?php
/**
 * Unpack a bundle safely (EO-IMP-001, TC-IMP-001g).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Bundle;

use ZipArchive;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Every entry is checked before anything is written: no `..`, no absolute paths, no
 * backslashes or drive letters, no symlinks, no encrypted entries, at most 65,535 entries
 * and a size limit for the unpacked files (filter `eorb_import_max_unpacked_bytes`). Files
 * are then written one by one under the target folder; `ZipArchive::extractTo()` is never used.
 */
class BundleReader {

	/**
	 * Most entries in a bundle.
	 */
	public const MAX_ENTRIES = 65535;

	/**
	 * Default limit for the unpacked size (4 GB).
	 */
	public const MAX_UNPACKED = 4294967296;

	/**
	 * Check a zip and unpack it into a folder.
	 *
	 * @param string $zip    The bundle.
	 * @param string $target Folder to unpack into (created).
	 * @throws BundleException When the zip is unsafe or unreadable; nothing is written then.
	 */
	public function unpack( string $zip, string $target ): void {
		if ( ! class_exists( ZipArchive::class ) ) {
			throw new BundleException( 'zip_unavailable', __( 'This server can\'t open zip files (the PHP zip extension is missing).', 'editorialorbit' ) );
		}

		$archive = new ZipArchive();
		if ( true !== $archive->open( $zip, ZipArchive::RDONLY ) ) {
			throw new BundleException( 'unsafe_zip', __( 'The bundle isn\'t a zip file we can read.', 'editorialorbit' ) );
		}

		try {
			$names = $this->check( $archive );
			$this->write( $archive, $names, $target );
		} finally {
			$archive->close();
		}
	}

	/**
	 * Check every entry. Returns entry index => safe relative name (files only).
	 *
	 * @param ZipArchive $archive Open zip.
	 * @return array<int, string>
	 * @throws BundleException When an entry is unsafe.
	 */
	public function check( ZipArchive $archive ): array {
		$count = $archive->numFiles; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property.
		if ( $count > self::MAX_ENTRIES ) {
			throw new BundleException( 'unsafe_zip', __( 'The bundle has too many files.', 'editorialorbit' ) );
		}

		/**
		 * Filters the largest unpacked size of an import bundle, in bytes.
		 *
		 * @param int $bytes Limit (4 GB).
		 */
		$limit = (int) apply_filters( 'eorb_import_max_unpacked_bytes', self::MAX_UNPACKED );
		$total = 0;
		$names = array();

		for ( $index = 0; $index < $count; $index++ ) {
			$stat = $archive->statIndex( $index, ZipArchive::FL_UNCHANGED );
			if ( false === $stat ) {
				throw new BundleException( 'unsafe_zip', __( 'The bundle has an entry we can\'t read.', 'editorialorbit' ) );
			}
			$name = (string) $stat['name'];

			$reason = self::unsafe_name( $name );
			if ( null !== $reason ) {
				/* translators: 1: file name inside the bundle, 2: why it was refused. */
				throw new BundleException( 'unsafe_zip', sprintf( __( 'The bundle was refused: %1$s (%2$s).', 'editorialorbit' ), self::printable( $name ), $reason ) );
			}

			if ( ! empty( $stat['encryption_method'] ) ) {
				/* translators: %s: file name inside the bundle. */
				throw new BundleException( 'unsafe_zip', sprintf( __( 'The bundle was refused: %s is encrypted.', 'editorialorbit' ), self::printable( $name ) ) );
			}

			$opsys = 0;
			$attr  = 0;
			if ( $archive->getExternalAttributesIndex( $index, $opsys, $attr, ZipArchive::FL_UNCHANGED ) && ZipArchive::OPSYS_UNIX === $opsys && 0120000 === ( ( $attr >> 16 ) & 0170000 ) ) {
				/* translators: %s: file name inside the bundle. */
				throw new BundleException( 'unsafe_zip', sprintf( __( 'The bundle was refused: %s is a symbolic link.', 'editorialorbit' ), self::printable( $name ) ) );
			}

			if ( str_ends_with( $name, '/' ) ) {
				continue;
			}

			$total += (int) $stat['size'];
			if ( $total > $limit ) {
				throw new BundleException( 'unsafe_zip', __( 'The bundle is too large to unpack on this site.', 'editorialorbit' ) );
			}
			$names[ $index ] = $name;
		}

		return $names;
	}

	/**
	 * Why an entry name is unsafe, or null when it's fine.
	 *
	 * @param string $name Entry name.
	 */
	public static function unsafe_name( string $name ): ?string {
		if ( '' === $name || str_contains( $name, "\0" ) ) {
			return __( 'empty or invalid name', 'editorialorbit' );
		}
		if ( str_contains( $name, '\\' ) ) {
			return __( 'backslash in the path', 'editorialorbit' );
		}
		if ( str_starts_with( $name, '/' ) || 1 === preg_match( '/^[A-Za-z]:/', $name ) ) {
			return __( 'absolute path', 'editorialorbit' );
		}
		foreach ( explode( '/', $name ) as $segment ) {
			if ( '..' === $segment ) {
				return __( 'path outside the bundle', 'editorialorbit' );
			}
		}

		return null;
	}

	/**
	 * Write the files.
	 *
	 * @param ZipArchive         $archive Open zip.
	 * @param array<int, string> $names   Index => relative name.
	 * @param string             $target  Folder.
	 * @throws BundleException When a file can't be written.
	 */
	private function write( ZipArchive $archive, array $names, string $target ): void {
		if ( ! is_dir( $target ) && ! wp_mkdir_p( $target ) ) {
			throw new BundleException( 'unpack_failed', __( 'The bundle couldn\'t be unpacked on this site.', 'editorialorbit' ) );
		}
		$root = realpath( $target );
		if ( false === $root ) {
			throw new BundleException( 'unpack_failed', __( 'The bundle couldn\'t be unpacked on this site.', 'editorialorbit' ) );
		}

		foreach ( $names as $name ) {
			$path = $root . '/' . $name;
			$dir  = dirname( $path );
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				throw new BundleException( 'unpack_failed', __( 'The bundle couldn\'t be unpacked on this site.', 'editorialorbit' ) );
			}
			$real_dir = realpath( $dir );
			if ( false === $real_dir || ( $real_dir !== $root && ! str_starts_with( $real_dir, $root . DIRECTORY_SEPARATOR ) ) ) {
				throw new BundleException( 'unsafe_zip', __( 'The bundle was refused: a path points outside the bundle.', 'editorialorbit' ) );
			}

			$in = $archive->getStream( $name );
			if ( false === $in ) {
				throw new BundleException( 'unpack_failed', __( 'The bundle couldn\'t be unpacked on this site.', 'editorialorbit' ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a large file into our own folder.
			$out = fopen( $path, 'wb' );
			if ( false === $out ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				throw new BundleException( 'unpack_failed', __( 'The bundle couldn\'t be unpacked on this site.', 'editorialorbit' ) );
			}
			try {
				stream_copy_to_stream( $in, $out );
			} finally {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
	}

	/**
	 * A name safe to show.
	 *
	 * @param string $name Entry name.
	 */
	private static function printable( string $name ): string {
		return (string) preg_replace( '/[^\x20-\x7E]/', '?', mb_substr( $name, 0, 120 ) );
	}
}
