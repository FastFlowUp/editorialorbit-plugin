<?php
/**
 * Removes camera and location details from image files without re-encoding them (EO-IMG-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

defined( 'ABSPATH' ) || exit;

/**
 * Lossless, byte-level removal of EXIF, GPS, XMP, IPTC and text chunks from JPEG, PNG and WebP
 * files. The colour profile (JPEG APP2 ICC, PNG iCCP/sRGB, WebP ICCP) and the Adobe marker CMYK
 * files need are kept. A JPEG whose EXIF orientation isn't upright keeps a minimal EXIF block
 * with only the orientation, so a kept original still shows the right way up (images.md §4).
 *
 * Files WordPress makes with its image editor are already re-encoded (GD drops metadata;
 * `image_strip_meta` strips it with Imagick); this class handles the files that are copied
 * as uploaded: a main file that wasn't resized and the kept original.
 */
final class MetadataStripper {

	/**
	 * Strip one file in place. Returns whether it changed.
	 *
	 * @param string $path File path.
	 */
	public static function strip_file( string $path ): bool {
		if ( ! is_readable( $path ) || ! is_writable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- local upload, rewritten in place.
			return false;
		}

		$bytes = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$mime  = Capabilities::sniff_bytes( substr( $bytes, 0, 32 ) );

		switch ( $mime ) {
			case 'image/jpeg':
				$clean = self::strip_jpeg( $bytes );
				break;
			case 'image/png':
				$clean = self::strip_png( $bytes );
				break;
			case 'image/webp':
				$clean = self::strip_webp( $bytes );
				break;
			default:
				$clean = null;
		}

		if ( null === $clean || $clean === $bytes ) {
			return false;
		}

		return false !== file_put_contents( $path, $clean ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- rewriting an upload in place.
	}

	/**
	 * A JPEG without APP1 (EXIF, XMP), APP13 (IPTC) and comments. Null when it can't be parsed.
	 *
	 * @param string $bytes JPEG bytes.
	 */
	public static function strip_jpeg( string $bytes ): ?string {
		if ( ! str_starts_with( $bytes, "\xFF\xD8" ) ) {
			return null;
		}

		$length      = strlen( $bytes );
		$out         = "\xFF\xD8";
		$offset      = 2;
		$orientation = 1;
		$inserted    = false;

		while ( $offset + 4 <= $length ) {
			if ( "\xFF" !== $bytes[ $offset ] ) {
				return null;
			}
			$marker = ord( $bytes[ $offset + 1 ] );

			// Fill bytes.
			if ( 0xFF === $marker ) {
				++$offset;
				continue;
			}

			// Start of scan: the rest is image data.
			if ( 0xDA === $marker ) {
				if ( ! $inserted && 1 !== $orientation ) {
					$out .= self::orientation_segment( $orientation );
				}
				return $out . substr( $bytes, $offset );
			}

			// Markers without a length.
			if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				$out    .= substr( $bytes, $offset, 2 );
				$offset += 2;
				continue;
			}

			$segment_length = ( ord( $bytes[ $offset + 2 ] ) << 8 ) | ord( $bytes[ $offset + 3 ] );
			if ( $segment_length < 2 || $offset + 2 + $segment_length > $length ) {
				return null;
			}
			$segment = substr( $bytes, $offset, 2 + $segment_length );
			$offset += 2 + $segment_length;

			if ( 0xE1 === $marker ) {
				if ( str_starts_with( substr( $segment, 4 ), "Exif\x00" ) ) {
					$orientation = self::jpeg_orientation( substr( $segment, 10 ) );
				}
				continue;
			}
			if ( 0xED === $marker || 0xFE === $marker ) {
				continue;
			}

			// Keep the minimal orientation block right after APP0 or before the first other segment.
			if ( ! $inserted && 1 !== $orientation && 0xE0 !== $marker ) {
				$out     .= self::orientation_segment( $orientation );
				$inserted = true;
			}

			$out .= $segment;
		}

		return null;
	}

