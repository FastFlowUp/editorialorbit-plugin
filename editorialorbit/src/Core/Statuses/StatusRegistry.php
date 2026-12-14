<?php
/**
 * Editorial statuses: the list in `eorb_statuses`, their post statuses and registration.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Statuses;

defined( 'ABSPATH' ) || exit;

/**
 * Six built-ins (R51a) plus admin-defined statuses (EO-SET-002). Task statuses map to post
 * statuses (data-model.md §4): `draft` → `draft`, `scheduled` → `future`, `published` →
 * `publish`, every other status → `eorb-<slug>` (R70, max 15-character slugs). `needs-changes`
 * is derived (`draft` + `is_sent_back`) and never stored on a task.
 *
 * @phpstan-type StatusRow array{slug: string, label: string, color: string, builtin: bool, position: int}
 * @phpstan-type Status array{slug: string, label: string, color: string, builtin: bool, position: int, post_status: string, derived: bool}
 */
class StatusRegistry {

	public const OPTION        = 'eorb_statuses';
	public const PREFIX        = 'eorb-';
	public const SLUG_PATTERN  = '/^[a-z0-9-]{1,15}$/';
	public const COLOR_PATTERN = '/^#[0-9a-fA-F]{6}$/';
	public const LABEL_MAX     = 40;
	public const PREVIEW       = 'eorb-preview';

	public const DRAFT         = 'draft';
	public const NEEDS_CHANGES = 'needs-changes';
	public const IN_REVIEW     = 'in-review';
	public const APPROVED      = 'approved';
	public const SCHEDULED     = 'scheduled';
	public const PUBLISHED     = 'published';

	/**
	 * Built-in slugs in their default order.
	 *
	 * @var list<string>
	 */
	public const BUILTINS = array( self::DRAFT, self::IN_REVIEW, self::NEEDS_CHANGES, self::APPROVED, self::SCHEDULED, self::PUBLISHED );

	/**
	 * Statuses only reached through the approval check or the post itself (Plan rule 4):
	 * never set by hand from Plan, never a replacement.
	 *
	 * @var list<string>
	 */
	public const GATED = array( self::APPROVED, self::SCHEDULED, self::PUBLISHED );

	/**
	 * Slugs a custom status may not use: core post status names, the preview copy and the
	 * parked Pitch and Brief (R51a).
	 *
	 * @var list<string>
	 */
	public const RESERVED = array( 'publish', 'future', 'pending', 'private', 'trash', 'auto-draft', 'inherit', 'preview', 'pitch', 'brief' );

	/**
	 * Built-ins that use a core post status.
	 *
	 * @var array<string, string>
	 */
	private const CORE_POST_STATUS = array(
		self::DRAFT         => 'draft',
		self::NEEDS_CHANGES => 'draft',
		self::SCHEDULED     => 'future',
		self::PUBLISHED     => 'publish',
	);

	/**
	 * Default colours (tokens.md §2.2 dot colours).
	 *
	 * @var array<string, string>
	 */
	private const DEFAULT_COLORS = array(
		self::DRAFT         => '#7F8A9C',
		self::IN_REVIEW     => '#B97A14',
		self::NEEDS_CHANGES => '#C2402F',
		self::APPROVED      => '#2F80D0',
		self::SCHEDULED     => '#5E7396',
		self::PUBLISHED     => '#0F8A5C',
	);

	/**
	 * Storage.
	 *
	 * @var StatusRepository
	 */
	private StatusRepository $repository;

	/**
	 * The resolved list for this request.
	 *
	 * @var list<Status>|null
	 * @phpstan-var list<Status>|null
	 */
	private ?array $cache = null;

