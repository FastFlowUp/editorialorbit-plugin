<?php
/**
 * Writing with the Workflows module off (R815).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Modules\ModuleRegistry;
use EditorialOrbit\Modules\Plan\PlanServiceProvider;
use EditorialOrbit\Modules\Plan\Writing\WritingServiceProvider;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Modules\Workflows\Editor\FeaturedImage\FeaturedImageService;
use EditorialOrbit\Modules\Workflows\Gate\ApprovalResetWatcher;
use EditorialOrbit\Modules\Workflows\Gate\PublishGate;
use EditorialOrbit\Modules\Workflows\Rest\ContentController;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Workflows\ContentControllerTest;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Plan's writing provider: with Workflows off it brings the Write tab's routes and services on
 * a container that has no Workflows service at all; with Workflows on it does nothing.
 *
 * @covers \EditorialOrbit\Modules\Plan\Writing\WritingServiceProvider
 * @covers TC-WF-005j (integration part)
 */
final class WritingWithoutWorkflowsTest extends PlanTestCase {

	/**
	 * A container with the core services and Plan only, and the writing provider registered
	 * as with Workflows off.
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * The writing provider under test.
	 *
	 * @var WritingServiceProvider
	 */
	private WritingServiceProvider $writing;

	public function set_up(): void {
		parent::set_up();

		$this->container = new Container();
		$plugin          = new Plugin( $this->container );
		$plugin->register_core_providers();
		( new PlanServiceProvider() )->register( $this->container );

		$this->writing = new WritingServiceProvider( static fn(): bool => false );
		$this->writing->register( $this->container );

		// Only the writing routes: no Workflows route is there to answer instead.
		$GLOBALS['wp_rest_server'] = new WP_REST_Server(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		$this->writing->register_routes();
	}

	public function test_it_is_a_plan_extension(): void {
		$this->assertContains( WritingServiceProvider::class, ModuleRegistry::with_built_ins()->extensions_of( 'plan' ) );
	}

	public function test_it_does_nothing_while_workflows_is_on(): void {
		$container = new Container();
		( new WritingServiceProvider( static fn(): bool => true ) )->register( $container );

		$this->assertFalse( $container->has( ContentService::class ) );
		$this->assertFalse( $container->has( ContentController::class ) );
	}

	public function test_the_services_resolve_without_any_workflows_service(): void {
		$this->assertFalse( $this->container->has( WorkflowService::class ) );
		$this->assertFalse( $this->container->has( PublishGate::class ) );
		$this->assertFalse( $this->container->has( ApprovalResetWatcher::class ) );
		$this->assertInstanceOf( ContentController::class, $this->container->get( ContentController::class ) );

		$routes = array_keys( rest_get_server()->get_routes( 'editorialorbit/v1' ) );
		$this->assertContains( '/editorialorbit/v1/tasks/(?P<id>\d+)/content', $routes );
		$this->assertContains( '/editorialorbit/v1/tasks/(?P<id>\d+)/content/lock', $routes );
		$this->assertContains( '/editorialorbit/v1/tasks/(?P<id>\d+)/content/versions', $routes );
		$this->assertContains( '/editorialorbit/v1/tasks/(?P<id>\d+)/content/versions/(?P<version>\d+)/restore', $routes );
		$this->assertContains( '/editorialorbit/v1/tasks/(?P<id>\d+)/content/suggestions/decisions', $routes );
		$this->assertContains( '/editorialorbit/v1/tasks/(?P<id>\d+)/geo-score', $routes );
		$this->assertInstanceOf( FeaturedImageService::class, $this->container->get( FeaturedImageService::class ) );
	}

	public function test_the_write_tab_loads_saves_and_keeps_versions(): void {
		$this->sign_in( 'editor' );
		$id = $this->make_task( array( 'title' => 'Writing without steps' ) );

		$load = $this->call( 'GET', '/tasks/' . $id . '/content' );
		$this->assertSame( 200, $load->get_status(), (string) wp_json_encode( $load->get_data() ) );
		$this->assertSame( 'doc', $load->get_data()['doc']['type'] );
		$this->assertTrue( $load->get_data()['can_edit'] );

		$save = $this->call(
			'PUT',
			'/tasks/' . $id . '/content',
			array(
				'doc'              => ContentControllerTest::fixture( 'paragraph' ),
				'title'            => 'Writing without steps',
				'expected_version' => $load->get_data()['version'],
			)
		);
		$this->assertSame( 200, $save->get_status(), (string) wp_json_encode( $save->get_data() ) );
		$this->assertSame( 'ok', $save->get_data()['sync_state'] );

		$again = $this->call( 'GET', '/tasks/' . $id . '/content' )->get_data();
		$this->assertSame( $save->get_data()['version'], $again['version'] );
		$this->assertSame( 'Plain & simple <text> with "quotes".', $again['doc']['content'][0]['content'][0]['text'] );

		$versions = $this->call( 'GET', '/tasks/' . $id . '/content/versions' );
		$this->assertSame( 200, $versions->get_status() );
		$this->assertNotEmpty( $versions->get_data() );

		$lock = $this->call( 'POST', '/tasks/' . $id . '/content/lock' );
		$this->assertSame( 200, $lock->get_status(), (string) wp_json_encode( $lock->get_data() ) );
	}

	public function test_the_task_shape_carries_the_content_summary(): void {
		$this->sign_in( 'editor' );
		$task = $this->service()->create( array( 'title' => 'Summary without steps' ) );
		$this->container->get( ContentService::class )->for_task( $task );

		$request = new WP_REST_Request( 'GET', '/editorialorbit/v1/tasks/' . $task->id );
		$request->set_param( 'include', array( 'content' ) );
		$data = $this->writing->task_rest_response( array( 'id' => $task->id ), $task, $request );

		$this->assertIsArray( $data['content'] );
		$this->assertArrayHasKey( 'word_count', $data['content'] );

		$request->set_param( 'include', array() );
		$this->assertArrayNotHasKey( 'content', $this->writing->task_rest_response( array( 'id' => $task->id ), $task, $request ) );
	}
}
