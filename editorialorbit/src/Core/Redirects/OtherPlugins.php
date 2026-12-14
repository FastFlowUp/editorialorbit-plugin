<?php
/**
 * Other redirect plugins on the site: a notice, and imports from Redirection and Rank Math
 * (EO-CORE-022).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Redirection and Rank Math keep their redirects in their own tables, which stay as they are
 * after an import (switch their redirects off there once you're happy). Only plain address
 * redirects come across: patterns, "contains" rules, login or referrer conditions and status
 * codes we don't have are listed in the report with the reason. Yoast SEO Premium is detected
 * for the notice only (R908).
 */
final class OtherPlugins {

	public const SOURCES = array( 'redirection', 'rank_math' );

	/**
	 * Most rows read from another plugin in one import.
	 */
	public const MAX_ROWS = 5000;

	/**
	 * Build it.
	 *
	 * @param ExternalRedirectsRepository $external Their tables.
	 */
	public function __construct( private ExternalRedirectsRepository $external ) {
	}

	/**
	 * Other redirect plugins found: active ones, and tables with redirects left by plugins
	 * that are switched off.
	 *
	 * @return list<array{key: string, name: string, active: bool, count: int, importable: bool}>
	 */
	public function detect(): array {
		$found = array();

		$redirection_active = defined( 'REDIRECTION_VERSION' );
		$redirection_count  = $this->external->count( ExternalRedirectsRepository::REDIRECTION );
		if ( $redirection_active || $redirection_count > 0 ) {
			$found[] = array(
				'key'        => 'redirection',
				'name'       => 'Redirection',
				'active'     => $redirection_active,
				'count'      => $redirection_count,
				'importable' => $redirection_count > 0,
			);
		}

		$rank_math_active = class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' );
		$rank_math_count  = $this->external->count( ExternalRedirectsRepository::RANK_MATH );
		if ( $rank_math_active || $rank_math_count > 0 ) {
			$found[] = array(
				'key'        => 'rank_math',
				'name'       => 'Rank Math',
				'active'     => $rank_math_active,
				'count'      => $rank_math_count,
				'importable' => $rank_math_count > 0,
			);
		}

		if ( defined( 'WPSEO_PREMIUM_VERSION' ) || defined( 'WPSEO_PREMIUM_FILE' ) ) {
			$yoast   = get_option( 'wpseo-premium-redirects-base' );
			$found[] = array(
				'key'        => 'yoast',
				'name'       => 'Yoast SEO Premium',
				'active'     => true,
				'count'      => is_array( $yoast ) ? count( $yoast ) : 0,
				'importable' => false,
			);
		}

		return $found;
	}

	/**
	 * Another plugin's redirects as import rows.
	 *
	 * @param string $source `redirection` or `rank_math`.
	 * @return list<array{row: int, input: array<string, mixed>, error?: string}>
	 */
	public function rows( string $source ): array {
		if ( 'redirection' === $source ) {
			return array_map( array( self::class, 'from_redirection' ), $this->external->redirection_rows( self::MAX_ROWS ) );
		}
		if ( 'rank_math' === $source ) {
			$rows = array();
			foreach ( $this->external->rank_math_rows( self::MAX_ROWS ) as $item ) {
				foreach ( self::from_rank_math( $item ) as $row ) {
					$rows[] = $row;
				}
			}

			return $rows;
		}

		return array();
	}

	/**
	 * One Redirection plugin row.
	 *
	 * @param array<string, mixed> $item Row of `redirection_items`.
	 * @return array{row: int, input: array<string, mixed>, error?: string}
	 */
	public static function from_redirection( array $item ): array {
		$flags = json_decode( is_string( $item['match_data'] ?? null ) ? $item['match_data'] : '', true );
		$flags = is_array( $flags ) && is_array( $flags['source'] ?? null ) ? $flags['source'] : array();
		$code  = (int) ( $item['action_code'] ?? 301 );
		$type  = (string) ( $item['action_type'] ?? 'url' );

		$row = array(
			'row'   => (int) ( $item['id'] ?? 0 ),
			'input' => array(
				'source'       => (string) ( $item['url'] ?? '' ),
				'target_url'   => is_string( $item['action_data'] ?? null ) ? $item['action_data'] : '',
				'status_code'  => self::status( $code ),
				'enabled'      => 'disabled' !== ( $item['status'] ?? 'enabled' ),
				'ignore_query' => in_array( $flags['flag_query'] ?? 'exact', array( 'ignore', 'pass' ), true ),
				'ignore_slash' => (bool) ( $flags['flag_trailing'] ?? true ),
				'note'         => is_string( $item['title'] ?? null ) ? $item['title'] : '',
			),
		);

		if ( ! empty( $item['regex'] ) ) {
			$row['error'] = __( 'Patterns (regular expressions) can’t be imported.', 'editorialorbit' );
		} elseif ( 'url' !== ( $item['match_type'] ?? 'url' ) ) {
			$row['error'] = __( 'Only redirects that match an address can be imported, not login, browser or referrer rules.', 'editorialorbit' );
		} elseif ( 'error' === $type ) {
			if ( 410 === $code ) {
				$row['input']['status_code'] = 410;
			} else {
				$row['error'] = __( 'Only “Gone” (410) error pages can be imported.', 'editorialorbit' );
			}
		} elseif ( 'url' !== $type ) {
			$row['error'] = __( 'Only redirects to an address can be imported.', 'editorialorbit' );
		}

		return $row;
	}

	/**
	 * One Rank Math row: one import row per source it lists.
	 *
	 * @param array<string, mixed> $item Row of `rank_math_redirections`.
	 * @return list<array{row: int, input: array<string, mixed>, error?: string}>
	 */
	public static function from_rank_math( array $item ): array {
		// Rank Math keeps a serialized array; no object in it is ever built (M9 security review).
		$raw     = is_string( $item['sources'] ?? null ) ? $item['sources'] : '';
		$sources = is_serialized( $raw ) ? @unserialize( trim( $raw ), array( 'allowed_classes' => false ) ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- arrays only, a broken value is skipped.
		$sources = is_array( $sources ) ? $sources : array();
		$code    = (int) ( $item['header_code'] ?? 301 );
		$rows    = array();

		foreach ( $sources as $source ) {
			$pattern = is_array( $source ) && is_string( $source['pattern'] ?? null ) ? $source['pattern'] : '';
			$row     = array(
				'row'   => (int) ( $item['id'] ?? 0 ),
				'input' => array(
					'source'       => '/' . ltrim( $pattern, '/' ),
					'target_url'   => is_string( $item['url_to'] ?? null ) ? $item['url_to'] : '',
					'status_code'  => 410 === $code ? 410 : self::status( $code ),
					'enabled'      => 'active' === ( $item['status'] ?? 'active' ),
					'ignore_query' => true,
					'ignore_slash' => true,
					'note'         => '',
				),
			);
			if ( 'exact' !== ( is_array( $source ) ? ( $source['comparison'] ?? 'exact' ) : 'exact' ) ) {
				$row['error'] = __( 'Only “Exact” sources can be imported, not “Contains”, “Starts with”, “Ends with” or patterns.', 'editorialorbit' );
			} elseif ( 451 === $code ) {
				$row['error'] = __( '451 (unavailable for legal reasons) can’t be imported.', 'editorialorbit' );
			}
			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Our status code for theirs: 308 → 301, 303 → 302.
	 *
	 * @param int $code Their code.
	 */
	private static function status( int $code ): int {
		switch ( $code ) {
			case 302:
			case 303:
				return 302;
			case 307:
				return 307;
			default:
				return 301;
		}
	}
}