	/**
	 * Build the registry.
	 *
	 * @param StatusRepository $repository Storage.
	 */
	public function __construct( StatusRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * The six built-ins with their default labels and colours.
	 *
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<StatusRow>
	 */
	public static function defaults(): array {
		$labels = self::default_labels();
		$rows   = array();

		foreach ( self::BUILTINS as $position => $slug ) {
			$rows[] = array(
				'slug'     => $slug,
				'label'    => $labels[ $slug ],
				'color'    => self::DEFAULT_COLORS[ $slug ],
				'builtin'  => true,
				'position' => $position,
			);
		}

		return $rows;
	}

	/**
	 * Default built-in labels.
	 *
	 * @return array<string, string>
	 */
	public static function default_labels(): array {
		return array(
			self::DRAFT         => __( 'Draft', 'editorialorbit' ),
			self::IN_REVIEW     => __( 'In review', 'editorialorbit' ),
			self::NEEDS_CHANGES => __( 'Needs changes', 'editorialorbit' ),
			self::APPROVED      => __( 'Approved', 'editorialorbit' ),
			self::SCHEDULED     => __( 'Scheduled', 'editorialorbit' ),
			self::PUBLISHED     => __( 'Published', 'editorialorbit' ),
		);
	}

	/**
	 * Every status in order, after the `eorb_task_statuses` filter.
	 *
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<Status>
	 */
	public function all(): array {
		if ( null !== $this->cache ) {
			return $this->cache;
		}

		$rows = $this->stored();

		/**
		 * Filters the editorial statuses (EO-SET-002).
		 *
		 * @param array $statuses List of `{slug, label, color, builtin, position}`.
		 */
		$rows = self::normalise( (array) apply_filters( 'eorb_task_statuses', $rows ) );

		$this->cache = array_map(
			static fn( array $row ): array => $row + array(
				'post_status' => self::post_status_of( $row['slug'] ),
				'derived'     => self::NEEDS_CHANGES === $row['slug'],
			),
			$rows
		);

		return $this->cache;
	}

	/**
	 * The stored statuses, built-ins always present, in order (no filter).
	 *
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<StatusRow>
	 */
	public function stored(): array {
		$raw = $this->repository->load();

		return self::normalise( is_array( $raw ) ? $raw : self::defaults() );
	}

	/**
	 * Forget the resolved list (after a save).
	 */
	public function flush(): void {
		$this->cache = null;
	}

	/**
	 * One status.
	 *
	 * @param string $slug Status slug.
	 * @return array<string, mixed>|null
	 * @phpstan-return Status|null
	 */
	public function get( string $slug ): ?array {
		foreach ( $this->all() as $status ) {
			if ( $status['slug'] === $slug ) {
				return $status;
			}
		}

		return null;
	}

	/**
	 * Whether the status exists.
	 *
	 * @param string $slug Status slug.
	 */
	public function exists( string $slug ): bool {
		return null !== $this->get( $slug );
	}

	/**
	 * Whether a task can be given this status (exists and isn't derived).
	 *
	 * @param string $slug Status slug.
	 */
	public function is_selectable( string $slug ): bool {
		return self::NEEDS_CHANGES !== $slug && $this->exists( $slug );
	}

	/**
	 * Whether the status is Draft or a custom status ordered before In review (R51a): the
	 * statuses a new task may start in and a task without a post may hold (Plan rule 5).
	 *
	 * @param string $slug Status slug.
	 */
	public function is_before_review( string $slug ): bool {
		if ( self::DRAFT === $slug ) {
			return true;
		}

		$status = $this->get( $slug );
		$review = $this->get( self::IN_REVIEW );

		return null !== $status && null !== $review && ! $status['builtin'] && $status['position'] < $review['position'];
	}

	/**
	 * The label of a status, with Needs changes for a sent-back draft.
	 *
	 * @param string $slug         Status slug.
	 * @param bool   $is_sent_back Whether the task was sent back.
	 */
	public function label( string $slug, bool $is_sent_back = false ): string {
		if ( self::DRAFT === $slug && $is_sent_back ) {
			$slug = self::NEEDS_CHANGES;
		}

		$status = $this->get( $slug );

		return null === $status ? $slug : $status['label'];
	}

	/**
	 * The post status a task status puts on the linked post.
	 *
	 * @param string $slug Task status.
	 */
	public static function post_status_of( string $slug ): string {
		return self::CORE_POST_STATUS[ $slug ] ?? self::PREFIX . $slug;
	}

	/**
	 * The task status a post status stands for, or null when it isn't one of ours
	 * (`pending`, `private`, `trash`, `eorb-preview`, unknown `eorb-*`).
	 *
	 * @param string $post_status Post status.
	 */
	public function task_status_of( string $post_status ): ?string {
		switch ( $post_status ) {
			case 'draft':
			case 'auto-draft':
				return self::DRAFT;
			case 'future':
				return self::SCHEDULED;
			case 'publish':
				return self::PUBLISHED;
		}

		if ( 0 !== strpos( $post_status, self::PREFIX ) ) {
			return null;
		}

		$slug = substr( $post_status, strlen( self::PREFIX ) );

		return $this->is_selectable( $slug ) ? $slug : null;
	}

	/**
	 * `init`: register `eorb-in-review`, `eorb-approved`, every custom `eorb-<slug>` and the
	 * non-public `eorb-preview` (data-model.md §4). Pitch and Brief are never registered.
	 */
	public function register_post_statuses(): void {
		foreach ( $this->all() as $status ) {
			if ( isset( self::CORE_POST_STATUS[ $status['slug'] ] ) ) {
				continue;
			}

			register_post_status(
				$status['post_status'],
				array(
					'label'                     => $status['label'],
					'public'                    => false,
					'protected'                 => true,
					'internal'                  => false,
					'exclude_from_search'       => true,
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
					'label_count'               => self::label_count( $status['label'] ),
				)
			);
		}

		register_post_status(
			self::PREVIEW,
			array(
				'label'                     => __( 'Preview', 'editorialorbit' ),
				'public'                    => false,
				'protected'                 => true,
				'internal'                  => false,
				'exclude_from_search'       => true,
				'show_in_admin_all_list'    => false,
				'show_in_admin_status_list' => false,
			)
		);
	}

	/**
	 * `display_post_states`: show the EditorialOrbit status on post lists (hooks.md §2).
	 *
	 * @param mixed $states Post states.
	 * @param mixed $post   Post.
	 * @return mixed
	 */
	public function post_states( $states, $post ) {
		if ( ! is_array( $states ) || ! $post instanceof \WP_Post ) {
			return $states;
		}

		$slug = $this->task_status_of( (string) $post->post_status );
		if ( null !== $slug && 0 === strpos( (string) $post->post_status, self::PREFIX ) ) {
			$states['eorb_status'] = $this->label( $slug );
		}

		return $states;
	}

	/**
	 * Clean a list into stored rows: valid entries only, built-ins always present, sorted by
	 * position and renumbered from 0.
	 *
	 * @param array<mixed> $rows Raw rows.
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<StatusRow>
	 */
	public static function normalise( array $rows ): array {
		$defaults = array();
		foreach ( self::defaults() as $default ) {
			$defaults[ $default['slug'] ] = $default;
		}

		$clean = array();
		foreach ( array_values( $rows ) as $index => $row ) {
			if ( ! is_array( $row ) || ! isset( $row['slug'] ) || ! is_string( $row['slug'] ) ) {
				continue;
			}

			$slug = $row['slug'];
			if ( isset( $clean[ $slug ] ) || 1 !== preg_match( self::SLUG_PATTERN, $slug ) ) {
				continue;
			}

			$builtin = isset( $defaults[ $slug ] );
			if ( ! $builtin && in_array( $slug, self::RESERVED, true ) ) {
				continue;
			}

			$label = isset( $row['label'] ) && is_string( $row['label'] ) && '' !== trim( $row['label'] )
				? $row['label']
				: ( $builtin ? $defaults[ $slug ]['label'] : $slug );
			$color = isset( $row['color'] ) && is_string( $row['color'] ) && 1 === preg_match( self::COLOR_PATTERN, $row['color'] )
				? $row['color']
				: ( $builtin ? $defaults[ $slug ]['color'] : '#7F8A9C' );

			$clean[ $slug ] = array(
				'slug'     => $slug,
				'label'    => $label,
				'color'    => $color,
				'builtin'  => $builtin,
				'position' => isset( $row['position'] ) && is_numeric( $row['position'] ) ? (int) $row['position'] : $index,
			);
		}

		foreach ( $defaults as $slug => $default ) {
			if ( ! isset( $clean[ $slug ] ) ) {
				$clean[ $slug ] = $default;
			}
		}

		$list = array_values( $clean );
		usort(
			$list,
			static fn( array $a, array $b ): int => $a['position'] <=> $b['position']
		);

		foreach ( $list as $position => $row ) {
			$list[ $position ]['position'] = $position;
		}

		return $list;
	}

	/**
	 * A `label_count` for a status label that isn't a literal string.
	 *
	 * @param string $label Label.
	 * @return array<int|string, string|null>
	 */
	private static function label_count( string $label ): array {
		$text = $label . ' <span class="count">(%s)</span>';

		return array(
			0          => $text,
			1          => $text,
			'singular' => $text,
			'plural'   => $text,
			'context'  => null,
			'domain'   => null,
		);
	}
}
