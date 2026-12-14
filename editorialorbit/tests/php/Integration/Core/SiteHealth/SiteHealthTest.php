<?php
/**
 * Site Health tests and Info section (EO-CORE-013).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\SiteHealth;

use ActionScheduler;
use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\SiteHealth\InfoSection;
use EditorialOrbit\Core\SiteHealth\PublishedWithoutApproval;
use EditorialOrbit\Core\SiteHealth\SiteHealthServiceProvider;
use EditorialOrbit\Core\SiteHealth\Tests;
use EditorialOrbit\Modules\Workflows\Gate\GateGuard;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Plugin;
use EditorialOrbit\Support\Url;
use EditorialOrbit\Tests\Integration\Modules\Workflows\WorkflowsTestCase;

/**
 * Runs on the shared test database: assertions name the rows each test made.
 */
final class SiteHealthTest extends WorkflowsTestCase {

	/**
	 * Outgoing requests seen: URLs.
	 *
	 * @var list<string>
	 */
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();
		$provider = new SiteHealthServiceProvider();
		$provider->register( Plugin::instance()->container() );
		$this->requests = array();
	}

	public function tear_down(): void {
		remove_all_filters( 'eorb_settings_schema_general' );
		parent::tear_down();
	}

	/**
	 * The tests.
	 */
	private function tests(): Tests {
		return Plugin::instance()->container()->get( Tests::class );
	}

	/**
	 * A task whose linked post a raw SQL change published: [task ID, post ID].
	 *
	 * @return array{0: int, 1: int}
	 */
	private function published_by_sql(): array {
		global $wpdb;

		$this->sign_in( 'editor' );
		$id      = $this->make_task( array( 'title' => 'Raw SQL post' ) );
		$post_id = (int) $this->task( $id )->post_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the bypass under test.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );

		return array( $id, $post_id );
	}

	/**
	 * Set the gate state of a task's run.
	 *
	 * @param int    $task_id Task.
	 * @param string $state   Gate state.
	 */
	private function set_gate_state( int $task_id, string $state ): void {
		$run = $this->run_of( $task_id );
		$this->assertNotNull( $run );
		Plugin::instance()->container()->get( RunRepository::class )->update( $run->id, array( 'gate_state' => $state ) );
	}

	/**
	 * A post published by raw SQL is Critical with a link to its task; overridden, imported and
	 * properly approved posts are not listed.
	 *
	 * @covers TC-CORE-013
	 */
	public function test_published_without_approval_is_critical_and_links_to_the_task(): void {
		list( $bypassed )   = $this->published_by_sql();
		list( $overridden ) = $this->published_by_sql();
		$this->set_gate_state( $overridden, Run::GATE_OVERRIDDEN );
		list( $imported ) = $this->published_by_sql();
		$this->set_gate_state( $imported, Run::GATE_PASSED_IMPORTED );

		$approved = $this->make_task( array( 'title' => 'Approved post' ) );
		$this->approve( $approved );
		$approved_post = (int) $this->task( $approved )->post_id;
		$this->sign_in( 'administrator' );
		$response = $this->call( 'PATCH', '/tasks/' . $approved, array( 'status' => 'published' ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'publish', get_post_status( $approved_post ) );

		$check  = Plugin::instance()->container()->get( PublishedWithoutApproval::class );
		$listed = array_column( $check->find(), 'task_id' );
		$this->assertContains( $bypassed, $listed );
		$this->assertNotContains( $overridden, $listed );
		$this->assertNotContains( $imported, $listed );
		$this->assertNotContains( $approved, $listed );

		$result = $check->run();
		$this->assertSame( 'critical', $result['status'] );
		$this->assertSame( 'Posts published without approval', $result['label'] );
		$this->assertSame( PublishedWithoutApproval::TEST, $result['test'] );
		$this->assertStringContainsString( esc_url( Url::task( $bypassed ) ), $result['description'] );
		$this->assertStringContainsString( 'TSK-' . $bypassed, $result['description'] );

		$registered = $this->tests()->register( array( 'direct' => array() ) );
		$this->assertArrayHasKey( PublishedWithoutApproval::TEST, $registered['direct'] );
	}

	/**
	 * Separate results for a module dependency problem, failed jobs and a schema behind; all
	 * pass on a healthy site.
	 *
	 * @covers TC-CORE-013b
	 */
	public function test_modules_jobs_and_schema_results(): void {
		$tests = $this->tests();

		$this->assertSame( 'good', $tests->schema_version()['status'] );
		$this->assertSame( 'good', $tests->modules()['status'] );
		$failed_before = (int) ActionScheduler::store()->query_actions(
			array(
				'group'  => JobScheduler::group( 'core' ),
				'status' => 'failed',
			),
			'count'
		);
		if ( 0 === $failed_before ) {
			$this->assertSame( 'good', $tests->failed_jobs()['status'] );
		}

		// Briefs on with Workflows off.
		$modules              = (array) get_option( ModuleLoader::OPTION, array() );
		$modules['workflows'] = false;
		$modules['briefs']    = true;
		update_option( ModuleLoader::OPTION, $modules );
		$result = $tests->modules();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertArrayHasKey( 'briefs', $tests->module_problems() );
		$this->assertStringContainsString( 'workflows', $tests->module_problems()['briefs'] );

		// Three failed notification emails.
		$store = ActionScheduler::store();
		for ( $i = 0; $i < 3; $i++ ) {
			$action_id = as_schedule_single_action( time() - MINUTE_IN_SECONDS, 'eorb_notification_email', array( array( 'group_key' => '1:' . $i ) ), JobScheduler::group( 'core' ) );
			$store->log_execution( $action_id ); // As Action Scheduler does before it runs an action.
			$store->mark_failure( $action_id );
		}
		$failed = $tests->failed_jobs();
		$this->assertSame( 'recommended', $failed['status'] );
		$this->assertStringContainsString( (string) ( $failed_before + 3 ), $failed['description'] );
		$this->assertStringContainsString( 'editorialorbit-core', $failed['description'] );
		$this->assertStringContainsString( 'page=action-scheduler', $failed['actions'] );
		$this->assertStringContainsString( 'status=failed', $failed['actions'] );

		// Schema version behind.
		$target = Plugin::instance()->container()->get( Migrator::class )->target_version();
		update_option( Migrator::VERSION_OPTION, $target - 1 );
		$schema = $tests->schema_version();
		$this->assertSame( 'critical', $schema['status'] );
		$this->assertSame( Tests::SCHEMA, $schema['test'] );

		$ids = array_keys( $tests->register( array( 'direct' => array() ) )['direct'] );
		foreach ( array( Tests::SCHEMA, Tests::MODULES, Tests::LATE, Tests::FAILED ) as $id ) {
			$this->assertContains( $id, $ids );
		}
	}

	/**
	 * The Info section lists versions, modules, table rows and settings, and no secret value or
	 * last-4 fragment.
	 *
	 * @covers TC-CORE-013c
	 */
	public function test_info_section_has_no_secrets(): void {
		add_filter(
			'eorb_settings_schema_general',
			static function ( array $fields ): array {
				$keep = static fn( $value ) => $value;
				// Values a secret-looking key holds, at the top level and nested in an object.
				foreach ( array( 'ai_key', 'oauth_token', 'google' ) as $key ) {
					$fields[ $key ] = array(
						'type'     => 'custom',
						'default'  => '',
						'validate' => $keep,
					);
				}
				return $fields;
			}
		);
		$general                = (array) get_option( 'eorb_settings_general', array() );
		$general['ai_key']      = 'sk-ant-api03-Zq9XwV7mRt';
		$general['oauth_token'] = 'ya29.Kp4LmQ8nJs';
		$general['google']      = array(
			'client_id'     => 'abc.apps.googleusercontent.com',
			'client_secret' => 'GOCSPX-Hd3sW1nT',
		);
		update_option( 'eorb_settings_general', $general );

		$info = Plugin::instance()->container()->get( InfoSection::class )->add( array() );
		$this->assertArrayHasKey( InfoSection::SECTION, $info );
		$fields = $info[ InfoSection::SECTION ]['fields'];

		$this->assertSame( EORB_VERSION, $fields['version']['value'] );
		$this->assertStringContainsString( 'plan', $fields['modules']['value'] );
		$this->assertStringContainsString( 'eorb_tasks:', $fields['tables']['value'] );
		$this->assertStringContainsString( 'delete_data_on_uninstall: false', $fields['settings_general']['value'] );
		$this->assertArrayHasKey( 'external_requests_disabled', $fields );

		$dump = (string) wp_json_encode( $info );
		$this->assertStringContainsString( 'abc.apps.googleusercontent.com', $dump, 'Non-secret parts of an object stay.' );
		foreach ( array( 'Zq9XwV7mRt', 'V7mRt', '7mRt', 'Kp4LmQ8nJs', '8nJs', 'GOCSPX', 'W1nT', 'client_secret', 'ai_key', 'oauth_token' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $dump );
		}
	}

	/**
	 * Running every EditorialOrbit test and building the Info section makes no outgoing request.
	 *
	 * @covers TC-CORE-013d
	 */
	public function test_checks_make_no_requests(): void {
		add_filter( 'pre_http_request', array( $this, 'record_request' ), PHP_INT_MIN, 3 );

		$tests = $this->tests()->register( array( 'direct' => array() ) );
		foreach ( $tests['direct'] as $id => $test ) {
			if ( 0 === strpos( (string) $id, 'eorb_' ) ) {
				$result = call_user_func( $test['test'] );
				$this->assertIsArray( $result );
				$this->assertContains( $result['status'], array( 'good', 'recommended', 'critical' ) );
			}
		}
		Plugin::instance()->container()->get( InfoSection::class )->add( array() );

		remove_filter( 'pre_http_request', array( $this, 'record_request' ), PHP_INT_MIN );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * `pre_http_request` recorder: notes the URL and stops the request.
	 *
	 * @param mixed  $preempt Earlier value.
	 * @param mixed  $args    Arguments.
	 * @param string $url     Address.
	 * @return array<string, mixed>
	 */
	public function record_request( $preempt, $args, $url ): array {
		unset( $preempt, $args );
		$this->requests[] = (string) $url;

		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Also covers GateGuard: a post published inside allow() with a passed run is not listed.
	 */
	public function test_published_inside_gate_guard_with_passed_run_is_not_listed(): void {
		$this->sign_in( 'editor' );
		$id      = $this->make_task( array( 'title' => 'Guarded' ) );
		$post_id = (int) $this->task( $id )->post_id;
		$this->set_gate_state( $id, Run::GATE_PASSED );
		GateGuard::allow( $post_id, static fn() => wp_publish_post( $post_id ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		$listed = array_column( Plugin::instance()->container()->get( PublishedWithoutApproval::class )->find(), 'task_id' );
		$this->assertNotContains( $id, $listed );
	}
}
