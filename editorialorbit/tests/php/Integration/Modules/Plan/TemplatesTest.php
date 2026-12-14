<?php
/**
 * Campaign and task templates (M1-T109, EO-PLAN-029).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Modules\Briefs\BriefService;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskService;
use EditorialOrbit\Plugin;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldsExtension;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Core\Fields\Rest\FieldsController;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Templates\TemplatesAssets;
use EditorialOrbit\Modules\Plan\Templates\TemplatesController;
use EditorialOrbit\Modules\Plan\Templates\TemplatesServiceProvider;

/**
 * Save as template, start from template, manage templates and who may do what.
 *
 * @covers \EditorialOrbit\Modules\Plan\Templates\TemplatesController
 * @covers \EditorialOrbit\Modules\Plan\Templates\TemplateApplier
 * @covers \EditorialOrbit\Modules\Plan\Templates\TemplateBuilder
 */
final class TemplatesTest extends CampaignsTestCase {

	/**
	 * Admin user.
	 *
	 * @var int
	 */
	private int $admin = 0;

	public function set_up(): void {
		parent::set_up();

		if ( ! $this->container()->has( FieldsController::class ) ) {
			Plugin::instance()->add_provider( new FieldsExtension() );
		}
		if ( ! $this->container()->has( TemplatesController::class ) ) {
			Plugin::instance()->add_provider( new TemplatesServiceProvider() );
		} else {
			// Rebuild the template services so they use the field services bound for this test.
			( new TemplatesServiceProvider() )->register( $this->container() );
		}
		$this->container()->get( FieldRepository::class )->forget();
		$this->container()->get( FieldValues::class )->forget();
		// Build the routes again from the services bound now: a route kept from an earlier
		// server would answer with a field list cached by another test.
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		$this->admin = $this->sign_in( 'administrator' );

		$type = $this->container()->get( LabelTypeRegistry::class )->create(
			array(
				'name'         => 'Audience',
				'slug'         => 'audience',
				'object_types' => array( 'post', 'task' ),
			)
		);
		wp_insert_term( 'SMB', $type->taxonomy );

		$response = $this->call(
			'POST',
			'/fields',
			array(
				'key'     => 'target_market',
				'label'   => 'Target market',
				'type'    => 'dropdown',
				'choices' => array( 'EMEA', 'APAC' ),
				'targets' => array(
					'post_types' => array( 'post' ),
					'campaigns'  => true,
				),
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		// Each REST call here shares one request: drop the field list read before the field existed.
		$this->container()->get( FieldRepository::class )->forget();
		$this->container()->get( FieldValues::class )->forget();
	}

	public function tear_down(): void {
		foreach ( get_taxonomies() as $taxonomy ) {
			if ( str_starts_with( (string) $taxonomy, LabelType::TAXONOMY_PREFIX ) ) {
				unregister_taxonomy( (string) $taxonomy );
			}
		}
		$this->container()->get( LabelTypeRepository::class )->flush();
		parent::tear_down();
	}

	/**
	 * "Q4 Launch" with 2 sub-campaigns and tasks, saved as "Product launch": the template keeps
	 * fields, labels, steps, brief, the tree and task skeletons, but no dates, people or writing.
	 *
	 * @covers TC-PLAN-029
	 */
	public function test_save_campaign_as_template_keeps_structure_not_work(): void {
		$root = $this->launch_campaign();

		$response = $this->call(
			'POST',
			'/templates',
			array(
				'from_campaign_id' => $root,
				'name'             => 'Product launch',
				'description'      => 'Seven-day launch',
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();

		$this->assertSame( 'campaign', $data['type'] );
		$this->assertSame( 3, $data['summary']['campaigns'] );
		$this->assertSame( 3, $data['summary']['tasks'] );
		$this->assertTrue( $data['summary']['brief'] );

		$node = $data['payload']['campaign'];
		$this->assertSame( 'Q4 Launch', $node['title'] );
		$this->assertSame( 0, $node['start_offset'] );
		$this->assertSame( 30, $node['duration'] );
		$this->assertSame( array( 'target_market' => 'EMEA' ), $node['fields'] );
		$this->assertCount( 2, $node['children'] );
		$this->assertSame( 4, $node['children'][0]['start_offset'] );

		$task = $node['tasks'][0];
		$this->assertSame( 'Press release', $task['title'] );
		$this->assertSame( 2, $task['planned_offset'] );
		$this->assertSame( 3, $task['due_offset'] );
		$this->assertSame( array( 'SMB' ), array_map( 'strtoupper', $task['labels']['audience'] ) );
		$this->assertSame( array( 'target_market' => 'APAC' ), $task['fields'] );
		$this->assertSame( 'Explain the launch', $task['brief']['sections']['objective'] );
		$this->assertIsInt( $task['workflow_id'] );
		$this->assertNull( $task['assignee_id'], 'Assignees are left out by default.' );

		$json = (string) wp_json_encode( $data['payload'] );
		$this->assertStringNotContainsString( 'Secret draft words', $json );
		$this->assertStringNotContainsString( '2026-10', $json, 'No dates, only offsets.' );

		$this->assertContains( 'template.created', $this->actions( (int) $data['id'] ) );
	}

	/**
	 * Start from "Product launch" on 1 Feb: the tree and tasks are created with dates moved to
	 * the new start, `template_id` set on campaigns and tasks, `template.applied` logged.
	 *
	 * @covers TC-PLAN-029b
	 */
	public function test_new_campaign_from_template_offsets_dates(): void {
		$template = $this->save_template( $this->launch_campaign() );

		$response = $this->call(
			'POST',
			'/campaigns',
			array(
				'template_id' => $template,
				'start_date'  => '2027-02-01',
				'title'       => 'Spring launch',
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();

		$this->assertSame( 'Spring launch', $data['title'] );
		$this->assertSame( '2027-02-01', $data['start_date'] );
		$this->assertSame( '2027-03-03', $data['end_date'] );
		$this->assertSame( $template, $data['template_id'] );
		$this->assertSame( 3, $data['template']['campaigns'] );
		$this->assertSame( 3, $data['template']['tasks'] );
		$this->assertSame( 0, $data['template']['skipped'] );

		$campaigns = $this->container()->get( CampaignRepository::class );
		$campaigns->forget();
		$children = array_values( array_filter( $campaigns->all_live(), static fn( $c ): bool => $c->parent_id === (int) $data['id'] ) );
		$this->assertCount( 2, $children );
		$first = 'Pre-launch' === $children[0]->title ? $children[0] : $children[1];
		$this->assertSame( '2027-02-05', $first->start_date );
		$this->assertSame( '2027-02-10', $first->end_date );
		$this->assertSame( $template, $first->template_id );

		$tasks = $this->container()->get( TaskRepository::class );
		$tasks->forget();
		$made = array();
		foreach ( $campaigns->task_ids( array_merge( array( (int) $data['id'] ), array_map( static fn( $c ): int => $c->id, $children ) ) ) as $id ) {
			$made[] = $tasks->get( $id );
		}
		$this->assertCount( 3, $made );
		$press = null;
		foreach ( $made as $task ) {
			$this->assertSame( $template, $task->template_id );
			$this->assertSame( 'template', $task->origin );
			if ( 'Press release' === $task->title ) {
				$press = $task;
			}
		}
		$this->assertNotNull( $press );
		$this->assertSame( '2027-02-03', substr( (string) $press->planned_at, 0, 10 ) );
		$this->assertSame( '2027-02-04', substr( (string) $press->due_at, 0, 10 ) );
		$this->assertSame( (int) $data['id'], $press->campaign_id );
		$this->assertNull( $press->assignee_id );
		$this->assertSame( 'APAC', $this->container()->get( FieldValues::class )->values_for( 'task', $press->id, 'post', $press->post_id )['target_market'] );
		$this->assertNotNull( $this->container()->get( BriefService::class )->find_for_task( $press->id ) );

		$this->assertContains( 'template.applied', $this->actions( $template ) );
	}

	/**
	 * A task template through `POST /tasks`: title placeholders, dates from `start_date`, the
	 * template's labels and fields; request fields win.
	 *
	 * @covers TC-PLAN-008k
	 */
	public function test_new_task_from_task_template(): void {
		$source = $this->make_press_task( null );
		$this->container()->get( TaskRepository::class )->update( $source, array( 'title' => 'Release notes {month} {year}' ) );

		$response = $this->call(
			'POST',
			'/templates',
			array(
				'from_task_id' => $source,
				'name'         => 'Release notes',
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$template = (int) $response->get_data()['id'];

		$response = $this->call(
			'POST',
			'/tasks',
			array(
				'template_id' => $template,
				'start_date'  => '2027-03-10',
				'create_post' => false,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();

		$this->assertSame( 'Release notes March 2027', $data['title'] );
		$this->assertSame( $template, $data['template_id'] );
		$this->assertSame( 'template', $data['origin'] );
		$this->assertStringStartsWith( '2027-03-10', (string) $data['planned_at'] );
		$this->assertStringStartsWith( '2027-03-11', (string) $data['due_at'] );
		$shape = json_decode( (string) wp_json_encode( $data ), true );
		$this->assertSame( array( 'smb' ), $shape['labels']['audience'] );
		$this->assertSame( 'APAC', $shape['fields']['target_market'] );

		$own = $this->call(
			'POST',
			'/tasks',
			array(
				'template_id' => $template,
				'title'       => 'My own title',
				'create_post' => false,
				'fields'      => array( 'target_market' => 'EMEA' ),
			)
		);
		$this->assertSame( 201, $own->get_status(), (string) wp_json_encode( $own->get_data() ) );
		$this->assertSame( 'My own title', $own->get_data()['title'] );
		$this->assertNull( $own->get_data()['planned_at'], 'No start date: no dates.' );
		$this->assertSame( 'EMEA', json_decode( (string) wp_json_encode( $own->get_data() ), true )['fields']['target_market'] );
	}

	/**
	 * Rename, edit, duplicate and delete; records made from the template never change.
	 *
	 * @covers TC-PLAN-029c
	 */
	public function test_manage_templates_leaves_created_records_alone(): void {
		$template = $this->save_template( $this->launch_campaign() );
		$made     = $this->call(
			'POST',
			'/campaigns',
			array(
				'template_id' => $template,
				'start_date'  => '2027-02-01',
			)
		);
		$this->assertSame( 201, $made->get_status() );
		$this->assertSame( 'Q4 Launch', $made->get_data()['title'], 'Title from the template.' );

		$renamed = $this->call( 'PATCH', '/templates/' . $template, array( 'name' => 'Launch v2' ) );
		$this->assertSame( 200, $renamed->get_status(), (string) wp_json_encode( $renamed->get_data() ) );
		$this->assertSame( 'Launch v2', $renamed->get_data()['name'] );
		$this->assertSame( 1, $renamed->get_data()['used'] );

		$payload                      = $renamed->get_data()['payload'];
		$payload['campaign']['title'] = '{month} launch';
		$edited                       = $this->call( 'PATCH', '/templates/' . $template, array( 'payload' => $payload ) );
		$this->assertSame( 200, $edited->get_status(), (string) wp_json_encode( $edited->get_data() ) );
		$this->assertSame( '{month} launch', $edited->get_data()['payload']['campaign']['title'] );
		$this->assertContains( 'template.updated', $this->actions( $template ) );

		$copy = $this->call( 'POST', '/templates/' . $template . '/duplicate' );
		$this->assertSame( 201, $copy->get_status() );
		$this->assertSame( 'Launch v2 (copy)', $copy->get_data()['name'] );

		$taken = $this->call( 'POST', '/templates/' . $template . '/duplicate', array( 'name' => 'launch V2' ) );
		$this->assertSame( 400, $taken->get_status() );
		$this->assertArrayHasKey( 'name', $taken->get_data()['data']['params'] );

		$this->assertSame( 200, $this->call( 'DELETE', '/templates/' . $template )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/templates/' . $template )->get_status() );
		$this->assertContains( 'template.deleted', $this->actions( $template ) );

		$campaigns = $this->container()->get( CampaignRepository::class );
		$campaigns->forget();
		$kept = $campaigns->get( (int) $made->get_data()['id'] );
		$this->assertNotNull( $kept );
		$this->assertSame( 'Q4 Launch', $kept->title );
		$this->assertSame( $template, $kept->template_id );

		$listed = array_column( $this->call( 'GET', '/templates', array( 'type' => 'campaign' ) )->get_data(), 'name' );
		$this->assertSame( array( 'Launch v2 (copy)' ), $listed );
	}

	/**
	 * An Author may not save templates (403, checked before the body), and "Only me" templates
	 * are hidden from everyone else (404).
	 *
	 * @covers TC-PLAN-029d
	 */
	public function test_permissions(): void {
		$mine = $this->call(
			'POST',
			'/templates',
			array(
				'type'       => 'task',
				'name'       => 'Private',
				'visibility' => 'me',
				'payload'    => array( 'task' => array( 'title' => 'Draft' ) ),
			)
		);
		$this->assertSame( 201, $mine->get_status(), (string) wp_json_encode( $mine->get_data() ) );
		$id = (int) $mine->get_data()['id'];

		$this->sign_in( 'author' );
		$refused = $this->call( 'POST', '/templates', array( 'name' => array( 'not a string' ) ) );
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'rest_forbidden', $refused->get_data()['code'] );
		$this->assertSame( 403, $this->call( 'DELETE', '/templates/' . $id )->get_status() );

		$this->sign_in( 'editor' );
		$this->assertSame( 404, $this->call( 'GET', '/templates/' . $id )->get_status() );
		$this->assertNotContains( $id, array_column( $this->call( 'GET', '/templates' )->get_data(), 'id' ) );
		$used = $this->call(
			'POST',
			'/tasks',
			array(
				'template_id' => $id,
				'create_post' => false,
			)
		);
		$this->assertSame( 400, $used->get_status() );
		$this->assertArrayHasKey( 'template_id', $used->get_data()['data']['params'] );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '/templates' )->get_status() );
	}

	/**
	 * Settings › Templates "Delete · Undo" (SCR-PLAN-14, M1-T110): the deleted template comes
	 * back with its uses; only people who may write templates can restore, only deleted ones,
	 * and not when its name was taken meanwhile.
	 *
	 * @covers TC-PLAN-029c
	 */
	public function test_undo_delete_restores_the_template(): void {
		$template = $this->save_template( $this->launch_campaign() );
		$this->assertSame( 201, $this->call( 'POST', '/campaigns', array( 'template_id' => $template ) )->get_status() );

		$this->assertSame( 404, $this->call( 'POST', '/templates/' . $template . '/restore' )->get_status(), 'Not deleted: nothing to restore.' );
		$this->assertSame( 200, $this->call( 'DELETE', '/templates/' . $template )->get_status() );

		$this->sign_in( 'author' );
		$refused = $this->call( 'POST', '/templates/' . $template . '/restore' );
		$this->assertSame( 403, $refused->get_status() );
		wp_set_current_user( $this->admin );

		$back = $this->call( 'POST', '/templates/' . $template . '/restore' );
		$this->assertSame( 200, $back->get_status(), (string) wp_json_encode( $back->get_data() ) );
		$this->assertSame( $template, $back->get_data()['id'] );
		$this->assertSame( 1, $back->get_data()['used'] );
		$this->assertSame( 200, $this->call( 'GET', '/templates/' . $template )->get_status() );
		$this->assertContains( 'template.restored', $this->actions( $template ) );

		$this->assertSame( 200, $this->call( 'DELETE', '/templates/' . $template )->get_status() );
		$name  = $back->get_data()['name'];
		$other = $this->call(
			'POST',
			'/templates',
			array(
				'type'    => 'campaign',
				'name'    => $name,
				'payload' => array( 'campaign' => array( 'title' => 'Other' ) ),
			)
		);
		$this->assertSame( 201, $other->get_status(), (string) wp_json_encode( $other->get_data() ) );
		$taken = $this->call( 'POST', '/templates/' . $template . '/restore' );
		$this->assertSame( 409, $taken->get_status() );
		$this->assertSame( 'eorb_template_name_taken', $taken->get_data()['code'] );

		$this->assertSame( 404, $this->call( 'POST', '/templates/999999/restore' )->get_status() );
	}

	/**
	 * The templates bundle loads after "+ New" for people who can use templates, with what they
	 * may do (M1-T110).
	 *
	 * @covers TC-PLAN-029
	 */
	public function test_bundle_data_follows_capabilities(): void {
		$can = TemplatesAssets::can();
		$this->assertTrue( $can['manage_campaigns'] );
		$this->assertTrue( $can['create_tasks'] );
		$this->assertTrue( $can['manage_settings'] );
		$this->assertFalse( TemplatesAssets::applies( $can ), 'Not without + New on the page.' );

		$data = TemplatesAssets::data( $can );
		$this->assertStringContainsString( 'page=eorb-settings', $data['settingsUrl'] );
		$this->assertStringContainsString( 'tab=templates', $data['settingsUrl'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', $data['today'] );

		$this->sign_in( 'author' );
		$author = TemplatesAssets::can();
		$this->assertFalse( $author['manage_campaigns'] );
		$this->assertFalse( $author['manage_settings'] );
	}

	/**
	 * Campaign "Q4 Launch" (1–31 Oct) with sub-campaigns "Pre-launch" (5–10 Oct) and "Follow-up"
	 * (no dates) and three tasks; the root's task has a brief, labels, a field, an assignee and
	 * writing.
	 */
	private function launch_campaign(): int {
		$root = $this->make_campaign(
			array(
				'title'      => 'Q4 Launch',
				'start_date' => '2026-10-01',
				'end_date'   => '2026-10-31',
				'fields'     => array( 'target_market' => 'EMEA' ),
			)
		);
		$pre  = $this->make_campaign(
			array(
				'title'      => 'Pre-launch',
				'parent_id'  => $root,
				'start_date' => '2026-10-05',
				'end_date'   => '2026-10-10',
			)
		);
		$this->make_campaign(
			array(
				'title'      => 'Follow-up',
				'parent_id'  => $root,
				'start_date' => null,
				'end_date'   => null,
			)
		);

		$this->make_press_task( $root );
		$this->make_task(
			array(
				'campaign_id' => $pre,
				'title'       => 'Teaser',
				'planned_at'  => '2026-10-06 09:00:00',
			)
		);
		$this->make_task(
			array(
				'campaign_id' => $pre,
				'title'       => 'Landing page',
			)
		);

		return $root;
	}

	/**
	 * "Press release" (3 Oct, due 4 Oct) with a post, writing, brief, label, field and assignee.
	 *
	 * @param int|null $campaign_id Primary campaign.
	 */
	private function make_press_task( ?int $campaign_id ): int {
		$task = $this->container()->get( TaskService::class )->create(
			array(
				'title'       => 'Press release',
				'planned_at'  => '2026-10-03T09:00:00+00:00',
				'due_at'      => '2026-10-04T17:00:00+00:00',
				'assignee_id' => $this->admin,
			)
		);
		if ( null !== $campaign_id ) {
			$this->container()->get( TaskRepository::class )->update( $task->id, array( 'campaign_id' => $campaign_id ) );
		}
		if ( null !== $task->post_id ) {
			wp_update_post(
				array(
					'ID'           => $task->post_id,
					'post_content' => 'Secret draft words',
				)
			);
		}

		$this->assertSame(
			200,
			$this->call(
				'PATCH',
				'/tasks/' . $task->id,
				array(
					'labels' => array( 'audience' => array( 'smb' ) ),
					'fields' => array( 'target_market' => 'APAC' ),
				)
			)->get_status()
		);
		$this->container()->get( TaskRepository::class )->forget();
		$task = $this->container()->get( TaskRepository::class )->get( $task->id );
		$this->assertNotNull( $task );
		$this->container()->get( BriefService::class )->save( $task, array( 'sections' => array( 'objective' => 'Explain the launch' ) ), $this->admin );

		return $task->id;
	}

	/**
	 * Save a campaign as "Product launch" and return the template ID.
	 *
	 * @param int $campaign_id Campaign.
	 */
	private function save_template( int $campaign_id ): int {
		$response = $this->call(
			'POST',
			'/templates',
			array(
				'from_campaign_id' => $campaign_id,
				'name'             => 'Product launch',
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (int) $response->get_data()['id'];
	}

	/**
	 * Activity actions logged on a template.
	 *
	 * @param int $template_id Template.
	 * @return list<string>
	 */
	private function actions( int $template_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test read.
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT action FROM {$wpdb->prefix}eorb_activity WHERE object_type = 'template' AND object_id = %d", $template_id ) ) );
	}
}
