<?php
/**
 * "Create refresh task" (analytics.md §11.5, EO-ANA-025).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Decay;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Refs;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Briefs\BriefRepository;
use EditorialOrbit\Modules\Plan\Links\TaskLinkRepository;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Templates\TemplateService;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use Throwable;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the task through `POST /tasks` (so the template's workflow, labels and checklist apply
 * exactly as when someone uses the template), then moves the post link from the original task
 * to the refresh task (a post links to one task, R13), copies the content into a new content row
 * with `hold_sync = 1` (edits reach the live post only after approval and **Update on site**),
 * links both tasks as related, fills the brief with the evidence and marks the row
 * `refresh_planned`.
 *
 * @phpstan-import-type DecayRow from DecayRepository
 */
class RefreshTaskFactory {

	/**
	 * Option holding the built-in "Refresh a post" template's ID (key `refresh-post`).
	 */
	public const BUILT_IN_OPTION = 'eorb_refresh_template_id';

	/**
	 * Build the factory.
	 *
	 * @param DecayRepository         $decay     Decay rows.
	 * @param AnalyticsSettings       $settings  Template setting.
	 * @param TaskRepository          $tasks     Tasks.
	 * @param ContentRepository|null  $contents  Content rows.
	 * @param BriefRepository|null    $briefs    Briefs.
	 * @param TaskLinkRepository|null $links     Related links.
	 * @param TemplateService|null    $templates Templates (built-in template).
	 * @param ActivityLogger|null     $activity  Activity log.
	 */
	public function __construct(
		private DecayRepository $decay,
		private AnalyticsSettings $settings,
		private TaskRepository $tasks,
		private ?ContentRepository $contents = null,
		private ?BriefRepository $briefs = null,
		private ?TaskLinkRepository $links = null,
		private ?TemplateService $templates = null,
		private ?ActivityLogger $activity = null
	) {}

