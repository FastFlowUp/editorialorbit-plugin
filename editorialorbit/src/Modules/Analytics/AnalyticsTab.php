<?php
/**
 * Settings › Analytics connection (SCR-SET-07, EO-SET-011): the keys `PUT /settings/analytics` saves.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics;

use Closure;
use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Credentials are not here: the connect and disconnect routes write them (EO-ANA-002). Saving
 * a GA4 property or Search Console site runs a one-day test query and refuses it with Google's
 * error (EO-ANA-003). The archive can be switched on only when Storage & CDN is on and
 * configured (R3, TC-ANA-007d).
 *
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class AnalyticsTab implements TabSchema {

	/**
	 * Build the tab.
	 *
	 * @param Closure $probe   `fn( string $kind, string $value ): ?string` — Google's error for a property the credentials can't read, or null.
	 * @param Closure $storage `fn(): bool` — whether Storage & CDN is on and configured.
	 * @phpstan-param Closure(string, string): ?string $probe
	 * @phpstan-param Closure(): bool $storage
	 */
	public function __construct( private Closure $probe, private Closure $storage ) {}

	/**
	 * `analytics`.
	 */
	public function key(): string {
		return 'analytics';
	}

	/**
	 * `eorb_manage_integrations`.
	 */
	public function capability(): string {
		return 'eorb_manage_integrations';
	}

	/**
	 * The Reports module.
	 */
	public function module(): ?string {
		return 'analytics';
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		$probe   = $this->probe;
		$storage = $this->storage;

		return array(
			'provider'             => array(
				'type'     => 'custom',
				'default'  => 'google',
				'validate' => static fn( $value ): string => self::one_of( $value, AnalyticsSettings::PROVIDERS, __( 'Choose where the numbers come from.', 'editorialorbit' ) ),
			),
			'oauth_client_id'      => array(
				'type'     => 'custom',
				'default'  => '',
				'constant' => 'EORB_GOOGLE_CLIENT_ID',
				'validate' => static function ( $value ): string {
					$value = is_string( $value ) ? trim( $value ) : '';
					if ( '' !== $value && 1 !== preg_match( '/^[A-Za-z0-9._-]{1,200}\.apps\.googleusercontent\.com$/', $value ) ) {
						throw new InvalidArgumentException( esc_html__( 'Enter the client ID that ends in .apps.googleusercontent.com.', 'editorialorbit' ) ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- only a hint in an error message about the Google client ID format; nothing is loaded from there.
					}
					return $value;
				},
			),
			'oauth_client_secret'  => array(
				'type'     => 'secret',
				'default'  => '',
				'max'      => 100,
				'constant' => 'EORB_GOOGLE_CLIENT_SECRET',
			),
			'ga4_property'         => array(
				'type'     => 'custom',
				'default'  => '',
				'validate' => static function ( $value, $current ) use ( $probe ): string {
					$value = is_string( $value ) ? trim( $value ) : '';
					if ( '' !== $value && 1 !== preg_match( '/^properties\/[0-9]+$/', $value ) ) {
						throw new InvalidArgumentException( esc_html__( 'Choose a Google Analytics property.', 'editorialorbit' ) );
					}
					if ( '' !== $value && $value !== $current ) {
						$error = $probe( 'ga4', $value );
						if ( null !== $error ) {
							throw new InvalidArgumentException( esc_html( $error ) );
						}
					}
					return $value;
				},
			),
			'gsc_site'             => array(
				'type'     => 'custom',
				'default'  => '',
				'validate' => static function ( $value, $current ) use ( $probe ): string {
					$value = is_string( $value ) ? trim( $value ) : '';
					if ( '' !== $value && 1 !== preg_match( '#^(sc-domain:[a-z0-9.-]+|https?://[^\s]+/)$#i', $value ) ) {
						throw new InvalidArgumentException( esc_html__( 'Choose a Search Console site.', 'editorialorbit' ) );
					}
					if ( '' !== $value && $value !== $current ) {
						$error = $probe( 'gsc', $value );
						if ( null !== $error ) {
							throw new InvalidArgumentException( esc_html( $error ) );
						}
					}
					return $value;
				},
			),
			'frequency'            => array(
				'type'     => 'custom',
				'default'  => 4,
				'validate' => static function ( $value ): int {
					$value = is_numeric( $value ) ? (int) $value : 0;
					if ( ! in_array( $value, AnalyticsSettings::FREQUENCIES, true ) ) {
						throw new InvalidArgumentException( esc_html__( 'Choose 1, 2, 4, 8 or 24 times a day.', 'editorialorbit' ) );
					}
					return $value;
				},
			),
			'refetch_days_ga4'     => array(
				'type'    => 'int',
				'default' => 3,
				'min'     => 1,
				'max'     => 14,
			),
			'refetch_days_gsc'     => array(
				'type'    => 'int',
				'default' => 5,
				'min'     => 1,
				'max'     => 14,
			),
			'backfill_days'        => array(
				'type'    => 'int',
				'default' => 90,
				'min'     => 1,
				'max'     => 480,
			),
			'archive_enabled'      => array(
				'type'     => 'custom',
				'default'  => false,
				'validate' => static function ( $value ) use ( $storage ): bool {
					$on = (bool) rest_sanitize_boolean( is_scalar( $value ) ? (string) $value : '' );
					if ( $on && ! $storage() ) {
						throw new InvalidArgumentException( esc_html__( 'Configure Storage & CDN first.', 'editorialorbit' ) );
					}
					return $on;
				},
			),
			'hostnames'            => array(
				'type'      => 'string_list',
				'default'   => array(),
				'pattern'   => '/^[a-z0-9.-]{1,253}$/',
				'max_items' => 50,
			),
			'events'               => array(
				'type'     => 'custom',
				'default'  => array(),
				'validate' => array( self::class, 'validate_events' ),
			),
			'compare_default'      => array(
				'type'     => 'custom',
				'default'  => 'previous',
				'validate' => static fn( $value ): string => self::one_of( $value, array( 'previous', 'last_year', 'none' ), __( 'Choose a comparison.', 'editorialorbit' ) ),
			),
			'gsc_queries_per_post' => array(
				'type'    => 'int',
				'default' => 25,
				'min'     => 5,
				'max'     => 100,
			),
			'decay'                => array(
				'type'     => 'custom',
				'default'  => AnalyticsSettings::DECAY_DEFAULTS,
				'validate' => array( self::class, 'validate_decay' ),
			),
		);
	}

	/**
	 * Event labels and hidden flags: `{event_name: {label, hidden}}`.
	 *
	 * @param mixed $value Submitted.
	 * @return array<string, array{label: string, hidden: bool}>
	 * @throws InvalidArgumentException With a plain message.
	 */
	public static function validate_events( $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( esc_html__( 'Choose how each goal is shown.', 'editorialorbit' ) );
		}
		$out = array();
		foreach ( $value as $name => $event ) {
			$name = (string) $name;
			if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,40}$/', $name ) || ! is_array( $event ) ) {
				throw new InvalidArgumentException( esc_html__( 'Goal names use letters, numbers and underscores.', 'editorialorbit' ) );
			}
			$label = sanitize_text_field( (string) ( $event['label'] ?? '' ) );
			if ( mb_strlen( $label ) > 60 ) {
				throw new InvalidArgumentException( esc_html__( 'Use 60 characters or fewer for a goal name.', 'editorialorbit' ) );
			}
			$out[ $name ] = array(
				'label'  => $label,
				'hidden' => is_scalar( $event['hidden'] ?? false ) && (bool) rest_sanitize_boolean( (string) ( $event['hidden'] ?? '' ) ),
			);
		}

		return $out;
	}

	/**
	 * Losing-traffic settings (settings-schema.md §10 `decay`, TC-ANA-024g).
	 *
	 * @param mixed $value   Submitted.
	 * @param mixed $current Saved.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException With a plain message.
	 */
	public static function validate_decay( $value, $current = array() ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( esc_html__( 'Choose the losing-traffic settings.', 'editorialorbit' ) );
		}
		$merged = array_merge( AnalyticsSettings::DECAY_DEFAULTS, is_array( $current ) ? $current : array(), $value );
		$ranges = array(
			'drop_pct'            => array( 10, 90, __( 'Use a drop from 10 to 90%.', 'editorialorbit' ) ),
			'min_clicks'          => array( 10, 10000, __( 'Use 10 to 10,000 clicks.', 'editorialorbit' ) ),
			'min_click_drop'      => array( 1, 1000000, __( 'Use at least 1.', 'editorialorbit' ) ),
			'min_views'           => array( 50, 100000, __( 'Use 50 to 100,000 page views.', 'editorialorbit' ) ),
			'min_view_drop'       => array( 1, 1000000, __( 'Use at least 1.', 'editorialorbit' ) ),
			'min_age_days'        => array( 30, 730, __( 'Use 30 to 730 days.', 'editorialorbit' ) ),
			'seasonal_margin_pts' => array( 5, 50, __( 'Use 5 to 50 points.', 'editorialorbit' ) ),
		);
		foreach ( $ranges as $key => [ $min, $max, $message ] ) {
			$number = $merged[ $key ];
			if ( ! is_numeric( $number ) || (int) $number != $number || (int) $number < $min || (int) $number > $max ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "5" and 5 are the same whole number.
				throw new InvalidArgumentException( esc_html( $message ) );
			}
			$merged[ $key ] = (int) $number;
		}
		if ( ! in_array( (int) $merged['window_days'], array( 14, 28, 56 ), true ) ) {
			throw new InvalidArgumentException( esc_html__( 'Compare 14, 28 or 56 days.', 'editorialorbit' ) );
		}
		$merged['window_days'] = (int) $merged['window_days'];
		$template              = $merged['template_id'];
		if ( null !== $template && '' !== $template && 0 !== (int) $template ) {
			$merged['template_id'] = (int) $template;
		} else {
			$merged['template_id'] = null;
		}
		$merged['enabled'] = (bool) rest_sanitize_boolean( is_scalar( $merged['enabled'] ) ? (string) $merged['enabled'] : '' );
		$merged['notify']  = (bool) rest_sanitize_boolean( is_scalar( $merged['notify'] ) ? (string) $merged['notify'] : '' );

		return array_intersect_key( $merged, AnalyticsSettings::DECAY_DEFAULTS );
	}

	/**
	 * An allowed string.
	 *
	 * @param mixed              $value   Value.
	 * @param array<int, string> $allowed Allowed.
	 * @param string             $message Error.
	 * @throws InvalidArgumentException When not allowed.
	 */
	private static function one_of( $value, array $allowed, string $message ): string {
		if ( ! is_string( $value ) || ! in_array( $value, $allowed, true ) ) {
			throw new InvalidArgumentException( esc_html( $message ) );
		}

		return $value;
	}
}
