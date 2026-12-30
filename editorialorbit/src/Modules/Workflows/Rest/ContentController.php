<?php
/**
 * Editor content routes: `GET|PUT /tasks/{id}/content` (EO-WF-024, EO-WF-028, EO-WF-029),
 * `POST /tasks/{id}/content/sync` (retry or re-sync, EO-WF-028), the soft edit lock
 * `POST|DELETE /tasks/{id}/content/lock` (heartbeat and release, M1-T80) and the versions
 * routes `GET /tasks/{id}/content/versions`, `GET …/versions/{v}`, `POST …/versions/{v}/restore`
 * (EO-WF-027).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rest;

use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\Content;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\ContentVersion;
use EditorialOrbit\Modules\Workflows\Editor\DocSchema;
use EditorialOrbit\Modules\Workflows\Editor\EditLock;
use EditorialOrbit\Modules\Workflows\Editor\FeaturedImage\FeaturedImageService;
use EditorialOrbit\Modules\Workflows\Editor\HoldRelease;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Permissions (rest-api.md §4): every route needs `eorb_view_plan` and `eorb_view_task` (a task
 * the user can't see answers `404`). Saving and restoring also need `eorb_edit_task` and, when
 * the task has a linked post, `edit_post` on it (`403` otherwise); so does a re-sync, which
 * writes the post. Body params are checked in
 * the callbacks, after the permission check, so a signed-out call always answers `401`.
 */
final class ContentController extends RestController {

	public const MAX_PER_PAGE = 100;

	/**
	 * Content rules.
	 *
	 * @var ContentService
	 */
	private ContentService $service;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * The soft edit lock.
	 *
	 * @var EditLock|null
	 */
	private ?EditLock $lock;

	/**
	 * The task's featured image (R66).
	 *
	 * @var FeaturedImageService|null
	 */
	private ?FeaturedImageService $featured;

