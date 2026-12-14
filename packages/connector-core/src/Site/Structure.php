<?php
/**
 * The site's structure for mappings (connector-protocol.md §5, EO-HUB-005).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Site;

use EditorialOrbit\ConnectorCore\Receive\PublicationReceiver;
use WP_Post;
use WP_Post_Type;
use WP_Term;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /connector/structure?include[]=post_types|categories|tags|authors|canonicals&page=&canonicals_since=`
 * (schema `structure.json`). Lists are paged 100 at a time (`page`, `total_pages` per list).
 * Authors are people who can edit posts, with name and ID; `email` only when the site admin ticked
 * "Share author emails" (`share_author_emails`). Canonicals are the published posts of public post
 * types with `remote_id` (null for posts the site made itself) and their canonical URL, optionally
 * only those modified since a date.
 */
final class Structure {

	public const PER_PAGE = 100;

	public const PARTS = array( 'post_types', 'categories', 'tags', 'authors', 'canonicals' );

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Build the reporter.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * The parts asked for.
	 *
	 * @param array<string> $parts            Parts (all when empty).
	 * @param int           $page             Page, from 1.
	 * @param string|null   $canonicals_since RFC 3339 date or null.
	 * @return array<string, mixed>
	 */
	public function get( array $parts, int $page = 1, ?string $canonicals_since = null ): array {
		$include = array() === $parts ? self::PARTS : array_values( array_intersect( self::PARTS, $parts ) );
		$page    = max( 1, $page );
		$lists   = array();
		$totals  = array();

		foreach ( $include as $part ) {
			if ( 'post_types' === $part ) {
				$lists['post_types'] = $this->post_types();
				continue;
			}
			if ( 'authors' === $part ) {
				[ $items, $pages ] = $this->authors( $page );
			} elseif ( 'canonicals' === $part ) {
				[ $items, $pages ] = $this->canonicals( $page, $canonicals_since );
			} else {
				[ $items, $pages ] = $this->terms( 'categories' === $part ? 'category' : 'post_tag', $page );
			}
			$lists[ $part ]  = $items;
			$totals[ $part ] = $pages;
		}

		return array(
			'page'        => $page,
			'per_page'    => self::PER_PAGE,
			'total_pages' => (object) $totals,
		) + $lists;
	}

	/**
	 * Post types a publication can use.
	 *
	 * @return list<array{name: string, label: string, supports: list<string>, taxonomies: list<string>}>
	 */
	private function post_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $type ) {
			if ( ! $type instanceof WP_Post_Type || in_array( $type->name, array( 'attachment', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part' ), true ) ) {
				continue;
			}
			$out[] = array(
				'name'       => $type->name,
				'label'      => (string) $type->label,
				'supports'   => array_keys( array_filter( (array) get_all_post_type_supports( $type->name ) ) ),
				'taxonomies' => array_values( get_object_taxonomies( $type->name ) ),
			);
		}

		return $out;
	}

	/**
	 * One page of terms.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int    $page     Page.
	 * @return array{0: list<array{id: int, name: string, slug: string, parent: int}>, 1: int}
	 */
	private function terms( string $taxonomy, int $page ): array {
		$count = wp_count_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);
		$total = is_numeric( $count ) ? (int) $count : 0;
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => self::PER_PAGE,
				'offset'     => ( $page - 1 ) * self::PER_PAGE,
				'orderby'    => 'term_id',
			)
		);

		$out = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof WP_Term ) {
				$out[] = array(
					'id'     => $term->term_id,
					'name'   => $term->name,
					'slug'   => $term->slug,
					'parent' => $term->parent,
				);
			}
		}

		return array( $out, (int) max( 1, ceil( $total / self::PER_PAGE ) ) );
	}

	/**
	 * One page of authors.
	 *
	 * @param int $page Page.
	 * @return array{0: list<array<string, mixed>>, 1: int}
	 */
	private function authors( int $page ): array {
		$query = new \WP_User_Query(
			array(
				'capability'  => 'edit_posts',
				'number'      => self::PER_PAGE,
				'paged'       => $page,
				'orderby'     => 'ID',
				'count_total' => true,
			)
		);

		$share = $this->settings->share_author_emails();
		$out   = array();
		foreach ( $query->get_results() as $user ) {
			if ( ! $user instanceof WP_User ) {
				continue;
			}
			$item = array(
				'id'   => $user->ID,
				'name' => $user->display_name,
			);
			if ( $share ) {
				$item['email'] = $user->user_email;
			}
			$out[] = $item;
		}

		return array( $out, (int) max( 1, ceil( $query->get_total() / self::PER_PAGE ) ) );
	}

	/**
	 * One page of canonical URLs.
	 *
	 * @param int         $page  Page.
	 * @param string|null $since Only posts modified after this.
	 * @return array{0: list<array<string, mixed>>, 1: int}
	 */
	private function canonicals( int $page, ?string $since ): array {
		$args = array(
			'post_type'      => array_values( get_post_types( array( 'public' => true ) ) ),
			'post_status'    => 'publish',
			'posts_per_page' => self::PER_PAGE,
			'paged'          => $page,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		);
		$time = null === $since ? false : strtotime( $since );
		if ( false !== $time ) {
			$args['date_query'] = array(
				array(
					'column' => 'post_modified_gmt',
					'after'  => gmdate( 'Y-m-d H:i:s', $time ),
				),
			);
		}
		$args['post_type'] = array_values( array_diff( $args['post_type'], array( 'attachment' ) ) );

		$query = new \WP_Query( $args );
		$out   = array();
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$remote = get_post_meta( $post->ID, PublicationReceiver::META_REMOTE_ID, true );
			$url    = wp_get_canonical_url( $post );
			$out[]  = array(
				'post_id'     => $post->ID,
				'remote_id'   => is_string( $remote ) && '' !== $remote ? $remote : null,
				'url'         => is_string( $url ) ? $url : (string) get_permalink( $post ),
				'modified_at' => mysql_to_rfc3339( $post->post_modified_gmt ),
			);
		}

		return array( $out, (int) max( 1, $query->max_num_pages ) );
	}
}
