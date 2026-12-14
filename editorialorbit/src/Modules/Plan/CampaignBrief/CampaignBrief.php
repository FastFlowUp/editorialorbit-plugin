<?php
/**
 * A campaign brief: the `eorb_briefs` row with `campaign_id` set (data-model.md §3.9,
 * EO-BRF-008).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\CampaignBrief;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only; change it through CampaignBriefService. Where it came from:
 * - `structured`: sections of a brief template (From a template);
 * - `document` with `document_attachment_id`: an uploaded PDF or DOCX (a DOCX also has its
 *   read-only HTML in `document_html`);
 * - `document` without an attachment: written as free text in `document_html`.
 */
final class CampaignBrief {

	public const KIND_STRUCTURED = 'structured';
	public const KIND_DOCUMENT   = 'document';

	/**
	 * Build the brief.
	 *
	 * @param int                                     $id                     Brief ID.
	 * @param int                                     $campaign_id            Campaign.
	 * @param string                                  $kind                   `structured` or `document`.
	 * @param string                                  $template_key           Template key (structured).
	 * @param array<string, string|int>               $sections               Section values (structured).
	 * @param list<array{url: string, label: string}> $links                  Reference links (structured).
	 * @param int|null                                $document_attachment_id Uploaded PDF or DOCX.
	 * @param string                                  $document_html          Written text, or the DOCX as HTML.
	 * @param int                                     $version                1 on create, +1 per saved change.
	 * @param int                                     $author_id              Who added it.
	 * @param int                                     $updated_by             Who saved it last.
	 * @param string                                  $created_at             Created (UTC).
	 * @param string                                  $updated_at             Last saved (UTC).
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $campaign_id,
		public readonly string $kind,
		public readonly string $template_key,
		public readonly array $sections,
		public readonly array $links,
		public readonly ?int $document_attachment_id,
		public readonly string $document_html,
		public readonly int $version,
		public readonly int $author_id,
		public readonly int $updated_by,
		public readonly string $created_at,
		public readonly string $updated_at
	) {
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row of `eorb_briefs`.
	 */
	public static function from_row( array $row ): self {
		$int = static fn( string $key ): ?int => isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ? (int) $row[ $key ] : null;
		$str = static fn( string $key ): string => isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) ? (string) $row[ $key ] : '';

		$sections = array();
		foreach ( (array) Json::decode_or( $str( 'sections' ), array() ) as $key => $value ) {
			if ( is_string( $key ) && ( is_string( $value ) || is_int( $value ) ) ) {
				$sections[ $key ] = $value;
			}
		}

		$links = array();
		foreach ( (array) Json::decode_or( $str( 'links' ), array() ) as $link ) {
			if ( is_array( $link ) && isset( $link['url'] ) && is_string( $link['url'] ) ) {
				$links[] = array(
					'url'   => $link['url'],
					'label' => isset( $link['label'] ) && is_string( $link['label'] ) ? $link['label'] : '',
				);
			}
		}

		$attachment = $int( 'document_attachment_id' );

		return new self(
			(int) $int( 'id' ),
			(int) $int( 'campaign_id' ),
			self::KIND_DOCUMENT === $str( 'kind' ) ? self::KIND_DOCUMENT : self::KIND_STRUCTURED,
			$str( 'template_key' ),
			$sections,
			$links,
			null !== $attachment && $attachment > 0 ? $attachment : null,
			$str( 'document_html' ),
			max( 1, (int) $int( 'version' ) ),
			(int) $int( 'author_id' ),
			(int) $int( 'updated_by' ),
			$str( 'created_at' ),
			$str( 'updated_at' )
		);
	}

	/**
	 * `template`, `upload` or `written`.
	 */
	public function source(): string {
		if ( self::KIND_STRUCTURED === $this->kind ) {
			return 'template';
		}

		return null === $this->document_attachment_id ? 'written' : 'upload';
	}

	/**
	 * Everything the brief holds, for History (the previous version is kept there, EO-BRF-008
	 * AC4) and for templates.
	 *
	 * @return array{kind: string, source: string, template_key: string, sections: array<string, string|int>, links: list<array{url: string, label: string}>, document_attachment_id: int|null, document_html: string, version: int}
	 */
	public function contents(): array {
		return array(
			'kind'                   => $this->kind,
			'source'                 => $this->source(),
			'template_key'           => $this->template_key,
			'sections'               => $this->sections,
			'links'                  => $this->links,
			'document_attachment_id' => $this->document_attachment_id,
			'document_html'          => $this->document_html,
			'version'                => $this->version,
		);
	}
}