	/**
	 * Build the controller.
	 *
	 * @param ContentService            $service Content rules.
	 * @param TaskRepository            $tasks   Tasks.
	 * @param EditLock|null             $lock    The soft edit lock (none: the lock routes aren't registered).
	 * @param FeaturedImageService|null $featured The task's featured image (none: `featured_image` is null).
	 * @param HoldRelease|null          $release  Releases a refresh task's held content (`update_live`, M4-T43).
	 */
	public function __construct( ContentService $service, TaskRepository $tasks, ?EditLock $lock = null, ?FeaturedImageService $featured = null, private ?HoldRelease $release = null ) {
		parent::__construct();
		$this->service  = $service;
		$this->tasks    = $tasks;
		$this->lock     = $lock;
		$this->featured = $featured;
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$id_arg      = array(
			'id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
		$version_arg = $id_arg + array(
			'version' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/content',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/content/sync',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'sync' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $id_arg + array(
						'update_live' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		if ( null !== $this->lock ) {
			register_rest_route(
				self::NAMESPACE,
				'/tasks/(?P<id>\d+)/content/lock',
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'heartbeat' ),
						'permission_callback' => array( $this, 'update_item_permissions_check' ),
						'args'                => $id_arg + array(
							'take_over' => array(
								'type'    => 'boolean',
								'default' => false,
							),
						),
					),
					array(
						'methods'             => WP_REST_Server::DELETABLE,
						'callback'            => array( $this, 'release' ),
						'permission_callback' => array( $this, 'update_item_permissions_check' ),
						'args'                => $id_arg,
					),
				)
			);
		}

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/content/versions',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_versions' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => $id_arg + array(
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => self::MAX_PER_PAGE,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/content/versions/(?P<version>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_version' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => $version_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/content/versions/(?P<version>\d+)/restore',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'restore' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $version_arg,
				),
			)
		);
	}

	/**
	 * `eorb_view_plan` + `eorb_view_task`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->authorize( 'eorb_view_plan', MetaCaps::VIEW_TASK, (int) $request['id'] );
	}

	/**
	 * Viewer + `eorb_edit_task` + `edit_post` on the linked post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		$allowed = $this->get_item_permissions_check( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}

		$task = $this->tasks->get( (int) $request['id'] );
		if ( null === $task ) {
			return $this->not_found();
		}

		return ContentService::can_edit( $task, get_current_user_id() ) ? true : $this->forbidden();
	}

	/**
	 * `GET /tasks/{id}/content`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		return $this->with_task(
			$request,
			fn( Task $task ): array => $this->prepare_content( $this->service->for_task( $task ), $task )
		);
	}

	/**
	 * `PUT /tasks/{id}/content` → `{version, content_hash, sync_state, synced_at, warnings,
	 * removed_canonical_params?, removed_code?}` (the canonical URL's query parameters that aren't
	 * allowed; `true` when scripts or other code WordPress doesn't allow in posts were taken out).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$input = array();
		foreach ( array( 'doc', 'title', 'excerpt', 'seo', 'analysis', 'expected_version' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $input ): array {
				$result = $this->service->save( $task, $input );

				$data = array(
					'version'      => $result['content']->version,
					'content_hash' => $result['content']->content_hash,
					'sync_state'   => $result['sync']['sync_state'],
					'synced_at'    => Dates::to_iso( $result['sync']['synced_at'] ),
					'warnings'     => $result['sync']['warnings'],
				);
				if ( array() !== $result['removed_canonical_params'] ) {
					$data['removed_canonical_params'] = $result['removed_canonical_params'];
				}
				if ( $result['removed_code'] ) {
					$data['removed_code'] = true;
				}

				return $data;
			}
		);
	}

	/**
	 * `POST /tasks/{id}/content/sync` → `{sync_state, synced_at, warnings}`: write the content to
	 * the post again (Retry after "Couldn't update the post"). `409 eorb_detached`;
	 * `500 eorb_sync_failed` when it fails again (the post is unchanged, a retry is queued).
	 * `update_live: true` is **Update on site** on this site's card: a refresh task's held
	 * content is released to its live post first (M4-T43, needs the approval check and
	 * `eorb_publish`: `403 eorb_publish_gate` / `eorb_no_publish_cap`); `released` says whether
	 * it was held.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function sync( $request ) {
		return $this->with_task(
			$request,
			function ( Task $task ) use ( $request ) {
				$released = null;
				if ( true === $request->get_param( 'update_live' ) && null !== $this->release ) {
					$released = $this->release->release( $task, get_current_user_id() );
				}
				$result = $released ?? $this->service->resync( $task );
				if ( Content::SYNC_ERROR === $result['sync_state'] ) {
					return $this->error(
						'eorb_sync_failed',
						__( 'Couldn\'t update the post. Your content is saved; we\'ll try again in a few minutes.', 'editorialorbit' ),
						500,
						array(
							'sync_state' => $result['sync_state'],
							'sync_error' => $result['error'],
						)
					);
				}

				return array(
					'sync_state' => $result['sync_state'],
					'synced_at'  => Dates::to_iso( $result['synced_at'] ),
					'warnings'   => $result['warnings'],
					'released'   => null !== $released,
				);
			}
		);
	}

	/**
	 * `POST /tasks/{id}/content/lock` (`take_over?`) → `{editing: {user, at}|null, others:
	 * [{id, name, avatar}], version}`: the heartbeat of the Write tab, every 30 s while it is
	 * editable. `editing` is whoever holds the lock after it (this user when it was free);
	 * `others` is everyone else with the tab open, the holder first; `version` lets a reader
	 * load the holder's saved text. `409 eorb_detached`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function heartbeat( $request ) {
		$lock      = $this->lock;
		$take_over = in_array( $request->get_param( 'take_over' ), array( true, 1, '1', 'true' ), true );

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $lock, $take_over ): array {
				if ( null === $lock ) {
					return array();
				}
				$result = $lock->heartbeat( $task, get_current_user_id(), $take_over );

				return array(
					'editing' => $this->editing( $result['content'] ),
					'others'  => array_values( array_filter( array_map( array( self::class, 'person' ), $result['others'] ) ) ),
					'version' => $result['content']->version,
				);
			}
		);
	}

	/**
	 * `DELETE /tasks/{id}/content/lock` → `{released: bool}`: leaving the Write tab.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function release( $request ) {
		$lock = $this->lock;

		return $this->with_task(
			$request,
			static fn( Task $task ): array => array( 'released' => null !== $lock && $lock->release( $task, get_current_user_id() ) )
		);
	}

	/**
	 * `GET /tasks/{id}/content/versions` → `[{version, label, step_event, author, created_at}]`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_versions( $request ) {
		$task = $this->tasks->get( (int) $request['id'] );
		if ( null === $task ) {
			return $this->not_found();
		}

		$per_page = min( self::MAX_PER_PAGE, max( 1, (int) ( $request['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $request['page'] ?? 1 ) );
		$content  = $this->service->find( $task->id );
		if ( null === $content ) {
			return $this->with_pagination( rest_ensure_response( array() ), 0, $per_page );
		}

		$result = $this->service->versions( $content, $page, $per_page );
		$items  = array_map( fn( ContentVersion $version ): array => $this->prepare_version( $version, false ), $result['versions'] );

		return $this->with_pagination( rest_ensure_response( $items ), $result['total'], $per_page );
	}

	/**
	 * `GET /tasks/{id}/content/versions/{v}` → `{version, doc, title, label, author, created_at, step_event}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_version( $request ) {
		return $this->with_task(
			$request,
			function ( Task $task ) use ( $request ) {
				$content = $this->service->find( $task->id );
				$version = null === $content ? null : $this->service->version( $content, (int) $request['version'] );

				return null === $version ? $this->not_found() : $this->prepare_version( $version, true );
			}
		);
	}

	/**
	 * `POST /tasks/{id}/content/versions/{v}/restore` (`confirm: true`) → `{version, restored_from,
	 * kept_as, content}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore( $request ) {
		if ( ! in_array( $request->get_param( 'confirm' ), array( true, 1, '1', 'true' ), true ) ) {
			return $this->invalid_params( array( 'confirm' => __( 'Confirm that you want to restore this version.', 'editorialorbit' ) ) );
		}

		return $this->with_task(
			$request,
			function ( Task $task ) use ( $request ): array {
				$version = (int) $request['version'];
				$result  = $this->service->restore( $task, $version );
				$this->tasks->forget( $task->id );
				$fresh = $this->tasks->get( $task->id ) ?? $task;

				return array(
					'version'       => $result['content']->version,
					'restored_from' => $version,
					'kept_as'       => $result['version']?->version,
					'sync_state'    => $result['sync']['sync_state'],
					'content'       => $this->prepare_content( $result['content'], $fresh ),
				);
			}
		);
	}

	/**
	 * The content shape of `GET /tasks/{id}/content`.
	 *
	 * @param Content $content Content.
	 * @param Task    $task    Its task.
	 * @return array<string, mixed>
	 */
	public function prepare_content( Content $content, Task $task ): array {
		$seo = $content->seo;
		unset( $seo['excerpt'] );

		return array(
			'content_id'       => $content->id,
			'version'          => $content->version,
			'doc'              => $content->doc,
			'title'            => $task->title,
			'excerpt'          => $content->excerpt(),
			'seo'              => (object) $seo,
			'analysis'         => $content->analysis,
			'analysis_locale'  => self::analysis_locale( $content, $task ),
			'featured_image'   => $this->featured?->shape_for( $content, $task ),
			'word_count'       => $content->word_count,
			'open_suggestions' => $content->open_suggestions,
			'suggesters'       => $content->open_suggestions > 0 ? self::suggesters( $content->doc ) : array(),
			'sync_state'       => $content->sync_state,
			'synced_at'        => Dates::to_iso( $content->synced_at ),
			'detached'         => $content->is_detached() ? array(
				'at'     => Dates::to_iso( $content->detached_at ),
				'by'     => self::person( (int) $content->detached_by ),
				'reason' => (string) $content->detach_reason,
			) : null,
			'editing'          => $this->editing( $content ),
			'can_edit'         => ContentService::can_edit( $task, get_current_user_id() ),
			'updated_at'       => Dates::to_iso( $content->updated_at ),
		);
	}

	/**
	 * The language the SEO and readability analysis uses (EO-WF-033, M3-T37): the content's
	 * locale, else the task's, else the site's; filtered by `eorb_seo_analysis_locale`.
	 *
	 * @param Content $content Content.
	 * @param Task    $task    Task.
	 */
	private static function analysis_locale( Content $content, Task $task ): string {
		$locale = $content->locale ?? $task->locale ?? get_locale();

		/**
		 * Filters the locale of the yoastseo analysis (its Researcher language).
		 *
		 * @param string $locale WordPress locale, e.g. `en_US`.
		 * @param Task   $task   The task.
		 */
		$filtered = apply_filters( 'eorb_seo_analysis_locale', '' !== (string) $locale ? (string) $locale : 'en_US', $task );

		return is_string( $filtered ) && '' !== $filtered ? $filtered : 'en_US';
	}

	/**
	 * `{user, at}` of whoever holds the soft edit lock now, or null.
	 *
	 * @param Content $content Content.
	 * @return array{user: array{id: int, name: string, avatar: string}|null, at: string|null}|null
	 */
	private function editing( Content $content ): ?array {
		$holder = null;
		if ( null !== $this->lock ) {
			$holder = $this->lock->holder( $content );
		} elseif ( null !== $content->editing_user_id && null !== $content->editing_at ) {
			$at     = strtotime( $content->editing_at . ' UTC' );
			$holder = false !== $at && time() - $at <= EditLock::EXPIRES_SECONDS ? $content->editing_user_id : null;
		}

		return null === $holder ? null : array(
			'user' => self::person( $holder ),
			'at'   => Dates::to_iso( $content->editing_at ),
		);
	}

	/**
	 * A version shape.
	 *
	 * @param ContentVersion $version  Version.
	 * @param bool           $with_doc Whether to include the doc.
	 * @return array<string, mixed>
	 */
	private function prepare_version( ContentVersion $version, bool $with_doc ): array {
		$data = array(
			'version'    => $version->version,
			'label'      => self::label( $version->label ),
			'step_event' => $version->step_event,
			'step_id'    => $version->step_id,
			'title'      => $version->title,
			'author'     => self::person( $version->author_id ),
			'created_at' => Dates::to_iso( $version->created_at ),
		);
		if ( $with_doc ) {
			$data['doc'] = $version->doc;
		}

		return $data;
	}

	/**
	 * The label to show for a stored version label.
	 *
	 * @param string $label Stored label.
	 */
	private static function label( string $label ): string {
		if ( 'before_reattach' === $label ) {
			return __( 'Before moving back from WordPress', 'editorialorbit' );
		}
		if ( 'reattached' === $label ) {
			return __( 'Moved back from WordPress', 'editorialorbit' );
		}
		if ( ContentService::IMPORTED_LABEL === $label ) {
			return __( 'Imported from the post', 'editorialorbit' );
		}
		if ( 1 === preg_match( '/^before_restore:(\d+)$/', $label, $match ) ) {
			/* translators: %d: version number. */
			return sprintf( __( 'Before restoring version %d', 'editorialorbit' ), (int) $match[1] );
		}
		if ( 1 === preg_match( '/^restored:(\d+)$/', $label, $match ) ) {
			/* translators: %d: version number. */
			return sprintf( __( 'Restored from version %d', 'editorialorbit' ), (int) $match[1] );
		}

		return $label;
	}

	/**
	 * `{id, name, avatar}` of a user, or null.
	 *
	 * @param int $user_id User.
	 * @return array{id: int, name: string, avatar: string}|null
	 */
	private static function person( int $user_id ): ?array {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			return null;
		}

		return array(
			'id'     => $user->ID,
			'name'   => $user->display_name,
			'avatar' => (string) get_avatar_url( $user->ID ),
		);
	}

	/**
	 * The people whose suggested edits are in the doc (EO-WF-026: shown with their name).
	 *
	 * @param array<string, mixed> $doc Doc.
	 * @return list<array{id: int, name: string, avatar: string}>
	 */
	private static function suggesters( array $doc ): array {
		$ids = array();
		DocSchema::walk(
			$doc,
			static function ( array $node ) use ( &$ids ): void {
				foreach ( is_array( $node['marks'] ?? null ) ? $node['marks'] : array() as $mark ) {
					if ( is_array( $mark ) && in_array( $mark['type'] ?? '', array( 'eoInsertion', 'eoDeletion' ), true ) ) {
						$user_id = (int) ( is_array( $mark['attrs'] ?? null ) ? ( $mark['attrs']['user_id'] ?? 0 ) : 0 );
						if ( $user_id > 0 ) {
							$ids[ $user_id ] = true;
						}
					}
				}
			}
		);

		$people = array();
		foreach ( array_slice( array_keys( $ids ), 0, 50 ) as $user_id ) {
			$person = self::person( $user_id );
			if ( null !== $person ) {
				$people[] = $person;
			}
		}

		return $people;
	}

	/**
	 * Load the task and run the callback, turning RestError into its WP_Error.
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param callable        $callback Gets the Task.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @phpstan-param callable(Task): mixed $callback
	 * @return WP_REST_Response|WP_Error
	 */
	private function with_task( $request, callable $callback ) {
		$this->tasks->forget( (int) $request['id'] );
		$task = $this->tasks->get( (int) $request['id'] );
		if ( null === $task ) {
			return $this->not_found();
		}

		return $this->respond( static fn() => $callback( $task ) );
	}
}
