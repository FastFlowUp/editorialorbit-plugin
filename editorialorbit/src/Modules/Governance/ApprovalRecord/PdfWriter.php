<?php
/**
 * A small PDF writer for the approval record (EO-WF-038, R478).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\ApprovalRecord;

defined( 'ABSPATH' ) || exit;

/**
 * Writes PDF 1.4 with the two standard Helvetica fonts (WinAnsi encoding), so nothing is
 * embedded and nothing is fetched (TC-WF-038c). A4 pages, headings, paragraphs and simple
 * tables with wrapped cells; every page gets the footer line and "Page n of N". The output is
 * deterministic: the same calls give the same bytes (no dates or IDs of its own).
 *
 * Characters outside Windows-1252 are transliterated (or dropped) by iconv; the CSV keeps
 * the exact text.
 */
final class PdfWriter {

	private const WIDTH   = 595.28;
	private const HEIGHT  = 841.89;
	private const MARGIN  = 48.0;
	private const FOOTER  = 30.0;
	private const LEADING = 1.35;

	/**
	 * Helvetica widths (1/1000 em) for 32–126.
	 */
	private const REGULAR = array( 278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584 );

	/**
	 * Helvetica-Bold widths (1/1000 em) for 32–126.
	 */
	private const BOLD = array( 278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584 );

	/**
	 * Content streams, one per page.
	 *
	 * @var list<string>
	 */
	private array $pages = array();

	/**
	 * Where the next line starts (from the bottom).
	 *
	 * @var float
	 */
	private float $y = 0.0;

	/**
	 * Build a writer.
	 *
	 * @param string $title  Document title (Info dictionary).
	 * @param string $footer Footer line on every page.
	 * @param string $pager  "Page %1$d of %2$d" pattern.
	 */
	public function __construct( private string $title, private string $footer, private string $pager ) {
		$this->new_page();
	}

	/**
	 * A heading.
	 *
	 * @param string $text Text.
	 * @param float  $size Font size.
	 */
	public function heading( string $text, float $size = 14.0 ): void {
		$this->space( $size * 0.6 );
		$this->paragraph( $text, $size, true );
		$this->space( $size * 0.2 );
	}

	/**
	 * A wrapped paragraph.
	 *
	 * @param string $text Text.
	 * @param float  $size Font size.
	 * @param bool   $bold Bold.
	 * @param float  $gray Text gray (0 black … 1 white).
	 */
	public function paragraph( string $text, float $size = 10.0, bool $bold = false, float $gray = 0.0 ): void {
		$width = self::WIDTH - 2 * self::MARGIN;
		foreach ( $this->wrap( $text, $width, $size, $bold ) as $line ) {
			$this->need( $size * self::LEADING );
			$this->y                                  -= $size * self::LEADING;
			$this->pages[ count( $this->pages ) - 1 ] .= $this->text_op( self::MARGIN, $this->y, $line, $size, $bold, $gray );
		}
	}

	/**
	 * Vertical space.
	 *
	 * @param float $points Points.
	 */
	public function space( float $points ): void {
		if ( $this->y - $points > self::MARGIN + self::FOOTER ) {
			$this->y -= $points;
		}
	}

	/**
	 * A table: header row in bold on a light band, wrapped cells, thin rules. Rows that don't
	 * fit move to the next page, which repeats the header.
	 *
	 * @param array $headers Column headers.
	 * @phpstan-param list<string> $headers
	 * @param array $rows    Rows.
	 * @phpstan-param list<list<string>> $rows
	 * @param array $weights Relative column widths.
	 * @phpstan-param list<float> $weights
	 * @param float $size    Font size.
	 */
	public function table( array $headers, array $rows, array $weights, float $size = 8.0 ): void {
		$total  = array_sum( $weights );
		$width  = self::WIDTH - 2 * self::MARGIN;
		$widths = array_map( static fn( float $w ): float => $width * $w / $total, $weights );

		$this->table_row( $headers, $widths, $size, true );
		foreach ( $rows as $row ) {
			if ( ! $this->fits( $row, $widths, $size ) ) {
				$this->new_page();
				$this->table_row( $headers, $widths, $size, true );
			}
			$this->table_row( $row, $widths, $size, false );
		}
		$this->space( 6.0 );
	}

	/**
	 * The PDF bytes.
	 */
	public function output(): string {
		$count   = count( $this->pages );
		$objects = array();

		// 1 catalog, 2 pages, 3 regular font, 4 bold font, 5 info, then a page and its stream per page.
		$kids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$kids[] = ( 6 + 2 * $i ) . ' 0 R';
		}
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . $count . ' >>';
		$objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		$objects[5] = '<< /Title ' . self::string( self::encode( $this->title ) ) . ' /Producer (EditorialOrbit) >>';