	/**
	 * The EXIF orientation (1–8) from a TIFF block, 1 when there is none.
	 *
	 * @param string $tiff TIFF header and IFDs.
	 */
	public static function jpeg_orientation( string $tiff ): int {
		if ( strlen( $tiff ) < 8 ) {
			return 1;
		}
		$order = substr( $tiff, 0, 2 );
		if ( 'II' !== $order && 'MM' !== $order ) {
			return 1;
		}
		$little = 'II' === $order;
		$u16    = static function ( int $at ) use ( $tiff, $little ): int {
			$pair = unpack( $little ? 'v' : 'n', substr( $tiff, $at, 2 ) );
			return is_array( $pair ) ? (int) $pair[1] : 0;
		};
		$u32    = static function ( int $at ) use ( $tiff, $little ): int {
			$quad = unpack( $little ? 'V' : 'N', substr( $tiff, $at, 4 ) );
			return is_array( $quad ) ? (int) $quad[1] : 0;
		};

		$ifd = $u32( 4 );
		if ( $ifd + 2 > strlen( $tiff ) ) {
			return 1;
		}
		$count = $u16( $ifd );
		for ( $i = 0; $i < $count; $i++ ) {
			$entry = $ifd + 2 + 12 * $i;
			if ( $entry + 12 > strlen( $tiff ) ) {
				break;
			}
			if ( 0x0112 === $u16( $entry ) ) {
				$value = $u16( $entry + 8 );
				return $value >= 1 && $value <= 8 ? $value : 1;
			}
		}

		return 1;
	}

	/**
	 * An APP1 segment with an EXIF block holding only the orientation tag.
	 *
	 * @param int $orientation 2–8.
	 */
	public static function orientation_segment( int $orientation ): string {
		$tiff = 'II' . pack( 'v', 42 ) . pack( 'V', 8 )
			. pack( 'v', 1 )
			. pack( 'v', 0x0112 ) . pack( 'v', 3 ) . pack( 'V', 1 ) . pack( 'v', $orientation ) . pack( 'v', 0 )
			. pack( 'V', 0 );
		$body = "Exif\x00\x00" . $tiff;

		return "\xFF\xE1" . pack( 'n', strlen( $body ) + 2 ) . $body;
	}

	/**
	 * A PNG without text, EXIF and time chunks. Null when it can't be parsed.
	 *
	 * @param string $bytes PNG bytes.
	 */
	public static function strip_png( string $bytes ): ?string {
		if ( ! str_starts_with( $bytes, "\x89PNG\r\n\x1a\n" ) ) {
			return null;
		}

		$drop   = array( 'tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME' );
		$out    = substr( $bytes, 0, 8 );
		$offset = 8;
		$length = strlen( $bytes );

		while ( $offset + 12 <= $length ) {
			$size = unpack( 'N', substr( $bytes, $offset, 4 ) );
			$size = is_array( $size ) ? (int) $size[1] : -1;
			if ( $size < 0 || $offset + 12 + $size > $length ) {
				return null;
			}
			$type    = substr( $bytes, $offset + 4, 4 );
			$chunk   = substr( $bytes, $offset, 12 + $size );
			$offset += 12 + $size;

			if ( ! in_array( $type, $drop, true ) ) {
				$out .= $chunk;
			}
			if ( 'IEND' === $type ) {
				return $out;
			}
		}

		return null;
	}

	/**
	 * A WebP without EXIF and XMP chunks. Null when it can't be parsed.
	 *
	 * @param string $bytes WebP bytes.
	 */
	public static function strip_webp( string $bytes ): ?string {
		if ( ! str_starts_with( $bytes, 'RIFF' ) || 'WEBP' !== substr( $bytes, 8, 4 ) ) {
			return null;
		}

		$body   = '';
		$offset = 12;
		$length = strlen( $bytes );

		while ( $offset + 8 <= $length ) {
			$type = substr( $bytes, $offset, 4 );
			$size = unpack( 'V', substr( $bytes, $offset + 4, 4 ) );
			$size = is_array( $size ) ? (int) $size[1] : -1;
			if ( $size < 0 || $offset + 8 + $size > $length ) {
				return null;
			}
			$padded  = $size + ( $size % 2 );
			$chunk   = substr( $bytes, $offset, 8 + $padded );
			$offset += 8 + $padded;

			if ( 'EXIF' === $type || 'XMP ' === $type ) {
				continue;
			}
			if ( 'VP8X' === $type && strlen( $chunk ) >= 9 ) {
				// Clear the EXIF (0x08) and XMP (0x04) flags.
				$chunk[8] = chr( ord( $chunk[8] ) & ~0x0C );
			}
			$body .= $chunk;
		}

		return 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body;
	}
}