	/**
	 * Create the refresh task for a decay row.
	 *
	 * @param int      $decay_id    Row.
	 * @param int|null $template_id Template to use instead of the setting.
	 * @param int      $user_id     Who asks.
	 * @return array{task_id: int, original_task_id: int|null}
	 * @throws RestError `404` unknown row, `409 eorb_refresh_exists`, or the task route's error.
	 */
	public function create( int $decay_id, ?int $template_id, int $user_id ): array {
		$row = $this->decay->find( $decay_id );
		if ( null === $row || 'recovered' === $row['status'] ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
		}
		if ( null !== $row['refresh_task_id'] && null !== $this->tasks->get( $row['refresh_task_id'] ) ) {
			throw new RestError( 'eorb_refresh_exists', __( 'This post already has a refresh task.', 'editorialorbit' ), 409, array( 'task_id' => $row['refresh_task_id'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
		}
		$post = get_post( $row['post_id'] );
		if ( null === $post ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that post.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
		}

		$original = $this->tasks->find_by_post( $post->ID );
		$template = $this->template_id( $template_id, $user_id );

		/* translators: %s: post title. */
		$title  = sprintf( __( 'Refresh: %s', 'editorialorbit' ), html_entity_decode( get_the_title( $post ), ENT_QUOTES ) );
		$params = array(
			'title'       => mb_substr( $title, 0, 200 ),
			'post_type'   => $post->post_type,
			'create_post' => false,
		);
		if ( null !== $template ) {
			$params['template_id'] = $template;
		}
		if ( null !== $original && null !== $original->campaign_id ) {
			$params['campaign_id'] = $original->campaign_id;
		}

		$request = new WP_REST_Request( 'POST', '/editorialorbit/v1/tasks' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $params ) );
		$response = rest_do_request( $request );
		$data     = $response->get_data();
		if ( $response->is_error() || ! is_array( $data ) || ! isset( $data['id'] ) ) {
			$error   = $response->as_error();
			$code    = null === $error ? '' : (string) $error->get_error_code();
			$message = null === $error ? '' : $error->get_error_message();
			throw new RestError( '' !== $code ? $code : 'eorb_refresh_failed', '' !== $message ? $message : __( 'The refresh task couldn\'t be created.', 'editorialorbit' ), $response->get_status() >= 400 ? $response->get_status() : 500 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
		}
		$task_id = (int) $data['id'];

		// Move the post link: original first (the post_id key is unique).
		if ( null !== $original ) {
			$this->tasks->update( $original->id, array( 'post_id' => null ) );
		}
		$this->tasks->update(
			$task_id,
			array(
				'post_id'            => $post->ID,
				'refresh_of_task_id' => null === $original ? null : $original->id,
				'origin'             => 'refresh',
			)
		);
		$this->tasks->forget();

		$this->move_content( null === $original ? null : $original->id, $task_id, $post->ID, $user_id );
		$this->fill_brief( $task_id, $row, $user_id );

		if ( null !== $original && null !== $this->links ) {
			try {
				$this->links->insert( $task_id, $original->id, 'related', $user_id );
				$this->links->insert( $original->id, $task_id, 'related', $user_id );
			} catch ( Throwable $error ) {
				unset( $error ); // Already linked.
			}
		}

		$this->decay->update(
			$row['id'],
			array(
				'status'          => 'refresh_planned',
				'refresh_task_id' => $task_id,
				'task_id'         => null === $original ? null : $original->id,
			)
		);

		foreach ( array_filter( array( $task_id, null === $original ? null : $original->id ) ) as $id ) {
			$this->activity?->log(
				'task.refresh_created',
				'task',
				(int) $id,
				array(
					'task_id' => (int) $id,
					'meta'    => array(
						'refresh_task'  => Refs::task( $task_id ),
						'original_task' => null === $original ? null : Refs::task( $original->id ),
						'post_id'       => $post->ID,
					),
				)
			);
		}

		/**
		 * Fires after a refresh task takes over a post (EO-ANA-025).
		 *
		 * @param int      $task_id          The refresh task.
		 * @param int|null $original_task_id The task that had the post.
		 * @param int      $post_id          The post.
		 */
		do_action( 'eorb_refresh_task_created', $task_id, null === $original ? null : $original->id, $post->ID );

		return array(
			'task_id'          => $task_id,
			'original_task_id' => null === $original ? null : $original->id,
		);
	}

	/**
	 * The template to use: the request's, the setting's, else the built-in one (created on
	 * first use). A deleted template falls back to the built-in one (TC-ANA-025i).
	 *
	 * @param int|null $requested Requested template.
	 * @param int      $user_id   User.
	 */
	public function template_id( ?int $requested, int $user_id ): ?int {
		foreach ( array( $requested, $this->settings->decay()['template_id'] ) as $candidate ) {
			if ( null !== $candidate && $candidate > 0 && null !== $this->templates && null !== $this->templates->visible( $candidate, $user_id ) ) {
				return $candidate;
			}
		}

		return $this->built_in( $user_id );
	}

	/**
	 * The built-in "Refresh a post" task template, created once.
	 *
	 * @param int $user_id Creator when it doesn't exist yet.
	 */
	public function built_in( int $user_id ): ?int {
		if ( null === $this->templates ) {
			return null;
		}
		$id = (int) get_option( self::BUILT_IN_OPTION, 0 );
		if ( $id > 0 && null !== $this->templates->visible( $id, $user_id ) ) {
			return $id;
		}
		try {
			$template = $this->templates->create(
				array(
					'type'        => 'task',
					'name'        => __( 'Refresh a post', 'editorialorbit' ),
					'description' => __( 'Bring a post that is losing traffic up to date. The brief lists what changed.', 'editorialorbit' ),
					'include'     => array( 'brief' => true ),
					'dates'       => 'none',
					'payload'     => array(
						'version' => 1,
						'key'     => 'refresh-post',
						'task'    => array(
							'title'       => __( 'Refresh a post', 'editorialorbit' ),
							'post_type'   => 'post',
							'create_post' => false,
							'brief'       => array(
								'sections' => array(
									'objective'    => __( 'Win back the search clicks and page views this post has lost.', 'editorialorbit' ),
									'requirements' => __( 'Update facts, figures and links; answer the queries that lost clicks; check the title and description.', 'editorialorbit' ),
								),
								'links'    => array(),
							),
						),
					),
				),
				$user_id
			);
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}
		update_option( self::BUILT_IN_OPTION, $template->id, false );

		return $template->id;
	}

	/**
	 * Copy the content into the refresh task's own row, held back from the live post.
	 *
	 * @param int|null $original_id Original task.
	 * @param int      $task_id     Refresh task.
	 * @param int      $post_id     Post.
	 * @param int      $user_id     User.
	 */
	private function move_content( ?int $original_id, int $task_id, int $post_id, int $user_id ): void {
		if ( null === $this->contents ) {
			return;
		}
		$source = null === $original_id ? null : $this->contents->find_by_task( $original_id );
		if ( null !== $source ) {
			$this->contents->update( $source->id, array( 'post_id' => null ) );
		}
		$existing = $this->contents->find_by_task( $task_id );
		$fields   = array(
			'post_id'    => $post_id,
			'hold_sync'  => 1,
			'updated_by' => $user_id,
		);
		$doc      = null === $source ? null : (string) wp_json_encode( $source->doc );
		if ( null !== $source ) {
			$fields += array(
				'doc'          => $doc,
				'content_hash' => $source->content_hash,
				'word_count'   => $source->word_count,
			);
		}
		if ( null === $existing ) {
			$this->contents->create(
				$fields + array(
					'task_id' => $task_id,
					'version' => 1,
					'doc'     => $doc ?? (string) wp_json_encode( array( 'type' => 'doc' ) ),
				)
			);
			return;
		}
		$this->contents->update( $existing->id, $fields );
	}

	/**
	 * Put the evidence in the brief: figures, the two date ranges and the queries that lost
	 * clicks (Notes), the top lost query as the primary keyword.
	 *
	 * @param int   $task_id Task.
	 * @param array $row     Decay row.
	 * @param int   $user_id User.
	 * @phpstan-param DecayRow $row
	 */
	private function fill_brief( int $task_id, array $row, int $user_id ): void {
		if ( null === $this->briefs ) {
			return;
		}
		$windows = DecayScanner::windows( ReportFilters::today(), $row['window_days'] );
		$lines   = array(
			/* translators: 1: clicks before, 2: clicks now, 3: start of earlier window, 4: end of earlier window, 5: start of later window, 6: end of later window. */
			sprintf( __( 'Search clicks: %1$d (%3$s – %4$s) → %2$d (%5$s – %6$s).', 'editorialorbit' ), $row['clicks_before'], $row['clicks_now'], $windows['before'][0], $windows['before'][1], $windows['now'][0], $windows['now'][1] ),
			/* translators: 1: page views before, 2: page views now. */
			sprintf( __( 'Page views: %1$d → %2$d.', 'editorialorbit' ), $row['views_before'], $row['views_now'] ),
			/* translators: %s: change in percent. */
			sprintf( __( 'Change: %s%%.', 'editorialorbit' ), number_format_i18n( $row['change_pct'], 0 ) ),
		);
		if ( null !== $row['position_before'] && null !== $row['position_now'] ) {
			/* translators: 1: average position before, 2: average position now. */
			$lines[] = sprintf( __( 'Average position: %1$s → %2$s.', 'editorialorbit' ), number_format_i18n( $row['position_before'], 1 ), number_format_i18n( $row['position_now'], 1 ) );
		}
		if ( array() !== $row['queries'] ) {
			$lines[] = __( 'Queries that lost the most clicks:', 'editorialorbit' );
			foreach ( $row['queries'] as $query ) {
				$lines[] = sprintf( '• %s: %d → %d', (string) ( $query['q'] ?? '' ), (int) ( $query['clicks_before'] ?? 0 ), (int) ( $query['clicks_now'] ?? 0 ) );
			}
		}
		$evidence = implode( "\n", $lines );

		$brief             = $this->briefs->find_by_task( $task_id );
		$sections          = null === $brief ? array() : $brief->sections;
		$sections['notes'] = trim( ( isset( $sections['notes'] ) ? (string) $sections['notes'] . "\n\n" : '' ) . __( 'Evidence', 'editorialorbit' ) . "\n" . $evidence );
		if ( array() !== $row['queries'] && '' === (string) ( $sections['primary_keyword'] ?? '' ) ) {
			$sections['primary_keyword'] = (string) ( $row['queries'][0]['q'] ?? '' );
		}
		try {
			if ( null === $brief ) {
				$this->briefs->insert_for_task( $task_id, 'standard', $sections, array(), array(), $user_id );
				$this->tasks->update( $task_id, array( 'has_brief' => 1 ) );
			} else {
				$this->briefs->update_contents( $brief, $sections, $brief->links, $brief->section_meta, $user_id );
			}
		} catch ( Throwable $error ) {
			unset( $error ); // The task stands without the evidence; the list still links to it.
		}
	}
}
