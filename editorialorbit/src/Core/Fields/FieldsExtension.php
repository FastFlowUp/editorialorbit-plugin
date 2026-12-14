<?php
/**
 * Pro custom fields (R12, EO-SET-007, M1-T21): a Core extension (overview.md §2.1).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Core\Fields\Rest\FieldsController;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded by the free module loader with Core when Pro is entitled. Adds the `/fields` routes,
 * the Settings › Fields & labels script and the task, campaign, Plan filter and step bridges
 * (TaskFields). boot() only adds hooks; services (and the database) are resolved when the
 * hooks run. The tables come with the free plugin's schema.
 */
final class FieldsExtension implements ServiceProvider {

	/**
	 * Script and style handle of the Settings part.
	 */
	public const HANDLE = 'editorialorbit-custom-fields';

	/**
	 * The free Settings screen's script handle.
	 */
	private const SETTINGS_HANDLE = 'editorialorbit-settings';

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( FieldRepository::class, static fn(): FieldRepository => new FieldRepository() );
		$container->singleton( FieldValueRepository::class, static fn(): FieldValueRepository => new FieldValueRepository() );
		$container->singleton( AcfBridge::class, static fn(): AcfBridge => new AcfBridge() );
		$container->singleton( FieldMetaRepository::class, static fn(): FieldMetaRepository => new FieldMetaRepository() );
		$container->singleton(
			FieldValues::class,
			static fn( Container $c ): FieldValues => new FieldValues(
				$c->get( FieldRepository::class ),
				$c->get( FieldValueRepository::class ),
				$c->get( AcfBridge::class ),
				$c->get( FieldMetaRepository::class )
			)
		);
		$container->singleton(
			PostMetaFields::class,
			static fn( Container $c ): PostMetaFields => new PostMetaFields(
				$c->get( FieldRepository::class ),
				$c->get( FieldValues::class ),
				$c->get( FieldMetaRepository::class ),
				$c->get( AcfBridge::class )
			)
		);
		$container->singleton(
			FieldValueMover::class,
			static fn( Container $c ): FieldValueMover => new FieldValueMover(
				$c->get( FieldValueRepository::class ),
				$c->get( FieldValues::class ),
				$c->has( JobScheduler::class ) ? $c->get( JobScheduler::class ) : new JobScheduler()
			)
		);
		$container->singleton(
			FieldService::class,
			static fn( Container $c ): FieldService => new FieldService(
				$c->get( FieldRepository::class ),
				$c->get( FieldValueRepository::class ),
				$c->get( AcfBridge::class ),
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null,
				$c->get( FieldValues::class )
			)
		);
		$container->singleton(
			TaskFields::class,
			static fn( Container $c ): TaskFields => new TaskFields(
				$c->get( FieldRepository::class ),
				$c->get( FieldValues::class ),
				$c->get( FieldValueRepository::class ),
				$c->has( TaskRepository::class ) ? $c->get( TaskRepository::class ) : null,
				$c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null
			)
		);
		$container->singleton(
			FieldsController::class,
			static fn( Container $c ): FieldsController => new FieldsController(
				$c->get( FieldRepository::class ),
				$c->get( FieldService::class ),
				$c->get( FieldValues::class ),
				$c->get( PostMetaFields::class )
			)
		);
	}

	/**
	 * Hook the routes, the bridges and the Settings script.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_rest_response' ), 10, 2 );
		add_action( 'eorb_task_rest_batch', array( $this, 'task_rest_batch' ) );
		add_filter( 'eorb_task_filters', array( $this, 'task_filters' ) );
		add_filter( 'eorb_task_query_args', array( $this, 'task_query_args' ) );
		add_filter( 'eorb_step_required_fields', array( $this, 'step_required_fields' ), 10, 3 );
		add_filter( 'rest_dispatch_request', array( $this, 'rest_dispatch_request' ), 10, 2 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'rest_request_after_callbacks' ), 10, 3 );
		add_action( 'eorb_campaign_deleted', array( $this, 'campaign_deleted' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_settings' ), 20 );
		// Custom post types register on `init` too; ours come after them (EO-SET-019).
		add_action( 'init', array( $this, 'register_post_meta' ), 99 );
		add_action( 'eorb_task_post_linked', array( $this, 'task_post_linked' ), 10, 2 );
		add_action( 'eorb_task_post_unlinked', array( $this, 'task_post_unlinked' ), 10, 2 );
		add_action( FieldValueMover::HOOK, array( $this, 'move_values' ) );
		add_action( 'admin_init', array( $this, 'resume_move' ) );
		// A renamed ACF field changes the custom field an older "Use ACF field" field keeps.
		add_filter( 'acf/update_field', array( $this, 'acf_field_saved' ) );
		add_filter( 'site_status_tests', array( $this, 'site_status_tests' ) );
	}

	/**
	 * `init`: every active field becomes a registered custom field on its post types.
	 */
	public function register_post_meta(): void {
		$this->container()->get( PostMetaFields::class )->register();
	}

	/**
	 * `eorb_task_post_linked`: held values go to the post.
	 *
	 * @param mixed $task    Task.
	 * @param mixed $post_id Post.
	 */
	public function task_post_linked( $task, $post_id = 0 ): void {
		$this->bridge()->post_linked( $task, $post_id );
	}

	/**
	 * `eorb_task_post_unlinked`: the task keeps a copy of the post's values.
	 *
	 * @param mixed $task    Task.
	 * @param mixed $post_id Post.
	 */
	public function task_post_unlinked( $task, $post_id = 0 ): void {
		$this->bridge()->post_unlinked( $task, $post_id );
	}

	/**
	 * `eorb_field_values_move`: one batch of the one-off move to post meta.
	 *
	 * @param mixed $payload Job argument.
	 */
	public function move_values( $payload = array() ): void {
		$this->container()->get( FieldValueMover::class )->run( $payload );
	}

	/**
	 * `eorb_task_rest_batch`: the stored values of a page of tasks in one query, for the tasks
	 * without a post and the fields a post doesn't have yet (instead of one query per task).
	 *
	 * @param mixed $tasks Tasks.
	 */
	public function task_rest_batch( $tasks ): void {
		$ids = array();
		foreach ( is_array( $tasks ) ? $tasks : array() as $task ) {
			if ( is_object( $task ) && isset( $task->id ) ) {
				$ids[] = (int) $task->id;
			}
		}
		if ( array() !== $ids && array() !== $this->container()->get( FieldRepository::class )->all() ) {
			$this->container()->get( FieldValues::class )->prime( 'task', $ids );
		}
	}

	/**
	 * `acf/update_field`: the registered custom fields are worked out again on the next request.
	 *
	 * @param mixed $field ACF field.
	 * @return mixed
	 */
	public function acf_field_saved( $field ) {
		delete_option( FieldRepository::META_MAP_OPTION );

		return $field;
	}

	/**
	 * `admin_init`: queue the move again if its batches stopped coming (jobs.md §2).
	 */
	public function resume_move(): void {
		$this->container()->get( FieldValueMover::class )->resume();
	}

	/**
	 * `site_status_tests`: "Custom fields are stored on posts" (EO-SET-019).
	 *
	 * @param mixed $tests Tests.
	 * @return mixed
	 */
	public function site_status_tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$tests['direct']['eorb_field_values_move'] = array(
			'label' => __( 'EditorialOrbit custom fields are stored on posts', 'editorialorbit' ),
			'test'  => array( $this, 'site_status_result' ),
		);

		return $tests;
	}

	/**
	 * The Site Health result of the move.
	 *
	 * @return array<string, mixed>
	 */
	public function site_status_result(): array {
		$status = $this->container()->get( FieldValueMover::class )->status();
		$result = array(
			'label'       => __( 'EditorialOrbit custom fields are stored on posts', 'editorialorbit' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'EditorialOrbit', 'editorialorbit' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Custom field values of tasks are WordPress custom fields on their posts, so themes, plugins and the WordPress REST API read them.', 'editorialorbit' ) . '</p>',
			'actions'     => '',
			'test'        => 'eorb_field_values_move',
		);

		if ( in_array( $status['state'], array( 'queued', 'running' ), true ) ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'EditorialOrbit is moving custom field values to posts', 'editorialorbit' );
			$result['description'] = '<p>' . esc_html(
				sprintf(
					/* translators: 1: values moved so far, 2: values left. */
					__( '%1$d moved, %2$d left. It runs in the background; tasks show every value meanwhile.', 'editorialorbit' ),
					(int) $status['moved'],
					(int) $status['left']
				)
			) . '</p>';
		} elseif ( (int) $status['kept'] > 0 ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Some EditorialOrbit custom field values were kept on tasks', 'editorialorbit' );
			$result['description'] = '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of values. */
					_n(
						'%d value wasn’t moved because the post already had a different value in that custom field. The post’s value is the one shown; the older one is kept, not deleted.',
						'%d values weren’t moved because the posts already had a different value in those custom fields. The posts’ values are the ones shown; the older ones are kept, not deleted.',
						(int) $status['kept'],
						'editorialorbit'
					),
					(int) $status['kept']
				)
			) . '</p>';
		}

		return $result;
	}

	/**
	 * Nothing to install: the tables come with the free plugin's schema.
	 */
	public function activate(): void {}

	/**
	 * Definitions and values stay when Pro is off (overview.md rule 1).
	 */
	public function deactivate(): void {}

	/**
	 * Register the `/fields` routes.
	 */
	public function register_routes(): void {
		$this->container()->get( FieldsController::class )->register_routes();
	}

	/**
	 * `eorb_task_rest_response`: add `fields`.
	 *
	 * @param mixed $data Task shape.
	 * @param mixed $task The task.
	 * @return mixed
	 */
	public function task_rest_response( $data, $task = null ) {
		return $this->bridge()->task_response( $data, $task );
	}

	/**
	 * `eorb_task_filters`: add `fields[]`.
	 *
	 * @param mixed $filters Filters.
	 * @return mixed
	 */
	public function task_filters( $filters ) {
		return $this->bridge()->task_filters( $filters );
	}

	/**
	 * `eorb_task_query_args`: `field[]` → `ids`.
	 *
	 * @param mixed $args Arguments.
	 * @return mixed
	 */
	public function task_query_args( $args ) {
		return $this->bridge()->query_args( $args );
	}

	/**
	 * `eorb_step_required_fields`: empty required fields → `missing[]`.
	 *
	 * @param mixed $required Required.
	 * @param mixed $step     Step.
	 * @param mixed $task     Task.
	 * @return mixed
	 */
	public function step_required_fields( $required, $step = null, $task = null ) {
		return $this->bridge()->step_required_fields( $required, $step, $task );
	}

	/**
	 * `rest_dispatch_request`: check `fields` of a task or campaign write.
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function rest_dispatch_request( $result, $request ) {
		return $this->bridge()->check_write( $result, $request );
	}

	/**
	 * `rest_request_after_callbacks`: write the checked values; campaign `fields`.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function rest_request_after_callbacks( $response, $handler, $request ) {
		return $this->bridge()->apply_write( $response, $handler, $request );
	}

	/**
	 * `eorb_campaign_deleted`: remove its values.
	 *
	 * @param mixed $campaign Campaign.
	 */
	public function campaign_deleted( $campaign ): void {
		$this->bridge()->campaign_deleted( $campaign );
	}

	/**
	 * `admin_enqueue_scripts`: the custom fields part of Settings › Fields & labels. It plugs
	 * into the free section through `editorialOrbit.settings.registerCustomFields()`.
	 */
	public function enqueue_settings(): void {
		if ( ! wp_script_is( self::SETTINGS_HANDLE, 'enqueued' ) || ! current_user_can( 'eorb_manage_settings' ) ) {
			return;
		}

		$dir   = trailingslashit( dirname( (string) EORB_FILE ) ) . 'build/';
		$asset = $dir . 'custom-fields.asset.php';
		if ( ! is_readable( $dir . 'custom-fields.js' ) || ! is_readable( $asset ) ) {
			return;
		}

		$data    = require $asset;
		$deps    = is_array( $data ) && is_array( $data['dependencies'] ?? null ) ? array_values( array_filter( $data['dependencies'], 'is_string' ) ) : array();
		$version = is_array( $data ) && is_string( $data['version'] ?? null ) ? $data['version'] : (string) EORB_VERSION;
		$url     = plugins_url( 'build/', (string) EORB_FILE );

		wp_register_script( self::HANDLE, $url . 'custom-fields.js', array_merge( $deps, array( self::SETTINGS_HANDLE ) ), $version, true );
		wp_set_script_translations( self::HANDLE, 'editorialorbit', trailingslashit( dirname( (string) EORB_FILE ) ) . 'languages' );
		AssetLoader::translate_chunks( self::HANDLE, is_array( $data ) ? $data : array(), 'editorialorbit', trailingslashit( dirname( (string) EORB_FILE ) ) . 'languages' );
		wp_add_inline_script(
			self::HANDLE,
			'window.editorialOrbitPro = window.editorialOrbitPro || {}; window.editorialOrbitPro.customFields = ' . wp_json_encode( $this->boot_data() ) . ';',
			'before'
		);
		wp_enqueue_script( self::HANDLE );

		if ( is_readable( $dir . 'custom-fields.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . 'custom-fields.css', array( 'editorialorbit-ui' ), $version );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
	}

	/**
	 * What the editor needs besides REST: whether ACF is on, the post types offered and how
	 * the one-off move to post meta is going.
	 *
	 * @return array<string, mixed>
	 */
	public function boot_data(): array {
		$post_types = array();
		foreach ( FieldService::allowed_post_types() as $name ) {
			$object = get_post_type_object( $name );
			if ( null !== $object ) {
				$post_types[] = array(
					'value' => $name,
					'label' => (string) $object->labels->name,
				);
			}
		}

		$move = $this->container()->get( FieldValueMover::class )->status();

		return array(
			'acfActive'  => $this->container()->get( AcfBridge::class )->is_active(),
			'postTypes'  => $post_types,
			'limitMax'   => FieldService::LIMIT_MAX,
			'choicesMax' => FieldService::CHOICES_MAX,
			'move'       => array(
				'state' => $move['state'],
				'moved' => (int) $move['moved'],
				'kept'  => (int) $move['kept'],
				'left'  => (int) $move['left'],
			),
		);
	}

	/**
	 * The bridge.
	 */
	private function bridge(): TaskFields {
		return $this->container()->get( TaskFields::class );
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container;
	}
}
