<?php
/**
 * The vertical steps builder (SCR-WF-01; EO-WF-008, EO-WF-021; M1-T41): the body check for
 * `POST /workflows` and `PUT /workflows/{id}` and the builder script on Settings › Steps.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Builder;

use EditorialOrbit\Core\Admin\AssetLoader;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Workflows\Templates\StepActions;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistFeature;
use EditorialOrbit\Modules\Workflows\MultiStepEngine;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Part of MultiStepExtension (like ActivityLogFeature).
 *
 * - `rest_dispatch_request`: workflow bodies go through WorkflowValidator first, after the
 *   route's own permission check, so the builder gets every problem at once; a clean body is
 *   handed on, normalised, to the free controller, which saves it as a new version (EO-WF-009).
 * - `admin_enqueue_scripts`: the builder bundle on the Settings screen. It plugs into the free
 *   Steps section through `editorialOrbit.settings.registerStepsBuilder()`.
 *
 * boot() only adds hooks; services are resolved when the hooks run.
 */
final class BuilderFeature {

	/**
	 * Script and style handle of the builder.
	 */
	public const HANDLE = 'editorialorbit-workflow-builder';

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
	 * Register the validator.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton(
			WorkflowValidator::class,
			static fn( Container $c ): WorkflowValidator => new WorkflowValidator( $c->has( TeamRepository::class ) ? $c->get( TeamRepository::class ) : null )
		);
	}

	/**
	 * Hook the body check and the builder script.
	 */
	public function boot(): void {
		add_filter( 'rest_dispatch_request', array( $this, 'check_body' ), 10, 4 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_builder' ), 20 );
	}

	/**
	 * `rest_dispatch_request`: check a workflow body before the free controller saves it.
	 *
	 * @param mixed  $result  Null to let the route run.
	 * @param mixed  $request Request.
	 * @param string $route   Matched route.
	 * @param mixed  $handler Route handler.
	 * @return mixed The refusal, or `$result` unchanged.
	 */
	public function check_body( $result, $request = null, $route = '', $handler = null ) {
		unset( $handler );
		if ( null !== $result || ! $request instanceof WP_REST_Request || ! self::is_workflow_write( $request->get_method(), (string) $route ) ) {
			return $result;
		}

		$steps = $request->get_param( 'steps' );
		if ( null === $steps ) {
			return $result; // A new set without steps starts with Draft and Approval; a rename keeps the steps.
		}

		$checked = $this->container()->get( WorkflowValidator::class )->validate( $steps, $request->get_param( 'name' ) );
		if ( $checked instanceof WP_Error ) {
			return $checked;
		}

		$request->set_param( 'steps', $checked );

		return $result;
	}

	/**
	 * Whether a method and route save a workflow body.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Route pattern.
	 */
	public static function is_workflow_write( string $method, string $route ): bool {
		$method = strtoupper( $method );

		return ( 'POST' === $method && '/editorialorbit/v1/workflows' === $route )
			|| ( 'PUT' === $method && '/editorialorbit/v1/workflows/(?P<id>\d+)' === $route );
	}

	/**
	 * `admin_enqueue_scripts`: the builder on the Settings screen, for people who manage steps.
	 */
	public function enqueue_builder(): void {
		if ( ! wp_script_is( self::SETTINGS_HANDLE, 'enqueued' ) || ! current_user_can( 'eorb_manage_workflows' ) ) {
			return;
		}

		$dir   = trailingslashit( dirname( (string) EORB_FILE ) ) . 'build/';
		$asset = $dir . 'workflow-builder.asset.php';
		if ( ! is_readable( $dir . 'workflow-builder.js' ) || ! is_readable( $asset ) ) {
			return;
		}

		$data    = require $asset;
		$deps    = is_array( $data ) && is_array( $data['dependencies'] ?? null ) ? array_values( array_filter( $data['dependencies'], 'is_string' ) ) : array();
		$version = is_array( $data ) && is_string( $data['version'] ?? null ) ? $data['version'] : (string) EORB_VERSION;
		$url     = plugins_url( 'build/', (string) EORB_FILE );

		wp_register_script( self::HANDLE, $url . 'workflow-builder.js', array_merge( $deps, array( self::SETTINGS_HANDLE ) ), $version, true );
		wp_set_script_translations( self::HANDLE, 'editorialorbit', trailingslashit( dirname( (string) EORB_FILE ) ) . 'languages' );
		AssetLoader::translate_chunks( self::HANDLE, is_array( $data ) ? $data : array(), 'editorialorbit', trailingslashit( dirname( (string) EORB_FILE ) ) . 'languages' );
		wp_add_inline_script( self::HANDLE, 'window.editorialOrbitPro = window.editorialOrbitPro || {}; window.editorialOrbitPro.workflowBuilder = ' . wp_json_encode( self::boot_data() ) . ';', 'before' );
		wp_enqueue_script( self::HANDLE );

		if ( is_readable( $dir . 'workflow-builder.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . 'workflow-builder.css', array( 'editorialorbit-ui' ), $version );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
		// WordPress doesn't enqueue a script dependency's stylesheet: the dnd chunk's, if any.
		if ( in_array( 'editorialorbit-ui-dnd', $deps, true ) && wp_style_is( 'editorialorbit-ui-dnd', 'registered' ) ) {
			wp_enqueue_style( 'editorialorbit-ui-dnd' );
		}
	}

	/**
	 * What the builder needs besides REST: the step actions, the limits and the checklist rules
	 * with the label types and fields they can name (M1-T45).
	 *
	 * @return array<string, mixed>
	 */
	public static function boot_data(): array {
		$actions = array();
		foreach ( StepActions::all() as $key => $label ) {
			$actions[] = array(
				'key'   => $key,
				'label' => $label,
			);
		}

		return array(
			'actions'           => $actions,
			'maxSteps'          => MultiStepEngine::MAX_STEPS,
			'maxName'           => WorkflowValidator::MAX_NAME,
			'maxDays'           => WorkflowValidator::MAX_DUE_DAYS,
			'maxEscalationDays' => WorkflowValidator::MAX_ESCALATION_DAYS,
			'checklist'         => ChecklistFeature::builder_data(),
		);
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
