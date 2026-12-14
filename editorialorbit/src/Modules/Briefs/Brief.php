<?php
/**
 * A brief: one row of `eorb_briefs` (data-model.md §3.9).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Briefs;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. Change a brief through BriefService. Dates are UTC database values.
 */
final class Brief {

	/**
	 * Build the brief.
	 *
	 * @param int                                     $id           Brief ID.
	 * @param int|null                                $task_id      Task it belongs to (null for a campaign brief).
	 * @param int|null                                $campaign_id  Campaign it belongs to (Pro, EO-BRF-008).
	 * @param string                                  $kind         `structured` or `document`.
	 * @param string                                  $template_key Template key.
	 * @param array<string, string|int>               $sections     Section values by key.
	 * @param list<array{url: string, label: string}> $links    Reference links.
	 * @param array<string, array<string, mixed>>     $section_meta AI markers by section key.
	 * @param int                                     $version      Version, 1 on create, +1 per saved change.
	 * @param int                                     $author_id    Who added it.
	 * @param int                                     $updated_by   Who saved it last.
	 * @param string                                  $created_at   Created.
	 * @param string                                  $updated_at   Last saved.
	 */
	public function __construct(
		public readonly int $id,
		public readonly ?int $task_id,
		public readonly ?int $campaign_id,
		public readonly string $kind,
		public readonly string $template_key,
		public readonly array $sections,
		public readonly array $links,
		public readonly array $section_meta,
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

		$meta = array();
		foreach ( (array) Json::decode_or( $str( 'section_meta' ), array() ) as $key => $value ) {
			if ( is_string( $key ) && is_array( $value ) ) {
				$meta[ $key ] = $value;
			}
		}

		return new self(
			(int) $int( 'id' ),
			$int( 'task_id' ),
			$int( 'campaign_id' ),
			'' === $str( 'kind' ) ? 'structured' : $str( 'kind' ),
			'' === $str( 'template_key' ) ? 'standard' : $str( 'template_key' ),
			$sections,
			$links,
			$meta,
			max( 1, (int) $int( 'version' ) ),
			(int) $int( 'author_id' ),
			(int) $int( 'updated_by' ),
			$str( 'created_at' ),
			$str( 'updated_at' )
		);
	}

	/**
	 * Everything the brief holds, for the activity log (BRF rule 1) and the hooks.
	 *
	 * @return array{sections: array<string, string|int>, links: list<array{url: string, label: string}>}
	 */
	public function contents(): array {
		return array(
			'sections' => $this->sections,
			'links'    => $this->links,
		);
	}
}
