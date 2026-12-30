<?php
/**
 * DOCX → read-only HTML for uploaded campaign briefs (EO-BRF-008 AC2), with the prefixed
 * `phpoffice/phpword` (R76).
 *
 * @package EditorialOrbit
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
 * loaded (PHPWord 1.4 declares `ext-gd`, R76), zip not loaded (PHPWord reads the file with
 * PHP's ZipArchive only, R1003), or a broken file. The original stays downloadable either way,
 * so '' only means "no inline preview"; unavailable_message() says which extension is missing.
 */
class DocxConverter {

	/**
	 * Whether this server can convert.
	 */
	public function available(): bool {
		return null === $this->unavailable_message() && class_exists( IOFactory::class );
	}

	/**
	 * Why this server can't show Word documents, or null when it can.
	 */
	public function unavailable_message(): ?string {
		foreach ( array( 'zip', 'gd' ) as $extension ) {
			if ( ! $this->has_extension( $extension ) ) {
				return sprintf(
					/* translators: %s: name of a PHP extension, e.g. zip. */
					__( 'Word documents can’t be shown here because this server doesn’t have the PHP extension “%s”. Download the file to read it, or upload a PDF. Your host can turn the extension on.', 'editorialorbit' ),
					$extension
				);
			}
		}

		return null;
	}

	/**
	 * Whether a PHP extension is loaded (tests replace it).
	 *
	 * @param string $name Extension.
	 */
	protected function has_extension( string $name ): bool {
		return extension_loaded( $name );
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
