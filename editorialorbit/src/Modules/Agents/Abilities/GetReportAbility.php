<?php
/**
 * `get-report` / `eorb_get_report`: the figures a Reports screen shows the person (EO-AGT-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use Closure;
use DateTimeImmutable;
use Exception;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON to agents, never as HTML.

/**
 * Calls the report's own route as the person, so read access per row applies (ANA rule 6), and
 * returns at most 100 rows with a link to the screen. Performance reports need Analytics
 * connected; `team` (the operations report) always works.
 */
final class GetReportAbility extends Ability {

	/**
	 * Report → [route, screen tab].
	 */
	private const ROUTES = array(
		'overview'       => array( '/reports/overview', 'overview' ),
		'content'        => array( '/reports/content', 'content' ),
		'search'         => array( '/reports/search', 'search' ),
		'losing-traffic' => array( '/analytics/decay', 'losing-traffic' ),
		'ai-assistants'  => array( '/analytics/ai-referrals', 'ai-assistants' ),
		'team'           => array( '/reports/operations', 'operations' ),
	);

	/**
	 * Build the ability.
	 *
	 * @param RestBridge $rest      REST routes.
	 * @param Closure    $connected Whether Analytics is connected.
	 */
	public function __construct( RestBridge $rest, private Closure $connected ) {
		parent::__construct( $rest );
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'get-report';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'Read a report', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return 'Read a report as the Reports screen shows it to you: overview, content, search, losing-traffic, ai-assistants or team (workflow and deadline stats). Range up to 16 months; at most 100 rows. Use it to answer questions such as "which posts lost traffic this month?".';
	}

	/**
	 * {@inheritDoc}
	 */
	public function kind(): string {
		return 'read';
	}

	/**
	 * {@inheritDoc}
	 */
	public function refusal_phrase(): string {
		return __( 'read reports', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function input_properties(): array {
		return array(
			'report'   => array(
				'type' => 'string',
				'enum' => array_keys( self::ROUTES ),
			),
			'from'     => array(
				'type'   => 'string',
				'format' => 'date',
			),
			'to'       => array(
				'type'   => 'string',
				'format' => 'date',
			),
			'group_by' => array(
				'type' => 'string',
				'enum' => array( 'post', 'campaign', 'label', 'author' ),
			),
			'campaign' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'limit'    => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 25,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function required(): array {
		return array( 'report' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function output_schema(): array {
		return self::object(
			array(
				'report' => array( 'type' => 'string' ),
				'range'  => self::object(
					array(
						'from' => array( 'type' => array( 'string', 'null' ) ),
						'to'   => array( 'type' => array( 'string', 'null' ) ),
					),
					array( 'from', 'to' )
				),
				'totals' => array(
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'number' ),
				),
				'change' => array(
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => array( 'number', 'null' ) ),
				),
				'rows'   => array(
					'type'     => 'array',
					'maxItems' => 100,
					'items'    => array( 'type' => 'object' ),
				),
				'url'    => array( 'type' => 'string' ),
			),
			array( 'report', 'range', 'totals', 'change', 'rows', 'url' )
		);
	}

	/**
	 * Whether the person has the capabilities the route needs.
	 *
	 * @param WP_User $user Person.
	 */
	public function available_to( WP_User $user ): bool {
		return user_can( $user, 'eorb_view_analytics' );
	}

	/**
	 * Do the work as the current user.
	 *
	 * @param array<string, mixed> $args Validated arguments.
	 * @throws AbilityError On a refusal or failure.
	 * @throws InvalidArguments When an argument can't be used.
	 */
	public function execute( array $args ): AbilityResult {
		$report = (string) $args['report'];
		$limit  = (int) ( $args['limit'] ?? 25 );
		$query  = array();
		foreach ( array( 'from', 'to' ) as $key ) {
			if ( isset( $args[ $key ] ) ) {
				$query[ $key ] = (string) $args[ $key ];
			}
		}
		if ( isset( $query['from'], $query['to'] ) ) {
			try {
				$months = ( new DateTimeImmutable( $query['from'] ) )->diff( new DateTimeImmutable( $query['to'] ) );
			} catch ( Exception $error ) {
				throw new InvalidArguments( 'from', 'Use dates as YYYY-MM-DD.' );
			}
			if ( $months->invert || $months->y * 12 + $months->m > 16 || ( 16 === $months->y * 12 + $months->m && $months->d > 0 ) ) {
				throw new InvalidArguments( 'to', 'Choose a range of 16 months or less, ending after it starts.' );
			}
		}
		if ( isset( $args['campaign'] ) ) {
			$query['campaign'] = array( (int) $args['campaign'] );
		}
		if ( isset( $args['group_by'] ) ) {
			$query['group_by'] = (string) $args['group_by'];
		}
		$query['per_page'] = $limit;

		[ $route, $tab ] = self::ROUTES[ $report ];
		if ( 'team' !== $report && ( ! ( $this->connected )() || ! $this->rest->has_route( $route ) ) ) {
			throw new AbilityError( 'eorb_analytics_not_connected', __( 'Analytics isn\'t connected on this site', 'editorialorbit' ) );
		}

		$data = $this->rest->call( 'GET', $route, $query );
		$data = is_array( $data ) ? $data : array();

		$totals = array();
		$change = array();
		foreach ( (array) ( $data['kpis'] ?? $data['totals'] ?? $data['summary'] ?? array() ) as $metric => $value ) {
			if ( is_numeric( $value ) ) {
				$totals[ (string) $metric ] = $value + 0;
				continue;
			}
			if ( is_array( $value ) ) {
				$current = $value['value'] ?? $value['current'] ?? $value['total'] ?? null;
				if ( is_numeric( $current ) ) {
					$totals[ (string) $metric ] = $current + 0;
					$delta                      = $value['change'] ?? $value['delta'] ?? null;
					$change[ (string) $metric ] = is_numeric( $delta ) ? $delta + 0 : null;
				}
			}
		}

		$rows = $data['rows'] ?? $data['items'] ?? $data['top_content'] ?? $data['posts'] ?? $data['assistants'] ?? null;
		if ( null === $rows && array_is_list( $data ) ) {
			$rows = $data;
		}
		$rows = array_slice( array_values( array_filter( is_array( $rows ) ? $rows : array(), 'is_array' ) ), 0, $limit );

		$range = is_array( $data['range'] ?? null ) ? $data['range'] : array();

		return new AbilityResult(
			array(
				'report' => $report,
				'range'  => array(
					'from' => isset( $range['from'] ) ? (string) $range['from'] : ( $query['from'] ?? null ),
					'to'   => isset( $range['to'] ) ? (string) $range['to'] : ( $query['to'] ?? null ),
				),
				'totals' => (object) $totals,
				'change' => (object) $change,
				'rows'   => $rows,
				'url'    => admin_url( 'admin.php?page=eorb-reports&tab=' . $tab ),
			),
			sprintf(
				/* translators: 1: report, 2: number of rows. */
				__( 'The %1$s report: %2$d rows.', 'editorialorbit' ),
				$report,
				count( $rows )
			) . ( array() === $totals ? '' : ' ' . implode( ', ', array_map( static fn( $k, $v ): string => $k . ' ' . $v, array_keys( $totals ), $totals ) ) )
		);
	}
}
