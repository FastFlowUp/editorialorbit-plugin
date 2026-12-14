<?php
/**
 * A QR code as inline SVG, drawn on the server (auth.md §5.1, EO-AUTH-016).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\TwoStep;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * A small QR encoder (ISO/IEC 18004) for the authenticator set-up: byte mode, error correction
 * level M, versions 1–20 (up to 666 bytes), the mask with the lowest penalty. Written for
 * EditorialOrbit (R500) so the key never leaves the site and no library is bundled; the drawing
 * follows the public algorithm (finder, timing and alignment patterns, Reed–Solomon over GF(256)
 * with 0x11D, BCH format and version bits).
 */
final class QrSvg {

	/**
	 * Level M blocks per version: [ecc codewords per block, [blocks, data codewords], …].
	 *
	 * @var array<int, array{0: int, 1: list<array{0: int, 1: int}>}>
	 */
	private const BLOCKS = array(
		1  => array( 10, array( array( 1, 16 ) ) ),
		2  => array( 16, array( array( 1, 28 ) ) ),
		3  => array( 26, array( array( 1, 44 ) ) ),
		4  => array( 18, array( array( 2, 32 ) ) ),
		5  => array( 24, array( array( 2, 43 ) ) ),
		6  => array( 16, array( array( 4, 27 ) ) ),
		7  => array( 18, array( array( 4, 31 ) ) ),
		8  => array( 22, array( array( 2, 38 ), array( 2, 39 ) ) ),
		9  => array( 22, array( array( 3, 36 ), array( 2, 37 ) ) ),
		10 => array( 26, array( array( 4, 43 ), array( 1, 44 ) ) ),
		11 => array( 30, array( array( 1, 50 ), array( 4, 51 ) ) ),
		12 => array( 22, array( array( 6, 36 ), array( 2, 37 ) ) ),
		13 => array( 22, array( array( 8, 37 ), array( 1, 38 ) ) ),
		14 => array( 24, array( array( 4, 40 ), array( 5, 41 ) ) ),
		15 => array( 24, array( array( 5, 41 ), array( 5, 42 ) ) ),
		16 => array( 28, array( array( 7, 45 ), array( 3, 46 ) ) ),
		17 => array( 28, array( array( 10, 46 ), array( 1, 47 ) ) ),
		18 => array( 26, array( array( 9, 43 ), array( 4, 44 ) ) ),
		19 => array( 26, array( array( 3, 44 ), array( 11, 45 ) ) ),
		20 => array( 26, array( array( 3, 41 ), array( 13, 42 ) ) ),
	);

	/**
	 * Modules: [y][x] => dark.
	 *
	 * @var array<int, array<int, bool>>
	 */
	private array $modules = array();

	/**
	 * Function-pattern modules: [y][x] => true.
	 *
	 * @var array<int, array<int, bool>>
	 */
	private array $function = array();

	/**
	 * Side length in modules.
	 *
	 * @var int
	 */
	private int $size = 0;

	/**
	 * The version used.
	 *
	 * @var int
	 */
	private int $version = 1;

	/**
	 * The mask used.
	 *
	 * @var int
	 */
	private int $mask = 0;

	/**
	 * Encode text.
	 *
	 * @param string   $text Bytes to encode.
	 * @param int|null $mask Force a mask 0–7 (tests); null picks the lowest penalty.
	 * @throws InvalidArgumentException When the text is too long.
	 */
	public function __construct( string $text, ?int $mask = null ) {
		$length  = strlen( $text );
		$version = 0;
		foreach ( self::BLOCKS as $candidate => $spec ) {
			if ( 4 + ( $candidate < 10 ? 8 : 16 ) + 8 * $length <= 8 * self::data_codewords( $candidate ) ) {
				$version = $candidate;
				break;
			}
		}
		if ( 0 === $version ) {
			throw new InvalidArgumentException( 'Text too long for a QR code.' );
		}

		$this->version = $version;
		$this->size    = $version * 4 + 17;
		$codewords     = $this->with_ecc( $this->data_bytes( $text ) );

		$this->reset();
		$this->draw_function_patterns();
		$this->draw_codewords( $codewords );

		if ( null === $mask ) {
			$best = PHP_INT_MAX;
			$base = $this->modules;
			$mask = 0;
			for ( $i = 0; $i < 8; $i++ ) {
				$this->modules = $base;
				$this->apply_mask( $i );
				$this->draw_format( $i );
				$penalty = $this->penalty();
				if ( $penalty < $best ) {
					$best = $penalty;
					$mask = $i;
				}
			}
			$this->modules = $base;
		}

		$this->mask = max( 0, min( 7, $mask ) );
		$this->apply_mask( $this->mask );
		$this->draw_format( $this->mask );
	}

