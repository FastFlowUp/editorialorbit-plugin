<?php
/**
 * The CSV report builder (SCR-ANA-11, EO-ANA-021): an entity, its columns, a range and filters,
 * written in the background as `eorb_exports.type = report_csv` (kept 7 days).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Core\Exports\ExportType;
use EditorialOrbit\Core\Exports\ParamColumns;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldValueRepository;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Core\Labels\ObjectTermsRepository;
use EditorialOrbit\Core\Refs;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;

defined( 'ABSPATH' ) || exit;

/**
 * Entities: tasks, campaigns, posts (with the range's metrics), assets and activity (activity
 * needs `eorb_manage_settings`). Columns include `label:<type slug>` and `field:<key>`. Rows the
 * requester can't read are left out (TC-ANA-021d). More entities come through the
 * `eorb_report_export_entities` filter. On demand only (R45d).
 */
class ReportBuilder implements ExportType, ParamColumns {

	public const TYPE = 'report_csv';

	/**
	 * Build the builder.
	 *
	 * @param BuilderRepository          $rows        Reads.
	 * @param LabelTypeRepository|null   $label_types Label types.
	 * @param ObjectTermsRepository|null $terms       Task labels.
	 * @param FieldRepository|null       $fields      Custom fields.
	 * @param FieldValueRepository|null  $values      Field values (campaigns).
	 * @param FieldValues|null           $task_values Task field values, on the linked post (EO-SET-019).
	 */
	public function __construct(
		private BuilderRepository $rows,
		private ?LabelTypeRepository $label_types = null,
		private ?ObjectTermsRepository $terms = null,
		private ?FieldRepository $fields = null,
		private ?FieldValueRepository $values = null,
		private ?FieldValues $task_values = null
	) {}