		foreach ( $this->pages as $index => $stream ) {
			$footer  = $this->text_op( self::MARGIN, self::MARGIN - 10, $this->fit( $this->footer, self::WIDTH - 2 * self::MARGIN - 80, 7.5 ), 7.5, false, 0.4 );
			$pager   = sprintf( $this->pager, $index + 1, $count );
			$footer .= $this->text_op( self::WIDTH - self::MARGIN - $this->measure( $pager, 7.5, false ), self::MARGIN - 10, $pager, 7.5, false, 0.4 );
			$body    = $stream . $footer;

			$page_id               = 6 + 2 * $index;
			$stream_id             = $page_id + 1;
			$objects[ $page_id ]   = sprintf( '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::WIDTH, self::HEIGHT, $stream_id );
			$objects[ $stream_id ] = '<< /Length ' . strlen( $body ) . " >>\nstream\n" . $body . "\nendstream";
		}

		ksort( $objects );
		$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objects as $id => $body ) {
			$offsets[ $id ] = strlen( $pdf );
			$pdf           .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$size = count( $objects ) + 1;
		$pdf .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
		for ( $id = 1; $id < $size; $id++ ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offsets[ $id ] );
		}
		$pdf .= 'trailer << /Size ' . $size . ' /Root 1 0 R /Info 5 0 R >>' . "\nstartxref\n" . $xref . "\n%%EOF\n";