	/**
	 * The version (1–20).
	 */
	public function version(): int {
		return $this->version;
	}

	/**
	 * The mask (0–7).
	 */
	public function mask(): int {
		return $this->mask;
	}

	/**
	 * The modules as rows of booleans (dark = true).
	 *
	 * @return list<list<bool>>
	 */
	public function matrix(): array {
		$rows = array();
		for ( $y = 0; $y < $this->size; $y++ ) {
			$row = array();
			for ( $x = 0; $x < $this->size; $x++ ) {
				$row[] = $this->modules[ $y ][ $x ];
			}
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Inline SVG with a 4-module quiet zone. The label is escaped.
	 *
	 * @param string $label Accessible name.
	 * @param int    $px    Width and height in pixels.
	 */
	public function svg( string $label, int $px = 176 ): string {
		$quiet = 4;
		$side  = $this->size + 2 * $quiet;
		$path  = '';
		for ( $y = 0; $y < $this->size; $y++ ) {
			for ( $x = 0; $x < $this->size; $x++ ) {
				if ( $this->modules[ $y ][ $x ] ) {
					$path .= 'M' . ( $x + $quiet ) . ',' . ( $y + $quiet ) . 'h1v1h-1z';
				}
			}
		}

		return sprintf(
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %1$d" width="%2$d" height="%2$d" role="img" aria-label="%3$s" shape-rendering="crispEdges"><rect width="%1$d" height="%1$d" fill="#fff"/><path fill="#111827" d="%4$s"/></svg>',
			$side,
			$px,
			htmlspecialchars( $label, ENT_QUOTES, 'UTF-8' ),
			$path
		);
	}

	/**
	 * Data codewords of a version at level M.
	 *
	 * @param int $version Version.
	 */
	public static function data_codewords( int $version ): int {
		$total = 0;
		foreach ( self::BLOCKS[ $version ][1] as $group ) {
			$total += $group[0] * $group[1];
		}

		return $total;
	}

	/**
	 * Every codeword (data and ecc) a version holds, from its module count.
	 *
	 * @param int $version Version.
	 */
	public static function raw_codewords( int $version ): int {
		$result = ( 16 * $version + 128 ) * $version + 64;
		if ( $version >= 2 ) {
			$align   = intdiv( $version, 7 ) + 2;
			$result -= ( 25 * $align - 10 ) * $align - 55;
			if ( $version >= 7 ) {
				$result -= 36;
			}
		}

		return intdiv( $result, 8 );
	}

	/**
	 * Every codeword in the table for a version (data plus ecc), to check the table.
	 *
	 * @param int $version Version.
	 */
	public static function table_codewords( int $version ): int {
		$blocks = 0;
		foreach ( self::BLOCKS[ $version ][1] as $group ) {
			$blocks += $group[0];
		}

		return self::data_codewords( $version ) + $blocks * self::BLOCKS[ $version ][0];
	}

	/**
	 * Mode, length, bytes, terminator and pad codewords.
	 *
	 * @param string $text Bytes.
	 * @return list<int>
	 */
	private function data_bytes( string $text ): array {
		$capacity = self::data_codewords( $this->version ) * 8;
		$bits     = array();
		$push     = static function ( int $value, int $count ) use ( &$bits ): void {
			for ( $i = $count - 1; $i >= 0; $i-- ) {
				$bits[] = ( $value >> $i ) & 1;
			}
		};

		$push( 0b0100, 4 );
		$push( strlen( $text ), $this->version < 10 ? 8 : 16 );
		$length = strlen( $text );
		for ( $i = 0; $i < $length; $i++ ) {
			$push( ord( $text[ $i ] ), 8 );
		}
		$push( 0, min( 4, $capacity - count( $bits ) ) );
		$push( 0, ( 8 - count( $bits ) % 8 ) % 8 );

		$bytes = array();
		$count = count( $bits );
		for ( $i = 0; $i < $count; $i += 8 ) {
			$byte = 0;
			for ( $j = 0; $j < 8; $j++ ) {
				$byte = ( $byte << 1 ) | $bits[ $i + $j ];
			}
			$bytes[] = $byte;
		}

		$need = intdiv( $capacity, 8 ) - count( $bytes );
		for ( $i = 0, $pad = 0xEC; $i < $need; $i++, $pad ^= 0xEC ^ 0x11 ) {
			$bytes[] = $pad;
		}

		return $bytes;
	}

	/**
	 * Split into blocks, add Reed–Solomon codewords and interleave.
	 *
	 * @param int[] $data Data codewords.
	 * @return list<int>
	 */
	private function with_ecc( array $data ): array {
		$ecc_len = self::BLOCKS[ $this->version ][0];
		$divisor = self::rs_divisor( $ecc_len );
		$blocks  = array();
		$offset  = 0;
		foreach ( self::BLOCKS[ $this->version ][1] as $group ) {
			for ( $b = 0; $b < $group[0]; $b++ ) {
				$chunk    = array_slice( $data, $offset, $group[1] );
				$offset  += $group[1];
				$blocks[] = array( $chunk, self::rs_remainder( $chunk, $divisor ) );
			}
		}

		$out      = array();
		$max_data = 0;
		foreach ( $blocks as $block ) {
			$max_data = max( $max_data, count( $block[0] ) );
		}
		for ( $i = 0; $i < $max_data; $i++ ) {
			foreach ( $blocks as $block ) {
				if ( $i < count( $block[0] ) ) {
					$out[] = $block[0][ $i ];
				}
			}
		}
		for ( $i = 0; $i < $ecc_len; $i++ ) {
			foreach ( $blocks as $block ) {
				$out[] = $block[1][ $i ];
			}
		}

		return $out;
	}

	/**
	 * Generator polynomial for a number of ecc codewords.
	 *
	 * @param int $degree Ecc codewords.
	 * @return list<int>
	 */
	private static function rs_divisor( int $degree ): array {
		$result                = array_fill( 0, $degree, 0 );
		$result[ $degree - 1 ] = 1;
		$root                  = 1;
		for ( $i = 0; $i < $degree; $i++ ) {
			for ( $j = 0; $j < $degree; $j++ ) {
				$result[ $j ] = self::gf_multiply( $result[ $j ], $root );
				if ( $j + 1 < $degree ) {
					$result[ $j ] ^= $result[ $j + 1 ];
				}
			}
			$root = self::gf_multiply( $root, 0x02 );
		}

		return $result;
	}

	/**
	 * Ecc codewords of a block.
	 *
	 * @param int[] $data    Block data.
	 * @param int[] $divisor Generator.
	 * @return list<int>
	 */
	private static function rs_remainder( array $data, array $divisor ): array {
		$result = array_fill( 0, count( $divisor ), 0 );
		foreach ( $data as $byte ) {
			$factor   = $byte ^ array_shift( $result );
			$result[] = 0;
			foreach ( $divisor as $i => $coefficient ) {
				$result[ $i ] ^= self::gf_multiply( $coefficient, $factor );
			}
		}

		return $result;
	}

	/**
	 * Multiply in GF(2^8) modulo x^8 + x^4 + x^3 + x^2 + 1.
	 *
	 * @param int $x Factor.
	 * @param int $y Factor.
	 */
	private static function gf_multiply( int $x, int $y ): int {
		$z = 0;
		for ( $i = 7; $i >= 0; $i-- ) {
			$z  = ( ( $z << 1 ) ^ ( ( $z >> 7 ) * 0x11D ) ) & 0xFF;
			$z ^= ( ( $y >> $i ) & 1 ) * $x;
		}

		return $z;
	}

	/**
	 * Empty matrices.
	 */
	private function reset(): void {
		$row            = array_fill( 0, $this->size, false );
		$this->modules  = array_fill( 0, $this->size, $row );
		$this->function = array_fill( 0, $this->size, $row );
	}

	/**
	 * Set a function module.
	 *
	 * @param int  $x    Column.
	 * @param int  $y    Row.
	 * @param bool $dark Dark.
	 */
	private function set_function( int $x, int $y, bool $dark ): void {
		$this->modules[ $y ][ $x ]  = $dark;
		$this->function[ $y ][ $x ] = true;
	}

	/**
	 * Timing, finder, alignment, reserved format and version areas.
	 */
	private function draw_function_patterns(): void {
		for ( $i = 0; $i < $this->size; $i++ ) {
			$this->set_function( 6, $i, 0 === $i % 2 );
			$this->set_function( $i, 6, 0 === $i % 2 );
		}

		$this->draw_finder( 3, 3 );
		$this->draw_finder( $this->size - 4, 3 );
		$this->draw_finder( 3, $this->size - 4 );

		$positions = $this->alignment_positions();
		$last      = count( $positions ) - 1;
		foreach ( $positions as $i => $ax ) {
			foreach ( $positions as $j => $ay ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $last === $j ) || ( $last === $i && 0 === $j ) ) {
					continue;
				}
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$ring = max( abs( $dx ), abs( $dy ) );
						$this->set_function( $ax + $dx, $ay + $dy, 1 !== $ring );
					}
				}
			}
		}

		$this->draw_format( 0 );
		$this->draw_version();
	}

	/**
	 * A finder pattern with its separator around a centre.
	 *
	 * @param int $cx Centre column.
	 * @param int $cy Centre row.
	 */
	private function draw_finder( int $cx, int $cy ): void {
		for ( $dy = -4; $dy <= 4; $dy++ ) {
			for ( $dx = -4; $dx <= 4; $dx++ ) {
				$x = $cx + $dx;
				$y = $cy + $dy;
				if ( $x < 0 || $x >= $this->size || $y < 0 || $y >= $this->size ) {
					continue;
				}
				$distance = max( abs( $dx ), abs( $dy ) );
				$this->set_function( $x, $y, 2 !== $distance && 4 !== $distance );
			}
		}
	}

	/**
	 * Alignment pattern centres.
	 *
	 * @return list<int>
	 */
	private function alignment_positions(): array {
		if ( 1 === $this->version ) {
			return array();
		}
		$count  = intdiv( $this->version, 7 ) + 2;
		$step   = (int) ( ceil( ( $this->version * 4 + 4 ) / ( $count * 2 - 2 ) ) * 2 );
		$result = array();
		for ( $i = 1, $pos = $this->size - 7; $i < $count; $i++, $pos -= $step ) {
			array_unshift( $result, $pos );
		}
		array_unshift( $result, 6 );

		return $result;
	}

	/**
	 * Format bits (level M) for a mask, both copies, plus the dark module.
	 *
	 * @param int $mask Mask.
	 */
	private function draw_format( int $mask ): void {
		$data = ( 0 << 3 ) | $mask; // Level M is 00.
		$rem  = $data;
		for ( $i = 0; $i < 10; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
		}
		$bits = ( ( $data << 10 ) | $rem ) ^ 0x5412;
		$bit  = static fn( int $i ): bool => 1 === ( ( $bits >> $i ) & 1 );

		for ( $i = 0; $i <= 5; $i++ ) {
			$this->set_function( 8, $i, $bit( $i ) );
		}
		$this->set_function( 8, 7, $bit( 6 ) );
		$this->set_function( 8, 8, $bit( 7 ) );
		$this->set_function( 7, 8, $bit( 8 ) );
		for ( $i = 9; $i < 15; $i++ ) {
			$this->set_function( 14 - $i, 8, $bit( $i ) );
		}

		for ( $i = 0; $i < 8; $i++ ) {
			$this->set_function( $this->size - 1 - $i, 8, $bit( $i ) );
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$this->set_function( 8, $this->size - 15 + $i, $bit( $i ) );
		}
		$this->set_function( 8, $this->size - 8, true );
	}

	/**
	 * Version bits (versions 7 and up).
	 */
	private function draw_version(): void {
		if ( $this->version < 7 ) {
			return;
		}
		$rem = $this->version;
		for ( $i = 0; $i < 12; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
		}
		$bits = ( $this->version << 12 ) | $rem;
		for ( $i = 0; $i < 18; $i++ ) {
			$dark = 1 === ( ( $bits >> $i ) & 1 );
			$a    = $this->size - 11 + $i % 3;
			$b    = intdiv( $i, 3 );
			$this->set_function( $a, $b, $dark );
			$this->set_function( $b, $a, $dark );
		}
	}

	/**
	 * Place the codewords in the zig-zag order.
	 *
	 * @param int[] $codewords Codewords.
	 */
	private function draw_codewords( array $codewords ): void {
		$total = count( $codewords ) * 8;
		$i     = 0;
		for ( $right = $this->size - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5;
			}
			for ( $vert = 0; $vert < $this->size; $vert++ ) {
				for ( $j = 0; $j < 2; $j++ ) {
					$x      = $right - $j;
					$upward = 0 === ( ( $right + 1 ) & 2 );
					$y      = $upward ? $this->size - 1 - $vert : $vert;
					if ( ! $this->function[ $y ][ $x ] && $i < $total ) {
						$this->modules[ $y ][ $x ] = 1 === ( ( $codewords[ $i >> 3 ] >> ( 7 - ( $i & 7 ) ) ) & 1 );
						++$i;
					}
				}
			}
		}
	}

	/**
	 * Flip the non-function modules where the mask says so.
	 *
	 * @param int $mask Mask.
	 */
	private function apply_mask( int $mask ): void {
		for ( $y = 0; $y < $this->size; $y++ ) {
			for ( $x = 0; $x < $this->size; $x++ ) {
				if ( $this->function[ $y ][ $x ] ) {
					continue;
				}
				switch ( $mask ) {
					case 0:
						$flip = 0 === ( $x + $y ) % 2;
						break;
					case 1:
						$flip = 0 === $y % 2;
						break;
					case 2:
						$flip = 0 === $x % 3;
						break;
					case 3:
						$flip = 0 === ( $x + $y ) % 3;
						break;
					case 4:
						$flip = 0 === ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2;
						break;
					case 5:
						$flip = 0 === ( $x * $y % 2 + $x * $y % 3 );
						break;
					case 6:
						$flip = 0 === ( $x * $y % 2 + $x * $y % 3 ) % 2;
						break;
					default:
						$flip = 0 === ( ( $x + $y ) % 2 + $x * $y % 3 ) % 2;
				}
				if ( $flip ) {
					$this->modules[ $y ][ $x ] = ! $this->modules[ $y ][ $x ];
				}
			}
		}
	}

	/**
	 * The standard penalty score of the current modules.
	 */
	private function penalty(): int {
		$result = 0;
		$size   = $this->size;

		for ( $pass = 0; $pass < 2; $pass++ ) {
			for ( $a = 0; $a < $size; $a++ ) {
				$color   = false;
				$run     = 0;
				$history = array_fill( 0, 7, 0 );
				for ( $b = 0; $b < $size; $b++ ) {
					$module = 0 === $pass ? $this->modules[ $a ][ $b ] : $this->modules[ $b ][ $a ];
					if ( $module === $color ) {
						++$run;
						if ( 5 === $run ) {
							$result += 3;
						} elseif ( $run > 5 ) {
							++$result;
						}
					} else {
						$this->add_history( $run, $history );
						if ( ! $color ) {
							$result += $this->count_patterns( $history ) * 40;
						}
						$color = $module;
						$run   = 1;
					}
				}
				if ( $color ) {
					$this->add_history( $run, $history );
					$run = 0;
				}
				$run += $size;
				$this->add_history( $run, $history );
				$result += $this->count_patterns( $history ) * 40;
			}
		}

		$dark = 0;
		for ( $y = 0; $y < $size; $y++ ) {
			for ( $x = 0; $x < $size; $x++ ) {
				$here = $this->modules[ $y ][ $x ];
				if ( $here ) {
					++$dark;
				}
				if ( $x < $size - 1 && $y < $size - 1 && $here === $this->modules[ $y ][ $x + 1 ] && $here === $this->modules[ $y + 1 ][ $x ] && $here === $this->modules[ $y + 1 ][ $x + 1 ] ) {
					$result += 3;
				}
			}
		}
		$total   = $size * $size;
		$k       = (int) ceil( abs( $dark * 20 - $total * 10 ) / $total ) - 1;
		$result += max( 0, $k ) * 10;

		return $result;
	}

	/**
	 * Push a run length into the finder-pattern history.
	 *
	 * @param int   $run     Run length.
	 * @param int[] $history History (newest first).
	 */
	private function add_history( int $run, array &$history ): void {
		if ( 0 === $history[0] ) {
			$run += $this->size;
		}
		array_pop( $history );
		array_unshift( $history, $run );
	}

	/**
	 * Finder-like patterns at the end of the history.
	 *
	 * @param int[] $h History.
	 */
	private function count_patterns( array $h ): int {
		$n    = $h[1];
		$core = $n > 0 && $h[2] === $n && $h[3] === $n * 3 && $h[4] === $n && $h[5] === $n;

		return ( $core && $h[0] >= $n * 4 && $h[6] >= $n ? 1 : 0 ) + ( $core && $h[6] >= $n * 4 && $h[0] >= $n ? 1 : 0 );
	}
}
