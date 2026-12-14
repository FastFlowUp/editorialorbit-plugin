<?php
/**
 * The missing-disclosure warning on submit and approve (EO-SET-018 AC2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Disclosures;

use Closure;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use Throwable;
use WP_HTTP_Response;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * After a successful `POST /tasks/{id}/run/submit|approve|complete`, the answer gets
 * `warnings.disclosures[]`: one item per "Check it's in the post" rule whose note isn't in
 * the saved title, text or excerpt (`{rule_id, name, slug, text, position, message}`). It
 * never blocks: only the checklist rule "Required disclosures present" set to blocking can.
 * Each run stores the result in `eorb_check_results` (`check_key = disclosures`).
 *
 * @phpstan-import-type Status from DisclosureRules
 */
final class DisclosureWarnings {

	private const ROUTE = '#^/editorialorbit/v1/tasks/(\d+)/run/(submit|approve|complete)$#';

	/**
	 * Build it.
	 *
	 * @param DisclosureRules $rules   Rules.
	 * @param Closure         $task    `fn( int $id ): ?Task`.
	 * @param Closure         $content `fn( int $task_id ): ?Content`.
	 */
	public function __construct( private DisclosureRules $rules, private Closure $task, private Closure $content ) {}

	/**
	 * `rest_post_dispatch`.
	 *
	 * @param mixed $response Response.
	 * @param mixed $server   Server.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function filter_response( $response, $server, $request ) {
		unset( $server );
		if ( ! $response instanceof WP_HTTP_Response || ! $request instanceof WP_REST_Request || $response->get_status() >= 300 ) {
			return $response;
		}
		if ( 1 !== preg_match( self::ROUTE, $request->get_route(), $match ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		try {
			$missing = $this->missing( (int) $match[1], 'submit' === $match[2] ? 'submit' : 'approve' );
		} catch ( Throwable $error ) {
			return $response;
		}

		$warnings                = is_array( $data['warnings'] ?? null ) ? $data['warnings'] : array();
		$warnings['disclosures'] = $missing;
		$data['warnings']        = $warnings;
		$response->set_data( $data );

		return $response;
	}

	/**
	 * `eorb_brand_rules_check_result`: add `disclosures` (every rule that applies, with
	 * whether it is present).
	 *
	 * @param mixed $result Result.
	 * @param mixed $task   Task.
	 * @return mixed
	 */
	public function filter_check( $result, $task ) {
		if ( ! is_array( $result ) || ! $task instanceof Task ) {
			return $result;
		}
		try {
			$result['disclosures'] = array_map(
				static fn( array $status ): array => array(
					'rule_id'  => $status['rule_id'],
					'name'     => $status['name'],
					'mode'     => $status['mode'],
					'present'  => $status['present'],
					'position' => $status['position'],
					'text'     => $status['text'],
				),
				$this->rules->status( $task, $this->text( $task ) )
			);
		} catch ( Throwable $error ) {
			$result['disclosures'] = array();
		}

		return $result;
	}

	/**
	 * The missing notes of a task, recorded as a check result.
	 *
	 * @param int    $task_id Task.
	 * @param string $trigger `submit` or `approve`.
	 * @return list<array<string, mixed>>
	 */
	public function missing( int $task_id, string $trigger ): array {
		$task = ( $this->task )( $task_id );
		if ( ! $task instanceof Task ) {
			return array();
		}
		$content = ( $this->content )( $task_id );
		$status  = $this->rules->status( $task, $this->text( $task, $content ) );
		if ( array() === $status ) {
			return array();
		}

		$missing = array();
		foreach ( $status as $item ) {
			if ( $item['present'] ) {
				continue;
			}
			$missing[] = array(
				'rule_id'  => $item['rule_id'],
				'name'     => $item['name'],
				'slug'     => $item['slug'],
				'text'     => $item['text'],
				'position' => $item['position'],
				'message'  => sprintf(
					/* translators: %s: disclosure rule name, e.g. "Sponsored note". */
					__( 'This post needs the %s', 'editorialorbit' ),
					$item['name']
				),
			);
		}

		$this->rules->repository()->record_check(
			$task->id,
			$content instanceof Content ? $content->version : 0,
			$content instanceof Content ? $content->content_hash : '',
			$trigger,
			array( 'rules' => $status ),
			count( $missing ),
			get_current_user_id()
		);

		return $missing;
	}

	/**
	 * The saved text of a task: title, body and excerpt.
	 *
	 * @param Task         $task    Task.
	 * @param Content|null $content Its content, when already read.
	 */
	private function text( Task $task, ?Content $content = null ): string {
		$content = $content ?? ( $this->content )( $task->id );
		if ( ! $content instanceof Content ) {
			return $task->title;
		}

		return $task->title . "\n" . DocText::of( $content->doc ) . "\n" . $content->excerpt();
	}
}