		return $pdf;
	}

	/**
	 * One table row.
	 *
	 * @param array $cells  Cells.
	 * @phpstan-param list<string> $cells
	 * @param array $widths Column widths.
	 * @phpstan-param list<float> $widths
	 * @param float $size   Font size.
	 * @param bool  $header Header row.
	 */
	private function table_row( array $cells, array $widths, float $size, bool $header ): void {
		$pad    = 3.0;
		$lines  = array();
		$height = 0.0;
		foreach ( $widths as $i => $width ) {
			$lines[ $i ] = $this->wrap( (string) ( $cells[ $i ] ?? '' ), $width - 2 * $pad, $size, $header );
			$height      = max( $height, count( $lines[ $i ] ) * $size * self::LEADING );
		}
		$height += 2 * $pad;
		$this->need( $height );

		$top = $this->y;
		$ops = '';
		if ( $header ) {
			$ops .= sprintf( "0.93 g %.2F %.2F %.2F %.2F re f 0 g\n", self::MARGIN, $top - $height, array_sum( $widths ), $height );
		}
		$x = self::MARGIN;
		foreach ( $widths as $i => $width ) {
			$line_y = $top - $pad;
			foreach ( $lines[ $i ] as $line ) {
				$line_y -= $size * self::LEADING;
				$ops    .= $this->text_op( $x + $pad, $line_y + $size * 0.25, $line, $size, $header, 0.0 );
			}
			$x += $width;
		}
		$ops .= sprintf( "0.8 G 0.5 w %.2F %.2F m %.2F %.2F l S 0 G\n", self::MARGIN, $top - $height, self::MARGIN + array_sum( $widths ), $top - $height );

		$this->pages[ count( $this->pages ) - 1 ] .= $ops;
		$this->y                                   = $top - $height;
	}

	/**
	 * Whether a row fits on this page.
	 *
	 * @param array $cells  Cells.
	 * @phpstan-param list<string> $cells
	 * @param array $widths Widths.
	 * @phpstan-param list<float> $widths
	 * @param float $size   Size.
	 */
	private function fits( array $cells, array $widths, float $size ): bool {
		$height = 0.0;
		foreach ( $widths as $i => $width ) {
			$height = max( $height, count( $this->wrap( (string) ( $cells[ $i ] ?? '' ), $width - 6, $size, false ) ) * $size * self::LEADING );
		}

		return $this->y - $height - 6 >= self::MARGIN + self::FOOTER;
	}

	/**
	 * Start a new page when the next `$height` points don't fit.
	 *
	 * @param float $height Points needed.
	 */
	private function need( float $height ): void {
		if ( $this->y - $height < self::MARGIN + self::FOOTER ) {
			$this->new_page();
		}
	}

	/**
	 * Start a page.
	 */
	private function new_page(): void {
		$this->pages[] = '';
		$this->y       = self::HEIGHT - self::MARGIN;
	}

	/**
	 * A text drawing operation.
	 *
	 * @param float  $x    Left.
	 * @param float  $y    Baseline.
	 * @param string $text Text (UTF-8).
	 * @param float  $size Size.
	 * @param bool   $bold Bold.
	 * @param float  $gray Gray.
	 */
	private function text_op( float $x, float $y, string $text, float $size, bool $bold, float $gray ): string {
		return sprintf( "BT %.2F g /%s %.2F Tf %.2F %.2F Td %s Tj ET\n", $gray, $bold ? 'F2' : 'F1', $size, $x, $y, self::string( self::encode( $text ) ) );
	}

	/**
	 * Lines of a text that fit a width (words longer than the width are cut).
	 *
	 * @param string $text  Text.
	 * @param float  $width Width in points.
	 * @param float  $size  Size.
	 * @param bool   $bold  Bold.
	 * @return list<string>
	 */
	private function wrap( string $text, float $width, float $size, bool $bold ): array {
		$out = array();
		foreach ( self::split( '/\R/u', $text, array( '' ) ) as $paragraph ) {
			$line = '';
			foreach ( self::split( '/\s+/u', trim( $paragraph ), array() ) as $word ) {
				if ( '' === $word ) {
					continue;
				}
				while ( $this->measure( $word, $size, $bold ) > $width && mb_strlen( $word ) > 1 ) {
					if ( '' !== $line ) {
						$out[] = $line;
						$line  = '';
					}
					$cut = mb_strlen( $word );
					while ( $cut > 1 && $this->measure( mb_substr( $word, 0, $cut ), $size, $bold ) > $width ) {
						--$cut;
					}
					$out[] = mb_substr( $word, 0, $cut );
					$word  = mb_substr( $word, $cut );
				}
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( '' !== $line && $this->measure( $try, $size, $bold ) > $width ) {
					$out[] = $line;
					$line  = $word;
				} else {
					$line = $try;
				}
			}
			$out[] = $line;
		}

		return array() === $out ? array( '' ) : $out;
	}

	/**
	 * `preg_split()` with a fallback when it fails.
	 *
	 * @param string $pattern  Pattern.
	 * @param string $text     Text.
	 * @param array  $fallback Result on failure.
	 * @phpstan-param list<string> $fallback
	 * @return list<string>
	 */
	private static function split( string $pattern, string $text, array $fallback ): array {
		$parts = preg_split( $pattern, $text );

		return false === $parts ? $fallback : array_values( $parts );
	}

	/**
	 * Cut a single line to a width with an ellipsis.
	 *
	 * @param string $text  Text.
	 * @param float  $width Width.
	 * @param float  $size  Size.
	 */
	private function fit( string $text, float $width, float $size ): string {
		if ( $this->measure( $text, $size, false ) <= $width ) {
			return $text;
		}
		while ( '' !== $text && $this->measure( $text . '...', $size, false ) > $width ) {
			$text = mb_substr( $text, 0, -1 );
		}

		return $text . '...';
	}

	/**
	 * The width of a text in points.
	 *
	 * @param string $text Text (UTF-8).
	 * @param float  $size Size.
	 * @param bool   $bold Bold.
	 */
	private function measure( string $text, float $size, bool $bold ): float {
		$table = $bold ? self::BOLD : self::REGULAR;
		$units = 0;
		$bytes = self::encode( $text );
		$len   = strlen( $bytes );
		for ( $i = 0; $i < $len; $i++ ) {
			$code   = ord( $bytes[ $i ] );
			$units += $table[ $code - 32 ] ?? 556;
		}

		return $units * $size / 1000;
	}

	/**
	 * UTF-8 to Windows-1252.
	 *
	 * @param string $text Text.
	 */
	private static function encode( string $text ): string {
		$text = str_replace( array( "\u{2019}", "\u{2018}", "\u{201C}", "\u{201D}", "\u{2013}", "\u{2014}", "\u{2026}", "\u{00A0}", "\u{2192}" ), array( "'", "'", '"', '"', '-', '-', '...', ' ', '->' ), $text );
		if ( function_exists( 'iconv' ) ) {
			$converted = @iconv( 'UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- iconv warns on characters it drops; they are dropped on purpose.
			if ( false !== $converted ) {
				return $converted;
			}
		}

		return (string) preg_replace( '/[^\x20-\x7E]/', '?', $text );
	}

	/**
	 * A PDF literal string.
	 *
	 * @param string $bytes Bytes.
	 */
	private static function string( string $bytes ): string {
		return '(' . strtr(
			$bytes,
			array(
				'\\' => '\\\\',
				'('  => '\\(',
				')'  => '\\)',
				"\r" => '\\r',
				"\n" => '\\n',
			)
		) . ')';
	}
}
