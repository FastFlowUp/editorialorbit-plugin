<?php
/**
 * The range, comparison and filters every report shares (EO-ANA-001, EO-ANA-019, EO-ANA-022).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Reports;

use DateTimeImmutable;
use DateTimeZone;
use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

/**
 * Parsed once per request (or from a saved report's state) and handed to the report services.
 * Dates are calendar days in the site time zone (`Y-m-d`), both ends included (ANA rule 8).
 *
 * Filters: campaign (+ `include_sub_campaigns`, default on), label (term_taxonomy IDs),
 * author, post type, workflow, WordPress categories and tags (term IDs), word count range
 * (from `eorb_contents.word_count`, the count stored at the last content sync) and the
 * publish date range.
 */
final class ReportFilters {

	public const COMPARES = array( 'previous', 'last_year', 'none' );

	/**
	 * Longest range a report accepts, in days (16 months, the Search Console history).
	 */
	public const MAX_DAYS = 490;

	/**
	 * Build the filters. Use from_request() or from_array().
	 *
	 * @param string             $from                  First day, `Y-m-d`.
	 * @param string             $to                    Last day, `Y-m-d`.
	 * @param string             $compare               `previous`, `last_year` or `none`.
	 * @param array<int, string> $post_types           Post types.
	 * @param array<int, int>    $workflows             Workflow IDs.
	 * @param array<int, int>    $authors               User IDs.
	 * @param array<int, int>    $labels                Label term_taxonomy IDs.
	 * @param array<int, int>    $campaigns             Campaign IDs.
	 * @param bool               $include_sub_campaigns Whether sub-campaigns count.
	 * @param array<int, int>    $categories            Category term IDs.
	 * @param array<int, int>    $tags                  Tag term IDs.
	 * @param int|null           $word_count_min        Lowest word count.
	 * @param int|null           $word_count_max        Highest word count.
	 * @param string|null        $published_from        Published on or after, `Y-m-d`.
	 * @param string|null        $published_to          Published on or before, `Y-m-d`.
	 * @param string|null        $range                 Relative range key the dates came from (`last_28_days`), kept for saved reports.
	 * @param bool|null          $ai_assisted           Only tasks with (true) or without (false) AI help (EO-AI-015); null for either.
	 */
	public function __construct(
		public readonly string $from,
		public readonly string $to,
		public readonly string $compare = 'previous',
		public readonly array $post_types = array(),
		public readonly array $workflows = array(),
		public readonly array $authors = array(),
		public readonly array $labels = array(),
		public readonly array $campaigns = array(),
		public readonly bool $include_sub_campaigns = true,
		public readonly array $categories = array(),
		public readonly array $tags = array(),
		public readonly ?int $word_count_min = null,
		public readonly ?int $word_count_max = null,
		public readonly ?string $published_from = null,
		public readonly ?string $published_to = null,
		public readonly ?string $range = null,
		public readonly ?bool $ai_assisted = null
	) {}

	/**
	 * Relative ranges a saved report may keep (EO-ANA-018: computed from today when opened).
	 *
	 * @return array<string, int> Key => days, ending yesterday-inclusive today.
	 */
	public static function relative_ranges(): array {
		return array(
			'last_7_days'  => 7,
			'last_28_days' => 28,
			'last_90_days' => 90,
		);
	}

