<?php
/**
 * DOCX → read-only HTML for uploaded campaign briefs (EO-BRF-008 AC2), with the prefixed
 * `phpoffice/phpword` (R76).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\CampaignBrief;

use EditorialOrbit\Vendor\PhpOffice\PhpWord\IOFactory;
use EditorialOrbit\Vendor\PhpOffice\PhpWord\Writer\HTML;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Returns the document body as HTML passed through `wp_kses_post()` (security.md: DOCX → HTML
 * is kses'd before it is stored), or '' when it can't be converted: PHPWord missing, GD not
 * loaded (PHPWord 1.4 declares `ext-gd`, R76), or a broken file. The original stays
 * downloadable either way, so '' only means "no inline preview".
 */
class DocxConverter {

	/**
	 * Whether this server can convert.
	 */
	public function available(): bool {
		return extension_loaded( 'gd' ) && extension_loaded( 'zip' ) && class_exists( IOFactory::class );
	}

	/**
	 * Convert a DOCX file.
	 *
	 * @param string $path Absolute path.
	 * @return string Sanitised HTML, or '' when it can't be converted.
	 */
	public function to_html( string $path ): string {
		if ( ! $this->available() || ! is_readable( $path ) ) {
			return '';
		}

		try {
			$document = IOFactory::load( $path, 'Word2007' );
			$writer   = IOFactory::createWriter( $document, 'HTML' );
			if ( ! $writer instanceof HTML ) {
				return '';
			}
			$html = (string) $writer->getContent();
		} catch ( Throwable $e ) {
			return '';
		}

		return self::body( $html );
	}

	/**
	 * The `<body>` of a whole page, sanitised; the page's own styles are dropped.
	 *
	 * @param string $html Whole HTML page.
	 */
	public static function body( string $html ): string {
		if ( 1 === preg_match( '#<body[^>]*>(.*)</body>#is', $html, $match ) ) {
			$html = $match[1];
		}
		$html = (string) preg_replace( '#<(style|script)[^>]*>.*?</\1>#is', '', $html );

		return trim( wp_kses_post( $html ) );
	}
}