	/**
	 * Entities with their columns and the capability each needs.
	 *
	 * @return array<string, array{label: string, capability: string, columns: array<string, string>}>
	 */
	public function entities(): array {
		$labels = array();
		$fields = array();
		foreach ( null === $this->label_types ? array() : $this->label_types->all() as $type ) {
			if ( null === $type->deleted_at ) {
				/* translators: %s: label type name. */
				$labels[ 'label:' . $type->slug ] = sprintf( __( 'Label: %s', 'editorialorbit' ), $type->name );
			}
		}
		foreach ( null === $this->fields ? array() : $this->fields->all() as $field ) {
			/* translators: %s: custom field label. */
			$fields[ 'field:' . $field->key ] = sprintf( __( 'Field: %s', 'editorialorbit' ), $field->label );
		}

		$entities = array(
			'tasks'     => array(
				'label'      => __( 'Tasks', 'editorialorbit' ),
				'capability' => 'eorb_view_analytics',
				'columns'    => array(
					'ref'               => __( 'Task', 'editorialorbit' ),
					'title'             => __( 'Title', 'editorialorbit' ),
					'status'            => __( 'Status', 'editorialorbit' ),
					'campaign'          => __( 'Campaign', 'editorialorbit' ),
					'assignee'          => __( 'Assignee', 'editorialorbit' ),
					'planned_at'        => __( 'Planned', 'editorialorbit' ),
					'due_at'            => __( 'Due', 'editorialorbit' ),
					'published_at'      => __( 'Published', 'editorialorbit' ),
					'created_at'        => __( 'Created', 'editorialorbit' ),
					'post_url'          => __( 'Post address', 'editorialorbit' ),
					'ai_assisted'       => __( 'AI-assisted', 'editorialorbit' ),
					'ai_share'          => __( 'AI share', 'editorialorbit' ),
					'locale'            => __( 'Locale', 'editorialorbit' ),
					'translation_group' => __( 'Translation group', 'editorialorbit' ),
				) + $labels + $fields,
			),
			'campaigns' => array(
				'label'      => __( 'Campaigns', 'editorialorbit' ),
				'capability' => 'eorb_view_analytics',
				'columns'    => array(
					'ref'        => __( 'Campaign', 'editorialorbit' ),
					'title'      => __( 'Title', 'editorialorbit' ),
					'status'     => __( 'Status', 'editorialorbit' ),
					'health'     => __( 'Health', 'editorialorbit' ),
					'start_date' => __( 'Start', 'editorialorbit' ),
					'end_date'   => __( 'End', 'editorialorbit' ),
					'task_count' => __( 'Tasks', 'editorialorbit' ),
				) + $fields,
			),
			'posts'     => array(
				'label'      => __( 'Posts with metrics', 'editorialorbit' ),
				'capability' => 'eorb_view_analytics',
				'columns'    => array(
					'post_id'           => __( 'Post ID', 'editorialorbit' ),
					'title'             => __( 'Title', 'editorialorbit' ),
					'url'               => __( 'Address', 'editorialorbit' ),
					'author'            => __( 'Author', 'editorialorbit' ),
					'published_at'      => __( 'Published', 'editorialorbit' ),
					'task'              => __( 'Task', 'editorialorbit' ),
					'pageviews'         => __( 'Page views', 'editorialorbit' ),
					'users'             => __( 'Visitors (sum of daily)', 'editorialorbit' ),
					'attention_seconds' => __( 'Time on page (seconds)', 'editorialorbit' ),
					'engagement_rate'   => __( 'Engagement rate', 'editorialorbit' ),
					'key_events'        => __( 'Goals', 'editorialorbit' ),
					'clicks'            => __( 'Search clicks', 'editorialorbit' ),
					'impressions'       => __( 'Impressions', 'editorialorbit' ),
					'ctr'               => __( 'Click rate', 'editorialorbit' ),
					'position'          => __( 'Average position', 'editorialorbit' ),
				) + $labels,
			),
			'assets'    => array(
				'label'      => __( 'Assets', 'editorialorbit' ),
				'capability' => 'eorb_view_analytics',
				'columns'    => array(
					'id'          => __( 'ID', 'editorialorbit' ),
					'title'       => __( 'Title', 'editorialorbit' ),
					'mime'        => __( 'File type', 'editorialorbit' ),
					'uploaded_by' => __( 'Uploaded by', 'editorialorbit' ),
					'uploaded_at' => __( 'Uploaded', 'editorialorbit' ),
					'url'         => __( 'Address', 'editorialorbit' ),
				),
			),
			'activity'  => array(
				'label'      => __( 'Activity', 'editorialorbit' ),
				'capability' => 'eorb_manage_settings',
				'columns'    => array(
					'created_at'  => __( 'When', 'editorialorbit' ),
					'actor'       => __( 'Who', 'editorialorbit' ),
					'action'      => __( 'What', 'editorialorbit' ),
					'object_type' => __( 'Object', 'editorialorbit' ),
					'object_id'   => __( 'Object ID', 'editorialorbit' ),
					'source'      => __( 'Source', 'editorialorbit' ),
				),
			),
		);

		/**
		 * Filters the CSV report builder's entities. An added entity also needs a
		 * `eorb_report_export_rows_{entity}` filter that returns its rows.
		 *
		 * @param array<string, array{label: string, capability: string, columns: array<string, string>}> $entities Entities.
		 */
		$filtered = apply_filters( 'eorb_report_export_entities', $entities );

		return (array) $filtered;
	}

