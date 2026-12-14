<?php
/**
 * `run-checks` / `eorb_run_checks`: the approval check, SEO and readability, blocked terms,
 * disclosures, AI search readiness and brand voice (EO-AGT-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents\Abilities;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what the screens read: `GET /tasks/{id}/run` (gate and checklist), the stored editor
 * analysis on `GET /tasks/{id}/content`, `POST /brand-rules/check` (blocked terms, disclosures)
 * and the stored results of `GET /tasks/{id}/checks` (AI search readiness, brand voice). No AI
 * provider is called unless `include_ai`, which runs the brand check in the same call through
 * `POST /tasks/{id}/checks/brand-voice` with `wait` (AI cap, rate limits and timeout apply) and
 * returns its fresh result; when it can't run, the latest stored result is returned with a note
 * saying why. A check whose module is off is left out.
 */
final class RunChecksAbility extends Ability {

	public const CHECKS = array( 'approval_check', 'seo', 'readability', 'blocked_terms', 'disclosures', 'ai_search_readiness', 'brand_voice' );

	/**
	 * Checks that stop approval or publishing when they fail.
	 */
	private const BLOCKING = array( 'approval_check', 'blocked_terms', 'disclosures' );

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'run-checks';
	}

	/**
	 * {@inheritDoc}
	 */
	public function title(): string {
		return __( 'Run checks', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return 'Run the approval check, SEO and readability, blocked terms, required disclosures, AI search readiness and the latest brand-voice result for a task. Each result says pass or fail with plain advice; "blocking" lists what stops approval. include_ai re-runs the brand-voice check with the site\'s AI provider (counts against the AI limit).';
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
		return __( 'run checks', 'editorialorbit' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function open_world(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function annotations(): array {
		return array(
			'readOnlyHint'  => true,
			'openWorldHint' => true,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function input_properties(): array {
		return array(
			'task'       => self::task_ref(),
			'checks'     => array(
				'type'  => 'array',
				'items' => array(
					'type' => 'string',
					'enum' => self::CHECKS,
				),
			),
			'include_ai' => array(
				'type'    => 'boolean',
				'default' => false,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function required(): array {
		return array( 'task' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function output_schema(): array {
		return self::object(
			array(
				'task'     => self::task_summary_schema(),
				'results'  => array(
					'type'  => 'array',
					'items' => self::check_result_schema(),
				),
				'blocking' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			),
			array( 'task', 'results', 'blocking' )
		);
	}

	/**
	 * Whether the person has the capabilities the route needs.
	 *
	 * @param WP_User $user Person.
	 */
	public function available_to( WP_User $user ): bool {
		return user_can( $user, 'eorb_view_plan' );
	}

	/**
	 * Do the work as the current user.
	 *
	 * @param array<string, mixed> $args Validated arguments.
	 * @throws AbilityError On a refusal or failure.
	 */
	public function execute( array $args ): AbilityResult {
		$task  = $this->rest->task( $args['task'], array( 'run' ) );
		$note  = '';
		$id    = (int) $task['id'];
		$asked = isset( $args['checks'] ) && is_array( $args['checks'] ) && array() !== $args['checks'] ? $args['checks'] : self::CHECKS;

		if ( ! empty( $args['include_ai'] ) && in_array( 'brand_voice', $asked, true ) ) {
			if ( ! current_user_can( 'eorb_use_ai' ) ) {
				$note = __( 'The brand-voice check didn\'t run: you can\'t use AI on this site.', 'editorialorbit' );
			} elseif ( ! $this->rest->has_route( '/tasks/(?P<id>\d+)/checks/brand-voice' ) ) {
				$note = __( 'The brand-voice check didn\'t run: AI isn\'t on for this site.', 'editorialorbit' );
			} else {
				$ran  = $this->rest->dispatch( 'POST', '/tasks/' . $id . '/checks/brand-voice', array( 'wait' => true ) );
				$note = $ran->is_error()
					/* translators: %s: reason. */
					? sprintf( __( 'The brand-voice check didn\'t run: %s The latest stored result is shown.', 'editorialorbit' ), RestBridge::error_of( $ran, true )->getMessage() )
					: __( 'The brand-voice check ran just now with the site\'s AI provider.', 'editorialorbit' );
			}
		}

		$collected = $this->collect( $task, true, $asked );
		$results   = $collected['results'];
		$blocking  = array();
		foreach ( $results as $result ) {
			if ( ! $result['passed'] && in_array( $result['check'], self::BLOCKING, true ) ) {
				$blocking[] = $result['check'];
			}
		}

		$lines = array();
		foreach ( $results as $result ) {
			$lines[] = sprintf( '%s: %s', $result['check'], $result['passed'] ? 'pass' : 'fail' );
		}
		if ( '' !== $note ) {
			$lines[] = $note;
		}

		return new AbilityResult(
			array(
				'task'     => RestBridge::summary( $task ),
				'results'  => $results,
				'blocking' => $blocking,
			),
			array() === $lines ? __( 'No checks are set up for this task.', 'editorialorbit' ) : implode( "\n", $lines ),
			$id
		);
	}

	/**
	 * Check results from what is stored (no AI call).
	 *
	 * @param array<string, mixed> $task   Task shape (with `run`).
	 * @param bool                 $all    Whether to read the brand rules check too.
	 * @param string[]             $checks Checks wanted.
	 * @return array{results: list<array<string, mixed>>}
	 */
	public function collect( array $task, bool $all = true, array $checks = self::CHECKS ): array {
		$id      = (int) $task['id'];
		$results = array();

		if ( in_array( 'approval_check', $checks, true ) ) {
			$run  = $this->rest->dispatch( 'GET', '/tasks/' . $id . '/run' );
			$gate = ! $run->is_error() && is_array( $run->get_data() ) ? ( $run->get_data()['gate'] ?? null ) : null;
			if ( is_array( $gate ) ) {
				$items = array();
				foreach ( is_array( $gate['checklist'] ?? null ) ? $gate['checklist'] : array() as $rule ) {
					if ( is_array( $rule ) ) {
						$items[] = array(
							'id'     => (string) ( $rule['rule'] ?? $rule['id'] ?? '' ),
							'rating' => ! empty( $rule['passed'] ) ? 'pass' : ( 'advisory' === ( $rule['mode'] ?? '' ) ? 'improve' : 'fail' ),
							'advice' => trim( (string) ( $rule['label'] ?? '' ) . ( empty( $rule['passed'] ) && isset( $rule['detail'] ) ? '. ' . $rule['detail'] : '' ) ),
						);
					}
				}
				foreach ( is_array( $gate['reasons'] ?? null ) ? $gate['reasons'] : array() as $reason ) {
					if ( 'approval_pending' === $reason ) {
						$items[] = array(
							'id'     => 'approval_pending',
							'rating' => 'fail',
							'advice' => __( 'The task isn\'t approved yet.', 'editorialorbit' ),
						);
					}
				}
				$results[] = array(
					'check'      => 'approval_check',
					'passed'     => ! empty( $gate['passed'] ),
					'score'      => null,
					'items'      => $items,
					'checked_at' => gmdate( 'c' ),
				);
			}
		}

		if ( array() !== array_intersect( array( 'seo', 'readability' ), $checks ) ) {
			$content  = $this->rest->dispatch( 'GET', '/tasks/' . $id . '/content' );
			$analysis = ! $content->is_error() && is_array( $content->get_data() ) ? ( $content->get_data()['analysis'] ?? null ) : null;
			if ( is_array( $analysis ) ) {
				foreach ( array( 'seo', 'readability' ) as $group ) {
					if ( ! in_array( $group, $checks, true ) || null === ( $analysis[ $group . '_score' ] ?? null ) ) {
						continue;
					}
					$items = array();
					foreach ( is_array( $analysis['checks'] ?? null ) ? $analysis['checks'] : array() as $check ) {
						if ( is_array( $check ) && ( $check['group'] ?? '' ) === $group ) {
							$items[] = array(
								'id'     => (string) ( $check['id'] ?? '' ),
								'rating' => array(
									'good'    => 'pass',
									'improve' => 'improve',
								)[ $check['rating'] ?? '' ] ?? 'fail',
								'advice' => trim( (string) ( $check['label'] ?? '' ) . ' ' . (string) ( $check['text'] ?? '' ) ),
							);
						}
					}
					$results[] = array(
						'check'      => $group,
						'passed'     => in_array( $analysis[ $group . '_score' ], array( 'good', 'ok' ), true ),
						'score'      => isset( $analysis[ $group . '_score_value' ] ) ? (int) $analysis[ $group . '_score_value' ] : null,
						'items'      => $items,
						'checked_at' => null,
					);
				}
			}
		}

		if ( $all && array() !== array_intersect( array( 'blocked_terms', 'disclosures' ), $checks ) && $this->rest->has_route( '/brand-rules/check' ) ) {
			$brand = $this->rest->dispatch( 'POST', '/brand-rules/check', array( 'task_id' => $id ) );
			$data  = $brand->is_error() ? null : $brand->get_data();
			if ( is_array( $data ) && in_array( 'blocked_terms', $checks, true ) ) {
				$items = array();
				foreach ( is_array( $data['matches'] ?? null ) ? $data['matches'] : array() as $match ) {
					if ( is_array( $match ) ) {
						$items[] = array(
							'id'     => (string) ( $match['term'] ?? '' ),
							'rating' => 'fail',
							'advice' => trim( (string) ( $match['reason'] ?? '' ) . ( isset( $match['replacement'] ) && '' !== $match['replacement'] ? ' ' . sprintf( /* translators: %s: replacement. */ __( 'Use "%s" instead.', 'editorialorbit' ), (string) $match['replacement'] ) : '' ) ),
							'quote'  => (string) ( $match['quote'] ?? '' ),
						);
					}
				}
				$results[] = array(
					'check'      => 'blocked_terms',
					'passed'     => array() === $items,
					'score'      => null,
					'items'      => $items,
					'checked_at' => gmdate( 'c' ),
				);
			}
			if ( is_array( $data ) && is_array( $data['disclosures'] ?? null ) && in_array( 'disclosures', $checks, true ) ) {
				$items  = array();
				$passed = true;
				foreach ( $data['disclosures'] as $rule ) {
					if ( ! is_array( $rule ) ) {
						continue;
					}
					$present = ! empty( $rule['present'] );
					$passed  = $passed && ( $present || 'block' !== ( $rule['mode'] ?? '' ) );
					$items[] = array(
						'id'     => (string) ( $rule['rule_id'] ?? '' ),
						'rating' => $present ? 'pass' : ( 'block' === ( $rule['mode'] ?? '' ) ? 'fail' : 'improve' ),
						'advice' => $present
							? (string) ( $rule['name'] ?? '' )
							/* translators: 1: disclosure name, 2: its text. */
							: sprintf( __( 'Add the disclosure "%1$s": %2$s', 'editorialorbit' ), (string) ( $rule['name'] ?? '' ), (string) ( $rule['text'] ?? '' ) ),
					);
				}
				$results[] = array(
					'check'      => 'disclosures',
					'passed'     => $passed,
					'score'      => null,
					'items'      => $items,
					'checked_at' => gmdate( 'c' ),
				);
			}
		}

		if ( array() !== array_intersect( array( 'ai_search_readiness', 'brand_voice' ), $checks ) && $this->rest->has_route( '/tasks/(?P<id>\d+)/checks' ) ) {
			$stored = $this->rest->dispatch( 'GET', '/tasks/' . $id . '/checks' );
			$rows   = ! $stored->is_error() && is_array( $stored->get_data() ) ? ( $stored->get_data()['checks'] ?? array() ) : array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$name = array(
					'geo'         => 'ai_search_readiness',
					'brand_voice' => 'brand_voice',
				)[ $row['check'] ?? '' ] ?? null;
				if ( null === $name || ! in_array( $name, $checks, true ) ) {
					continue;
				}
				$items = array();
				$found = is_array( $row['result'] ?? null ) ? ( $row['result']['items'] ?? $row['result']['issues'] ?? $row['result']['checks'] ?? array() ) : array();
				foreach ( is_array( $found ) ? $found : array() as $item ) {
					if ( is_array( $item ) ) {
						$items[] = array(
							'id'     => (string) ( $item['id'] ?? $item['rule'] ?? '' ),
							'rating' => in_array( $item['rating'] ?? '', array( 'pass', 'improve', 'fail' ), true ) ? $item['rating'] : 'improve',
							'advice' => (string) ( $item['advice'] ?? $item['message'] ?? $item['text'] ?? '' ),
							'quote'  => (string) ( $item['quote'] ?? '' ),
						);
					}
				}
				$results[] = array(
					'check'      => $name,
					// AI search readiness passes at the checklist rule's default, 50 (R621).
					'passed'     => ( 'ai_search_readiness' === $name && isset( $row['score'] ) ) ? (int) $row['score'] >= 50 : ( 0 === (int) ( $row['issues'] ?? 0 ) && 'ok' === ( $row['status'] ?? '' ) ),
					'score'      => isset( $row['score'] ) ? (int) $row['score'] : null,
					'items'      => $items,
					'checked_at' => isset( $row['created_at'] ) && is_string( $row['created_at'] ) ? $row['created_at'] : null,
				);
			}
		}

		return array( 'results' => $results );
	}
}
