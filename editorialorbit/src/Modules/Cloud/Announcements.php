<?php
/**
 * What's new: announcements and update notes from the cloud (M8-T07, EO-CLD-008, SCR-CLD-07).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

defined( 'ABSPATH' ) || exit;

/**
 * The feed is fetched by the job `eorb_cloud_announcements_fetch` (every 12 hours, only while
 * connected; never more often than the cloud's `next_check_after`) and cached in
 * `eorb_cloud_announcements`. Dismissal is per user and for good (user meta
 * `eorb_cloud_dismissed`). Bodies are printed from the cloud's `body_html` through wp_kses with
 * links, paragraphs, line breaks, lists, bold and italic only (cloud.md §10.2).
 *
 * Without a connection the panel shows the bundled changelog of this version only, with no
 * request (SCR-CLD-07 "Not connected").
 *
 * @phpstan-type Item array{id: string, title: string, body_html: string, level: string, url: string, date: string, source: string}
 */
class Announcements {

	public const OPTION       = 'eorb_cloud_announcements';
	public const DISMISS_META = 'eorb_cloud_dismissed';
	public const JOB          = 'eorb_cloud_announcements_fetch';
	public const INTERVAL     = 43200;
	public const LEVELS       = array( 'info', 'update', 'important' );

	/**
	 * Build the feed.
	 *
	 * @param CloudClient $client Client.
	 */
	public function __construct( private CloudClient $client ) {
	}

	/**
	 * Fetch the feed when due. Returns whether it asked the cloud.
	 *
	 * @param bool $force Ignore the 12-hour rule (never `next_check_after`).
	 */
	public function fetch( bool $force = false ): bool {
		$settings = $this->client->settings();
		if ( ! $settings->is_connected() ) {
			return false;
		}
		$cache = $this->cache();
		$now   = time();
		$next  = (int) ( $cache['next_check_after'] ?? 0 );
		if ( $now < $next || ( ! $force && $now - (int) ( $cache['fetched_at'] ?? 0 ) < self::INTERVAL ) ) {
			return false;
		}

		$result = $this->client->request( 'GET', '/v1/announcements' );
		if ( ! $result->ok() ) {
			// Keep the last cache silently (SCR-CLD-07 Error); try again at the next run.
			update_option( self::OPTION, array_merge( $cache, array( 'fetched_at' => $now ) ), false );
			return true;
		}

		$body  = $result->body();
		$items = array();
		foreach ( is_array( $body['announcements'] ?? null ) ? $body['announcements'] : array() as $raw ) {
			$item = self::clean( $raw );
			if ( null !== $item ) {
				$items[] = $item;
			}
		}
		$after = is_string( $body['next_check_after'] ?? null ) ? strtotime( $body['next_check_after'] ) : false;

		update_option(
			self::OPTION,
			array(
				'items'            => array_slice( $items, 0, 30 ),
				'fetched_at'       => $now,
				'next_check_after' => false === $after ? 0 : min( (int) $after, $now + 2 * DAY_IN_SECONDS ),
			),
			false
		);

		return true;
	}

	/**
	 * The cached option.
	 *
	 * @return array<string, mixed>
	 */
	public function cache(): array {
		$cache = get_option( self::OPTION, array() );

		return is_array( $cache ) ? $cache : array();
	}

	/**
	 * Items a user hasn't dismissed, newest first, inside their show window. Without a
	 * connection: this version's changelog.
	 *
	 * @param int $user_id User.
	 * @return list<Item>
	 */
	public function for_user( int $user_id ): array {
		if ( ! $this->client->settings()->is_connected() ) {
			return array_values( array_filter( self::changelog(), static fn( array $item ): bool => ! in_array( $item['id'], self::dismissed( $user_id ), true ) ) );
		}

		$dismissed = self::dismissed( $user_id );
		$now       = time();
		$out       = array();
		foreach ( (array) ( $this->cache()['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'] ) || in_array( $item['id'], $dismissed, true ) ) {
				continue;
			}
			$starts = isset( $item['starts_at'] ) ? strtotime( (string) $item['starts_at'] ) : false;
			$ends   = isset( $item['ends_at'] ) ? strtotime( (string) $item['ends_at'] ) : false;
			if ( ( false !== $starts && $starts > $now ) || ( false !== $ends && $ends <= $now ) ) {
				continue;
			}
			$out[] = array(
				'id'        => (string) $item['id'],
				'title'     => (string) $item['title'],
				'body_html' => self::kses( (string) $item['body_html'] ),
				'level'     => (string) $item['level'],
				'url'       => (string) $item['url'],
				'date'      => (string) $item['date'],
				'source'    => 'cloud',
			);
		}