	/**
	 * Check a builder request: entity, columns and capability.
	 *
	 * @param string             $entity  Entity.
	 * @param array<int, string> $columns Columns.
	 * @param int                $user_id Requester.
	 * @return list<string> The columns, in the given order.
	 * @throws RestError `400` for an unknown entity or column, `403` without the entity's capability.
	 */
	public function check( string $entity, array $columns, int $user_id ): array {
		$entities = $this->entities();
		if ( ! isset( $entities[ $entity ] ) ) {
			throw new RestError( 'rest_invalid_param', __( 'Choose what to export.', 'editorialorbit' ), 400, array( 'params' => array( 'entity' => __( 'Choose what to export.', 'editorialorbit' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
		}
		if ( ! user_can( $user_id, $entities[ $entity ]['capability'] ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the entity's capability.
			throw new RestError( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), 403 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
		}
		$known   = $entities[ $entity ]['columns'];
		$columns = array_values( array_unique( array_map( 'strval', $columns ) ) );
		if ( array() === $columns ) {
			$columns = array_keys( $known );
		}
		foreach ( $columns as $column ) {
			if ( ! isset( $known[ $column ] ) ) {
				/* translators: %s: column key. */
				$message = sprintf( __( 'Unknown column: %s', 'editorialorbit' ), $column );
				throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( 'columns' => $message ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
			}
		}

		return array_map( 'strval', $columns );
	}

	/**
	 * The entity's capability (the export needs it to run and to download).
	 */
	public function capability(): string {
		return 'eorb_view_analytics';
	}

	/**
	 * Unused (columns_for()).
	 *
	 * @return list<string>
	 */
	public function columns(): array {
		return array();
	}

	/**
	 * Header: the chosen columns' labels.
	 *
	 * @param array<string, mixed> $params Stored parameters.
	 * @return list<string>
	 */
	public function columns_for( array $params ): array {
		$entity = (string) ( $params['entity'] ?? '' );
		$known  = $this->entities()[ $entity ]['columns'] ?? array();
		$out    = array();
		foreach ( (array) ( $params['columns'] ?? array() ) as $column ) {
			$out[] = $known[ (string) $column ] ?? (string) $column;
		}

		return $out;
	}

	/**
	 * `{name}-{date}.csv`.
	 *
	 * @param array<string, mixed> $params Stored parameters.
	 */
	public function file_name( array $params ): string {
		$name = sanitize_title( (string) ( $params['name'] ?? $params['entity'] ?? 'export' ) );

		return sanitize_file_name( ( '' === $name ? 'export' : $name ) . '-' . gmdate( 'Y-m-d' ) . '.csv' );
	}

	/**
	 * A batch after the cursor (the last ID).
	 *
	 * @param array<string, mixed> $params  Stored parameters.
	 * @param string|null          $cursor  Last ID.
	 * @param int                  $limit   Rows.
	 * @param int                  $user_id Requester.
	 * @return array{rows: list<list<string|int|float|null>>, cursor: string|null}
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array {
		$entity  = (string) ( $params['entity'] ?? '' );
		$columns = array_map( 'strval', (array) ( $params['columns'] ?? array() ) );
		$filters = ReportFilters::from_array( is_array( $params['filters'] ?? null ) ? $params['filters'] : array(), 90 );
		if ( 'activity' === $entity && ! user_can( $user_id, 'eorb_manage_settings' ) ) {
			return array(
				'rows'   => array(),
				'cursor' => null,
			);
		}

		$batch = $this->rows->batch( $entity, $filters, null === $cursor ? 0 : (int) $cursor, $limit );
		if ( array() === $batch ) {
			return array(
				'rows'   => array(),
				'cursor' => null,
			);
		}
		$last    = (int) end( $batch )['id'];
		$records = $this->records( $entity, $batch, $filters, $user_id );
		$out     = array();
		foreach ( $records as $record ) {
			$row = array();
			foreach ( $columns as $column ) {
				$value = $record[ $column ] ?? null;
				$row[] = is_array( $value ) ? implode( ', ', $value ) : $value;
			}
			$out[] = $row;
		}

		return array(
			'rows'   => $out,
			'cursor' => (string) $last,
		);
	}

	/**
	 * Records of a batch, keyed by column, without rows the requester can't read.
	 *
	 * @param string                           $entity  Entity.
	 * @param array<int, array<string, mixed>> $batch   Raw rows.
	 * @param ReportFilters                    $filters Range.
	 * @param int                              $user_id Requester.
	 * @return list<array<string, mixed>>
	 */
	private function records( string $entity, array $batch, ReportFilters $filters, int $user_id ): array {
		$out = array();
		switch ( $entity ) {
			case 'tasks':
				$ids    = array_map( static fn( array $r ): int => (int) $r['id'], $batch );
				$values = null === $this->values ? array() : $this->values->for_objects( 'task', $ids );
				$fields = $this->field_ids();
				$labels = $this->label_taxonomies();
				foreach ( $batch as $row ) {
					$id = (int) $row['id'];
					if ( ! user_can( $user_id, 'eorb_view_task', $id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- EditorialOrbit meta capability.
						continue;
					}
					$assignee = null === $row['assignee_id'] ? false : get_userdata( (int) $row['assignee_id'] );
					$record   = array(
						'ref'               => Refs::task( $id ),
						'title'             => (string) $row['title'],
						'status'            => (string) $row['status'],
						'campaign'          => null === $row['campaign_id'] ? '' : Refs::campaign( (int) $row['campaign_id'] ),
						'assignee'          => false === $assignee ? '' : $assignee->display_name,
						'planned_at'        => self::day( $row['planned_at'] ),
						'due_at'            => self::day( $row['due_at'] ),
						'published_at'      => self::day( $row['published_at'] ),
						'created_at'        => self::day( $row['created_at'] ),
						'post_url'          => null === $row['post_id'] ? '' : (string) get_permalink( (int) $row['post_id'] ),
						'ai_assisted'       => ! empty( $row['ai_assisted'] ) ? __( 'Yes', 'editorialorbit' ) : __( 'No', 'editorialorbit' ),
						'ai_share'          => ( ! empty( $row['ai_assisted'] ) ? (int) ( $row['ai_share'] ?? 0 ) : 0 ) . '%',
						'locale'            => (string) ( $row['locale'] ?? '' ),
						'translation_group' => null === ( $row['translation_group'] ?? null ) ? '' : (int) $row['translation_group'],
					);
					foreach ( $fields as $key => $field_id ) {
						$record[ 'field:' . $key ] = $this->task_field_text( $field_id, $id, null === $row['post_id'] ? null : (int) $row['post_id'], $values );
					}
					foreach ( $labels as $slug => $taxonomy ) {
						$record[ 'label:' . $slug ] = $this->term_names( $id, null === $row['post_id'] ? null : (int) $row['post_id'], $taxonomy );
					}
					$out[] = $record;
				}
				break;
			case 'campaigns':
				$ids    = array_map( static fn( array $r ): int => (int) $r['id'], $batch );
				$values = null === $this->values ? array() : $this->values->for_objects( 'campaign', $ids );
				$fields = $this->field_ids();
				foreach ( $batch as $row ) {
					$id = (int) $row['id'];
					if ( ! user_can( $user_id, 'eorb_view_campaign', $id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- EditorialOrbit meta capability.
						continue;
					}
					$record = array(
						'ref'        => Refs::campaign( $id ),
						'title'      => (string) $row['title'],
						'status'     => (string) $row['status'],
						'health'     => (string) $row['health'],
						'start_date' => (string) ( $row['start_date'] ?? '' ),
						'end_date'   => (string) ( $row['end_date'] ?? '' ),
						'task_count' => (int) $row['task_count'],
					);
					foreach ( $fields as $key => $field_id ) {
						$record[ 'field:' . $key ] = $values[ $id ][ $field_id ] ?? '';
					}
					$out[] = $record;
				}
				break;
			case 'posts':
				$ids     = array_map( static fn( array $r ): int => (int) $r['id'], $batch );
				$metrics = $this->rows->post_metrics( $filters, $ids );
				$labels  = $this->label_taxonomies();
				foreach ( $batch as $row ) {
					$id = (int) $row['id'];
					if ( 'private' === $row['post_status'] && ! user_can( $user_id, 'read_private_posts' ) && (int) $row['post_author'] !== $user_id ) {
						continue;
					}
					$m       = $metrics[ $id ] ?? array();
					$figures = Compare::figures(
						array(
							'pageviews'          => (int) ( $m['pageviews'] ?? 0 ),
							'users'              => (int) ( $m['users'] ?? 0 ),
							'engagement_seconds' => (int) ( $m['engagement_seconds'] ?? 0 ),
							'key_events'         => (float) ( $m['key_events'] ?? 0 ),
							'sessions'           => (int) ( $m['sessions'] ?? 0 ),
							'engaged_sessions'   => (int) ( $m['engaged_sessions'] ?? 0 ),
							'clicks'             => (int) ( $m['clicks'] ?? 0 ),
							'impressions'        => (int) ( $m['impressions'] ?? 0 ),
							'position_weight'    => (float) ( $m['position_weight'] ?? 0 ),
						)
					);
					$author  = get_userdata( (int) $row['post_author'] );
					$record  = array(
						'post_id'           => $id,
						'title'             => (string) $row['post_title'],
						'url'               => (string) get_permalink( $id ),
						'author'            => false === $author ? '' : $author->display_name,
						'published_at'      => substr( (string) $row['post_date'], 0, 10 ),
						'task'              => null === $row['task_id'] ? '' : Refs::task( (int) $row['task_id'] ),
						'pageviews'         => $figures['pageviews'],
						'users'             => $figures['users'],
						'attention_seconds' => $figures['attention_seconds'],
						'engagement_rate'   => $figures['engagement_rate'],
						'key_events'        => $figures['key_events'],
						'clicks'            => $figures['clicks'],
						'impressions'       => $figures['impressions'],
						'ctr'               => $figures['ctr'],
						'position'          => $figures['position'],
					);
					foreach ( $labels as $slug => $taxonomy ) {
						$record[ 'label:' . $slug ] = $this->term_names( null === $row['task_id'] ? 0 : (int) $row['task_id'], $id, $taxonomy );
					}
					$out[] = $record;
				}
				break;
			case 'assets':
				foreach ( $batch as $row ) {
					$author = get_userdata( (int) $row['post_author'] );
					$out[]  = array(
						'id'          => (int) $row['id'],
						'title'       => (string) $row['post_title'],
						'mime'        => (string) $row['post_mime_type'],
						'uploaded_by' => false === $author ? '' : $author->display_name,
						'uploaded_at' => substr( (string) $row['post_date'], 0, 10 ),
						'url'         => (string) wp_get_attachment_url( (int) $row['id'] ),
					);
				}
				break;
			case 'activity':
				foreach ( $batch as $row ) {
					$actor = get_userdata( (int) $row['actor_id'] );
					$out[] = array(
						'created_at'  => (string) $row['created_at'],
						'actor'       => false === $actor ? (string) ( $row['actor_label'] ?? '' ) : $actor->display_name,
						'action'      => (string) $row['action'],
						'object_type' => (string) $row['object_type'],
						'object_id'   => (int) $row['object_id'],
						'source'      => (string) $row['source'],
					);
				}
				break;
			default:
				/**
				 * Rows of an entity added through `eorb_report_export_entities`.
				 *
				 * @param array<int, array<string, mixed>> $records Records (empty).
				 * @param array<int, array<string, mixed>> $batch   Raw rows.
				 * @param int                        $user_id Requester.
				 */
				$extra = apply_filters( "eorb_report_export_rows_{$entity}", array(), $batch, $user_id );
				$out   = array_values( (array) $extra );
		}

		return $out;
	}

	/**
	 * A task's field value as report text: from the post's custom field when the task has a
	 * post, else its stored row (multi-select as a JSON list, yes / no as 1 / 0).
	 *
	 * @param int                            $field_id Field.
	 * @param int                            $task_id  Task.
	 * @param int|null                       $post_id  Linked post.
	 * @param array<int, array<int, string>> $stored   Stored rows by task, then field.
	 */
	private function task_field_text( int $field_id, int $task_id, ?int $post_id, array $stored ): string {
		$field = null === $this->task_values || null === $this->fields ? null : $this->fields->find( $field_id );
		if ( null === $field || null === $this->task_values ) {
			return $stored[ $task_id ][ $field_id ] ?? '';
		}
		$value = $this->task_values->value_of( $field, 'task', $task_id, $post_id );

		return null === $value ? '' : FieldValues::encode( $field, $value );
	}

	/**
	 * Field key => ID.
	 *
	 * @return array<string, int>
	 */
	private function field_ids(): array {
		$out = array();
		foreach ( null === $this->fields ? array() : $this->fields->all() as $field ) {
			$out[ $field->key ] = $field->id;
		}

		return $out;
	}

	/**
	 * Label type slug => taxonomy.
	 *
	 * @return array<string, string>
	 */
	private function label_taxonomies(): array {
		$out = array();
		foreach ( null === $this->label_types ? array() : $this->label_types->all() as $type ) {
			if ( null === $type->deleted_at ) {
				$out[ $type->slug ] = $type->taxonomy;
			}
		}

		return $out;
	}

	/**
	 * Term names of a task (EditorialOrbit labels) or its post (mapped taxonomies).
	 *
	 * @param int      $task_id  Task (0 = none).
	 * @param int|null $post_id  Post.
	 * @param string   $taxonomy Taxonomy.
	 * @return list<string>
	 */
	private function term_names( int $task_id, ?int $post_id, string $taxonomy ): array {
		$names = array();
		if ( $task_id > 0 && null !== $this->terms ) {
			foreach ( $this->terms->term_taxonomy_ids( 'task', $task_id ) as $tt ) {
				$term = get_term_by( 'term_taxonomy_id', (int) $tt, $taxonomy );
				if ( $term instanceof \WP_Term ) {
					$names[] = $term->name;
				}
			}
		}
		if ( null !== $post_id && $post_id > 0 ) {
			$terms = get_the_terms( $post_id, $taxonomy );
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$names[] = $term->name;
				}
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * A UTC database date as a site-time day.
	 *
	 * @param mixed $utc Value.
	 */
	private static function day( $utc ): string {
		return is_string( $utc ) ? (string) ReportFilters::utc_to_site_day( $utc ) : '';
	}
}