	/**
	 * Read and check the request's parameters.
	 *
	 * @param array<string, mixed> $params       Request parameters.
	 * @param int                  $default_days Range when none is given: the last N days ending today.
	 * @param string               $default_compare Comparison when none is given.
	 * @throws RestError `400 rest_invalid_param` with the field messages.
	 */
	public static function from_params( array $params, int $default_days = 28, string $default_compare = 'previous' ): self {
		$errors = array();
		$today  = self::today();
		$range  = isset( $params['range'] ) && is_string( $params['range'] ) && isset( self::relative_ranges()[ $params['range'] ] ) ? $params['range'] : null;

		if ( null !== $range && ! isset( $params['from'] ) ) {
			$days = self::relative_ranges()[ $range ];
			$to   = $today;
			$from = self::shift( $today, -( $days - 1 ) );
		} else {
			$to   = self::date_param( $params, 'to', $today, $errors );
			$from = self::date_param( $params, 'from', self::shift( $to, -( $default_days - 1 ) ), $errors );
		}

		if ( ! isset( $errors['from'] ) && ! isset( $errors['to'] ) ) {
			if ( $from > $to ) {
				$errors['from'] = __( 'The start date must be on or before the end date.', 'editorialorbit' );
			} elseif ( self::span( $from, $to ) > self::MAX_DAYS ) {
				$errors['from'] = __( 'Choose a range of 16 months or less.', 'editorialorbit' );
			}
		}

		$compare = $params['compare'] ?? $default_compare;
		if ( is_bool( $compare ) || 'true' === $compare || '1' === $compare ) {
			$compare = ( false === $compare ) ? 'none' : 'previous';
		} elseif ( 'false' === $compare || '0' === $compare ) {
			$compare = 'none';
		}
		if ( ! is_string( $compare ) || ! in_array( $compare, self::COMPARES, true ) ) {
			$errors['compare'] = __( 'Compare with the previous period, the same period last year or nothing.', 'editorialorbit' );
			$compare           = 'previous';
		}

		$word_min = self::int_or_null( $params, 'word_count_min', $errors );
		$word_max = self::int_or_null( $params, 'word_count_max', $errors );
		if ( null !== $word_min && null !== $word_max && $word_min > $word_max ) {
			$errors['word_count_min'] = __( 'The lowest word count must be at most the highest.', 'editorialorbit' );
		}

		$published_from = isset( $params['published_from'] ) && '' !== $params['published_from'] ? self::date_param( $params, 'published_from', '', $errors ) : null;
		$published_to   = isset( $params['published_to'] ) && '' !== $params['published_to'] ? self::date_param( $params, 'published_to', '', $errors ) : null;

		$post_types = array();
		foreach ( self::list_param( $params, 'post_type' ) as $type ) {
			$type = sanitize_key( (string) $type );
			if ( '' === $type || strlen( $type ) > 20 ) {
				$errors['post_type'] = __( 'Choose a post type.', 'editorialorbit' );
				continue;
			}
			$post_types[] = $type;
		}

		if ( array() !== $errors ) {
			/* translators: %s: comma-separated field names. */
			$message = sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) );
			throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => $errors ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error, not HTML.
		}

		return new self(
			$from,
			$to,
			$compare,
			array_values( array_unique( $post_types ) ),
			self::ids( $params, 'workflow' ),
			self::ids( $params, 'author' ),
			self::ids( $params, 'label' ),
			self::ids( $params, 'campaign' ),
			! isset( $params['include_sub_campaigns'] ) || (bool) rest_sanitize_boolean( is_scalar( $params['include_sub_campaigns'] ) ? (string) $params['include_sub_campaigns'] : '' ),
			self::ids( $params, 'category' ),
			self::ids( $params, 'tag' ),
			$word_min,
			$word_max,
			$published_from,
			$published_to,
			$range,
			self::yes_no( $params['ai_assisted'] ?? null )
		);
	}

	/**
	 * These filters, after checking that the current user may view each chosen campaign: the
	 * figures of a hidden campaign are as private as its title.
	 *
	 * @throws RestError `404 eorb_not_found` for a campaign the reader can't see.
	 */
	public function for_reader(): self {
		foreach ( $this->campaigns as $campaign_id ) {
			if ( ! current_user_can( 'eorb_view_campaign', $campaign_id ) ) {
				throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error, not HTML.
			}
		}

		return $this;
	}

	/**
	 * `yes` / `no` (or a boolean) as a filter value; anything else means either.
	 *
	 * @param mixed $value Parameter.
	 */
	private static function yes_no( $value ): ?bool {
		if ( true === $value || 'yes' === $value || '1' === $value || 1 === $value || 'true' === $value ) {
			return true;
		}
		if ( false === $value || 'no' === $value || '0' === $value || 0 === $value || 'false' === $value ) {
			return false;
		}

		return null;
	}

	/**
	 * Filters from a saved state (saved report, export definition). A relative range is
	 * computed from today (EO-ANA-018).
	 *
	 * @param array<string, mixed> $state Stored state.
	 * @param int                  $default_days Range when none is stored.
	 */
	public static function from_array( array $state, int $default_days = 28 ): self {
		if ( isset( $state['range'] ) && is_string( $state['range'] ) && isset( self::relative_ranges()[ $state['range'] ] ) ) {
			unset( $state['from'], $state['to'] );
		}

		try {
			return self::from_params( $state, $default_days );
		} catch ( RestError $error ) {
			unset( $error );
			$today = self::today();

			return new self( self::shift( $today, -( $default_days - 1 ) ), $today );
		}
	}

	/**
	 * The parameters that rebuild these filters (saved reports, exports).
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$out = array(
			'compare'               => $this->compare,
			'post_type'             => $this->post_types,
			'workflow'              => $this->workflows,
			'author'                => $this->authors,
			'label'                 => $this->labels,
			'campaign'              => $this->campaigns,
			'include_sub_campaigns' => $this->include_sub_campaigns,
			'category'              => $this->categories,
			'tag'                   => $this->tags,
			'word_count_min'        => $this->word_count_min,
			'word_count_max'        => $this->word_count_max,
			'published_from'        => $this->published_from,
			'published_to'          => $this->published_to,
			'ai_assisted'           => null === $this->ai_assisted ? null : ( $this->ai_assisted ? 'yes' : 'no' ),
		);
		if ( null !== $this->range ) {
			$out['range'] = $this->range;
		} else {
			$out['from'] = $this->from;
			$out['to']   = $this->to;
		}

		return array_filter( $out, static fn( $value ): bool => null !== $value && array() !== $value );
	}

	/**
	 * The same filters over another range (comparison windows, task summaries).
	 *
	 * @param string $from First day.
	 * @param string $to   Last day.
	 */
	public function with_range( string $from, string $to ): self {
		return new self( $from, $to, $this->compare, $this->post_types, $this->workflows, $this->authors, $this->labels, $this->campaigns, $this->include_sub_campaigns, $this->categories, $this->tags, $this->word_count_min, $this->word_count_max, $this->published_from, $this->published_to, null, $this->ai_assisted );
	}

	/**
	 * The same range with other campaigns (campaign Analytics tab).
	 *
	 * @param array<int, int> $campaigns Campaign IDs.
	 * @param bool            $include_sub Whether sub-campaigns count.
	 */
	public function with_campaigns( array $campaigns, bool $include_sub ): self {
		return new self( $this->from, $this->to, $this->compare, $this->post_types, $this->workflows, $this->authors, $this->labels, $campaigns, $include_sub, $this->categories, $this->tags, $this->word_count_min, $this->word_count_max, $this->published_from, $this->published_to, $this->range, $this->ai_assisted );
	}

	/**
	 * The same filters with other labels (question charts).
	 *
	 * @param array<int, int> $labels Label term_taxonomy IDs.
	 */
	public function with_labels( array $labels ): self {
		return new self( $this->from, $this->to, $this->compare, $this->post_types, $this->workflows, $this->authors, $labels, $this->campaigns, $this->include_sub_campaigns, $this->categories, $this->tags, $this->word_count_min, $this->word_count_max, $this->published_from, $this->published_to, $this->range, $this->ai_assisted );
	}

	/**
	 * Number of days in the range.
	 */
	public function days(): int {
		return self::span( $this->from, $this->to );
	}

	/**
	 * The comparison window, or null when comparing is off (EO-ANA-019): the same number of
	 * days just before the range, or the same dates a year earlier.
	 */
	public function previous(): ?self {
		if ( 'none' === $this->compare ) {
			return null;
		}

		if ( 'last_year' === $this->compare ) {
			return $this->with_range( self::shift_years( $this->from, -1 ), self::shift_years( $this->to, -1 ) );
		}

		$days = $this->days();

		return $this->with_range( self::shift( $this->from, -$days ), self::shift( $this->from, -1 ) );
	}

	/**
	 * Whether any content filter is set (not the range).
	 */
	public function has_filters(): bool {
		return array() !== $this->post_types || array() !== $this->workflows || array() !== $this->authors
			|| array() !== $this->labels || array() !== $this->campaigns || array() !== $this->categories
			|| array() !== $this->tags || null !== $this->word_count_min || null !== $this->word_count_max
			|| null !== $this->published_from || null !== $this->published_to || null !== $this->ai_assisted;
	}

	/**
	 * The range as UTC database bounds: `[from 00:00 site time, the day after to 00:00 site time)`.
	 *
	 * @return array{0: string, 1: string}
	 */
	public function utc_bounds(): array {
		return array( self::site_day_to_utc( $this->from ), self::site_day_to_utc( self::shift( $this->to, 1 ) ) );
	}

	/**
	 * Every day of the range, oldest first.
	 *
	 * @return list<string>
	 */
	public function each_day(): array {
		$days = array();
		for ( $day = $this->from; $day <= $this->to; $day = self::shift( $day, 1 ) ) {
			$days[] = $day;
		}

		return $days;
	}

	/**
	 * Today in the site time zone, `Y-m-d`. Filterable in tests through `eorb_reports_today`.
	 */
	public static function today(): string {
		/**
		 * Filters "today" for reports (tests pin it).
		 *
		 * @param string $today `Y-m-d`, site time zone.
		 */
		$today = apply_filters( 'eorb_reports_today', ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d' ) );

		return is_string( $today ) && self::is_date( $today ) ? $today : gmdate( 'Y-m-d' );
	}

	/**
	 * A day shifted by a number of days.
	 *
	 * @param string $day  `Y-m-d`.
	 * @param int    $days Days to add (negative to go back).
	 */
	public static function shift( string $day, int $days ): string {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, new DateTimeZone( 'UTC' ) );
		if ( false === $date ) {
			return $day;
		}

		return $date->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d' );
	}

	/**
	 * A day shifted by whole years (29 Feb becomes 28 Feb).
	 *
	 * @param string $day   `Y-m-d`.
	 * @param int    $years Years to add.
	 */
	public static function shift_years( string $day, int $years ): string {
		[ $y, $m, $d ] = array_map( 'intval', explode( '-', $day ) );
		$y            += $years;
		$d             = min( $d, (int) gmdate( 't', (int) gmmktime( 0, 0, 0, $m, 1, $y ) ) );

		return sprintf( '%04d-%02d-%02d', $y, $m, $d );
	}

	/**
	 * Days from `$from` to `$to`, both included.
	 *
	 * @param string $from First day.
	 * @param string $to   Last day.
	 */
	public static function span( string $from, string $to ): int {
		$a = DateTimeImmutable::createFromFormat( '!Y-m-d', $from, new DateTimeZone( 'UTC' ) );
		$b = DateTimeImmutable::createFromFormat( '!Y-m-d', $to, new DateTimeZone( 'UTC' ) );
		if ( false === $a || false === $b ) {
			return 0;
		}

		return (int) round( ( $b->getTimestamp() - $a->getTimestamp() ) / DAY_IN_SECONDS ) + 1;
	}

	/**
	 * Midnight of a site-time day, as a UTC database value.
	 *
	 * @param string $day `Y-m-d`.
	 */
	public static function site_day_to_utc( string $day ): string {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() );
		if ( false === $date ) {
			return $day . ' 00:00:00';
		}

		return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * The site-time day of a UTC database value.
	 *
	 * @param string|null $utc Database value.
	 */
	public static function utc_to_site_day( ?string $utc ): ?string {
		if ( null === $utc || '' === $utc || str_starts_with( $utc, '0000' ) ) {
			return null;
		}
		$date = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $utc, new DateTimeZone( 'UTC' ) );

		return false === $date ? null : $date->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}

	/**
	 * Whether a string is a real `Y-m-d` date.
	 *
	 * @param string $value Value.
	 */
	public static function is_date( string $value ): bool {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return false;
		}

		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * A date parameter, or its default.
	 *
	 * @param array<string, mixed>  $params  Parameters.
	 * @param string                $key     Key.
	 * @param string                $fallback Default.
	 * @param array<string, string> $errors  Errors, by key.
	 */
	private static function date_param( array $params, string $key, string $fallback, array &$errors ): string {
		if ( ! isset( $params[ $key ] ) || '' === $params[ $key ] ) {
			return $fallback;
		}
		$value = is_string( $params[ $key ] ) ? substr( $params[ $key ], 0, 10 ) : '';
		if ( ! self::is_date( $value ) ) {
			$errors[ $key ] = __( 'Enter a date as YYYY-MM-DD.', 'editorialorbit' );
			return $fallback;
		}

		return $value;
	}

	/**
	 * A non-negative integer parameter, or null.
	 *
	 * @param array<string, mixed>  $params Parameters.
	 * @param string                $key    Key.
	 * @param array<string, string> $errors Errors, by key.
	 */
	private static function int_or_null( array $params, string $key, array &$errors ): ?int {
		if ( ! isset( $params[ $key ] ) || '' === $params[ $key ] ) {
			return null;
		}
		$value = $params[ $key ];
		if ( ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value >= 0 && (int) $value <= 1000000 ) {
			return (int) $value;
		}
		$errors[ $key ] = __( 'Enter a whole number.', 'editorialorbit' );

		return null;
	}

	/**
	 * A list parameter (`key[]=1&key[]=2` or `key=1,2`).
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @param string               $key    Key.
	 * @return list<mixed>
	 */
	private static function list_param( array $params, string $key ): array {
		$value = $params[ $key ] ?? array();
		if ( is_string( $value ) || is_int( $value ) ) {
			$value = '' === $value ? array() : explode( ',', (string) $value );
		}

		return is_array( $value ) ? array_values( $value ) : array();
	}

	/**
	 * Positive integer IDs of a list parameter.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @param string               $key    Key.
	 * @return list<int>
	 */
	private static function ids( array $params, string $key ): array {
		$ids = array();
		foreach ( self::list_param( $params, $key ) as $value ) {
			$id = is_numeric( $value ) ? (int) $value : 0;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}
}
