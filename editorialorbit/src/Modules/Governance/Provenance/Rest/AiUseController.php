<?php
/**
 * `GET /tasks/{id}/ai-use` (EO-AI-015, SCR-AI-05).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Provenance\Rest;

use Closure;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Governance\Provenance\ProvenanceRepository;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `{assisted, share, summary, disclosure, note_will_show, records[]}`. The summary is one
 * sentence ("AI helped with about 18% of the text, the search description and 2 image
 * descriptions.") or "No AI help on this task.".
 */
final class AiUseController extends RestController {

	/**
	 * Build it.
	 *
	 * @param ProvenanceRepository $records Records.
	 * @param TaskRepository       $tasks   Tasks.
	 * @param Closure              $note    `fn( Task $task ): bool` whether the AI-use note shows.
	 * @phpstan-param Closure(Task): bool $note
	 */
	public function __construct( private ProvenanceRepository $records, private TaskRepository $tasks, private Closure $note ) {
		parent::__construct();
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/ai-use',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_item' ),
				'permission_callback' => fn( WP_REST_Request $request ) => $this->authorize( 'eorb_view_plan', 'eorb_view_task', (int) $request->get_param( 'id' ) ),
			)
		);
	}

	/**
	 * The task's AI use.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}
		$records = $this->records->for_task( $task->id );
		$names   = array();
		$out     = array();
		foreach ( $records as $record ) {
			$by = $record['accepted_by'];
			if ( ! isset( $names[ $by ] ) ) {
				$user         = $by > 0 ? get_userdata( $by ) : false;
				$names[ $by ] = false !== $user ? $user->display_name : '';
			}
			$out[] = array(
				'id'              => $record['id'],
				'feature'         => $record['feature'],
				'part'            => $record['part'],
				'chars'           => $record['chars'],
				'accepted_by'     => array(
					'id'   => $by,
					'name' => $names[ $by ],
				),
				'agent'           => $record['agent_client_id'],
				'provider'        => $record['provider'],
				'model'           => $record['model'],
				'attachment_id'   => $record['attachment_id'],
				'content_version' => $record['content_version'],
				'created_at'      => $record['created_at'],
			);
		}

		return rest_ensure_response(
			array(
				'assisted'       => $task->ai_assisted || array() !== $records,
				'share'          => $task->ai_share,
				'summary'        => self::summary( $task, $records ),
				'disclosure'     => in_array( $task->ai_disclosure, array( 'auto', 'always', 'never' ), true ) ? $task->ai_disclosure : 'auto',
				'note_will_show' => ( $this->note )( $task ),
				'records'        => $out,
			)
		);
	}

	/**
	 * One sentence.
	 *
	 * @param Task                      $task    Task.
	 * @param list<array{part: string}> $records Records.
	 */
	public static function summary( Task $task, array $records ): string {
		if ( array() === $records && $task->ai_share <= 0 ) {
			return __( 'No AI help on this task.', 'editorialorbit' );
		}
		$parts = array_count_values( array_column( $records, 'part' ) );
		$bits  = array();
		if ( $task->ai_share > 0 ) {
			/* translators: %d: percent of the text. */
			$bits[] = sprintf( __( 'about %d%% of the text', 'editorialorbit' ), $task->ai_share );
		} elseif ( isset( $parts['body'] ) ) {
			$bits[] = __( 'parts of the text', 'editorialorbit' );
		}
		$labels = array(
			'title'           => __( 'the title', 'editorialorbit' ),
			'seo_title'       => __( 'the search title', 'editorialorbit' ),
			'seo_description' => __( 'the search description', 'editorialorbit' ),
			'excerpt'         => __( 'the excerpt', 'editorialorbit' ),
			'brief'           => __( 'the brief', 'editorialorbit' ),
			'featured_image'  => __( 'the featured image choice', 'editorialorbit' ),
		);
		foreach ( $labels as $part => $label ) {
			if ( isset( $parts[ $part ] ) ) {
				$bits[] = $label;
			}
		}
		if ( isset( $parts['alt_text'] ) ) {
			/* translators: %d: number of image descriptions. */
			$bits[] = sprintf( _n( '%d image description', '%d image descriptions', $parts['alt_text'], 'editorialorbit' ), $parts['alt_text'] );
		}
		if ( array() === $bits ) {
			return __( 'AI helped with this task.', 'editorialorbit' );
		}
		$last = array_pop( $bits );
		$list = array() === $bits ? $last : sprintf(
			/* translators: 1: comma-separated items, 2: the last item. */
			__( '%1$s and %2$s', 'editorialorbit' ),
			implode( ', ', $bits ),
			$last
		);

		/* translators: %s: what AI helped with. */
		return sprintf( __( 'AI helped with %s.', 'editorialorbit' ), $list );
	}
}