		return $out;
	}

	/**
	 * Important items for a user (the notice on EditorialOrbit screens).
	 *
	 * @param int $user_id User.
	 * @return list<Item>
	 */
	public function important_for( int $user_id ): array {
		return array_values( array_filter( $this->for_user( $user_id ), static fn( array $item ): bool => 'important' === $item['level'] ) );
	}

	/**
	 * Dismiss an item for a user, for good.
	 *
	 * @param int    $user_id User.
	 * @param string $id      Item id.
	 */
	public static function dismiss( int $user_id, string $id ): void {
		$ids = self::dismissed( $user_id );
		if ( ! in_array( $id, $ids, true ) ) {
			$ids[] = $id;
		}
		update_user_meta( $user_id, self::DISMISS_META, array_slice( $ids, -200 ) );
	}

	/**
	 * Ids a user dismissed.
	 *
	 * @param int $user_id User.
	 * @return list<string>
	 */
	public static function dismissed( int $user_id ): array {
		$ids = get_user_meta( $user_id, self::DISMISS_META, true );

		return is_array( $ids ) ? array_values( array_filter( $ids, 'is_string' ) ) : array();
	}

	/**
	 * Escape a body for output: links (http/https, opened in a new tab), paragraphs, line
	 * breaks, lists, bold and italic; everything else is stripped (TC-CLD-008c).
	 *
	 * @param string $html Body HTML from the cloud.
	 */
	public static function kses( string $html ): string {
		$clean = wp_kses(
			$html,
			array(
				'a'      => array(
					'href'   => true,
					'rel'    => true,
					'target' => true,
				),
				'p'      => array(),
				'br'     => array(),
				'ul'     => array(),
				'li'     => array(),
				'strong' => array(),
				'em'     => array(),
			),
			array( 'http', 'https' )
		);

		// Every link opens in a new tab without the opener.
		return (string) preg_replace_callback(
			'/<a\b[^>]*>/i',
			static function ( array $tag ): string {
				$href = 1 === preg_match( '/\bhref=(["\'])(.*?)\1/i', $tag[0], $m ) ? $m[2] : '';

				return '' === $href ? '<a>' : '<a href="' . esc_url( html_entity_decode( $href ), array( 'http', 'https' ) ) . '" target="_blank" rel="noopener noreferrer">';
			},
			$clean
		);
	}

	/**
	 * One feed item, checked.
	 *
	 * @param mixed $raw Item.
	 * @return array<string, string>|null
	 */
	private static function clean( $raw ): ?array {
		if ( ! is_array( $raw ) || ! is_scalar( $raw['id'] ?? null ) || ! is_string( $raw['title'] ?? null ) ) {
			return null;
		}
		$id = substr( (string) preg_replace( '/[^A-Za-z0-9_.:-]/', '', (string) $raw['id'] ), 0, 64 );
		if ( '' === $id ) {
			return null;
		}
		$body = is_string( $raw['body_html'] ?? null ) ? $raw['body_html'] : ( is_string( $raw['body'] ?? null ) ? wpautop( esc_html( $raw['body'] ) ) : '' );
		$url  = is_string( $raw['url'] ?? null ) ? esc_url_raw( $raw['url'], array( 'http', 'https' ) ) : '';

		return array(
			'id'        => 'cloud:' . $id,
			'title'     => mb_substr( sanitize_text_field( $raw['title'] ), 0, 200 ),
			'body_html' => self::kses( mb_substr( $body, 0, 20000 ) ),
			'level'     => in_array( $raw['level'] ?? '', self::LEVELS, true ) ? (string) $raw['level'] : 'info',
			'url'       => $url,
			'date'      => is_string( $raw['published_at'] ?? null ) ? sanitize_text_field( $raw['published_at'] ) : ( is_string( $raw['starts_at'] ?? null ) ? sanitize_text_field( $raw['starts_at'] ) : '' ),
			'starts_at' => is_string( $raw['starts_at'] ?? null ) ? sanitize_text_field( $raw['starts_at'] ) : '',
			'ends_at'   => is_string( $raw['ends_at'] ?? null ) ? sanitize_text_field( $raw['ends_at'] ) : '',
		);
	}

	/**
	 * This version's changes from the bundled readme.txt (`= x.y.z =` under `== Changelog ==`).
	 *
	 * @return list<Item>
	 */
	public static function changelog(): array {
		if ( ! defined( 'EORB_PATH' ) ) {
			return array();
		}
		$file = EORB_PATH . 'readme.txt';
		if ( ! is_readable( $file ) ) {
			return array();
		}
		$readme  = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the plugin's own readme.
		$version = CloudClient::plugin_version();
		if ( 1 !== preg_match( '/==\s*Changelog\s*==(.*?)(?:\n==\s[^=]|\z)/s', $readme, $section ) ) {
			return array();
		}
		if ( 1 !== preg_match( '/^=\s*' . preg_quote( $version, '/' ) . '\b[^=]*=\s*$(.*?)(?=^=\s|\z)/ms', $section[1], $match ) ) {
			return array();
		}
		$lines = array();
		$split = preg_split( '/\R/', trim( $match[1] ) );
		foreach ( false === $split ? array() : $split as $line ) {
			$line = trim( (string) preg_replace( '/^[*-]\s*/', '', $line ) );
			if ( '' !== $line ) {
				$lines[] = '<li>' . esc_html( $line ) . '</li>';
			}
		}
		if ( array() === $lines ) {
			return array();
		}

		return array(
			array(
				'id'        => 'changelog:' . $version,
				/* translators: %s: plugin version. */
				'title'     => sprintf( __( 'EditorialOrbit %s', 'editorialorbit' ), $version ),
				'body_html' => '<ul>' . implode( '', array_slice( $lines, 0, 20 ) ) . '</ul>',
				'level'     => 'update',
				'url'       => '',
				'date'      => '',
				'source'    => 'changelog',
			),
		);
	}
}
