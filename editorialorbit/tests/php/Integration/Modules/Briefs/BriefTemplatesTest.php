<?php
/**
 * Brief templates: `GET|PUT /brief-templates` and briefs that follow them (M1-T48).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Briefs;

use EditorialOrbit\Modules\Briefs\BriefsServiceProvider;
use EditorialOrbit\Modules\Briefs\BriefTemplates;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Plan\PlanTestCase;
use EditorialOrbit\Tests\Support\ReviewSteps;
use WP_REST_Response;

/**
 * Integration tests for brief templates.
 */
final class BriefTemplatesTest extends PlanTestCase {

	public function set_up(): void {
		parent::set_up();

		$container = Plugin::instance()->container();
		$briefs    = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof BriefsServiceProvider ) {
				$briefs = $provider;
			}
		}
		if ( null === $briefs ) {
			Plugin::instance()->add_provider( new BriefsServiceProvider() );
		} else {
			$briefs->register( $container );
			$briefs->boot();
		}
		delete_option( BriefTemplates::OPTION );
		update_option( 'eorb_settings_workflows', array( 'gated_post_types' => array( 'post', 'page' ) ) );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		delete_option( BriefTemplates::OPTION );
		ReviewSteps::reset_to( 'post' );
		parent::tear_down();
	}

	/**
	 * `PUT /brief-templates`.
	 *
	 * @param mixed $templates Body `templates`.
	 */
	private function put_templates( $templates ): WP_REST_Response {
		return $this->call( 'PUT', '/brief-templates', array( 'templates' => $templates ) );
	}

	/**
	 * The current list as sent back to the server.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function current(): array {
		$data = $this->call( 'GET', '/brief-templates' )->get_data();
		$this->assertIsArray( $data );

		return array_values( $data );
	}

	/**
	 * "Landing page brief" for Pages: two sections hidden, Audience required, Key messages
	 * moved above Audience, one custom section.
	 *
	 * @return array<string, mixed>
	 */
	private function landing_page(): array {
		$standard = $this->current()[0];
		$sections = array();
		foreach ( $standard['sections'] as $section ) {
			$key = $section['key'];
			if ( in_array( $key, array( 'secondary_keywords', 'notes' ), true ) ) {
				$section['enabled'] = false;
			}
			if ( 'audience' === $key ) {
				$section['required'] = true;
			}
			$sections[] = $section;
		}
		// Move up: Key messages above Audience.
		list( $sections[1], $sections[2] ) = array( $sections[2], $sections[1] );
		$sections[]                        = array(
			'label'    => 'Legal notes',
			'help'     => 'Claims legal must check.',
			'required' => true,
		);

		return array(
			'name'       => 'Landing page brief',
			'post_types' => array( 'page' ),
			'sections'   => $sections,
		);
	}

	/**
	 * Save a template and read it back; a page task's brief follows it.
	 *
	 * @covers TC-BRF-003
	 * @covers TC-BRF-003b
	 */
	public function test_save_template_and_brief_follows_it(): void {
		$this->sign_in( 'administrator' );

		$response = $this->put_templates( array( $this->current()[0], $this->landing_page() ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$saved = $response->get_data()[1];
		$this->assertSame( 'landing_page_brief', $saved['key'] );
		$this->assertSame( array( 'page' ), $saved['post_types'] );
		$enabled = array_values( array_filter( $saved['sections'], static fn( array $s ): bool => $s['enabled'] ) );
		$this->assertCount( 9, $enabled ); // 8 standard + 1 custom.
		$this->assertSame( array( 'objective', 'key_messages', 'audience' ), array_slice( array_column( $saved['sections'], 'key' ), 0, 3 ) );
		$custom = end( $saved['sections'] );
		$this->assertSame( 'custom_legal_notes', $custom['key'] );
		$this->assertTrue( $custom['custom'] );
		$this->assertTrue( $custom['required'] );
		$this->assertSame( 'Claims legal must check.', $custom['help'] );

		$this->assertGreaterThan( 0, did_action( 'eorb_settings_saved' ) );

		// A page task's new brief follows it (the 404 carries it, R189).
		$page = $this->make_task(
			array(
				'post_type'   => 'page',
				'create_post' => false,
			)
		);
		$none = $this->call( 'GET', '/tasks/' . $page . '/brief' )->get_data();
		$this->assertSame( 'landing_page_brief', $none['data']['template']['key'] );
		$keys = array_column( $none['data']['template']['sections'], 'key' );
		$this->assertNotContains( 'notes', $keys );
		$this->assertSame( 'key_messages', $keys[1] );
		$this->assertContains( 'custom_legal_notes', $keys );

		$created = $this->call(
			'PUT',
			'/tasks/' . $page . '/brief',
			array(
				'sections' => array(
					'objective'          => 'Sell the plan',
					'custom_legal_notes' => 'No "best" claims',
				),
			)
		);
		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$this->assertSame( 'landing_page_brief', $created->get_data()['template']['key'] );
		$this->assertSame( 'No "best" claims', ( (array) $created->get_data()['sections'] )['custom_legal_notes'] );

		// A post task still gets the Standard brief.
		$post = $this->make_task( array( 'create_post' => false ) );
		$this->assertSame( 'standard', $this->call( 'GET', '/tasks/' . $post . '/brief' )->get_data()['data']['template']['key'] );
	}

	/**
	 * Objective always shows and is required, even when sent hidden.
	 *
	 * @covers TC-BRF-003
	 */
	public function test_objective_stays_required(): void {
		$this->sign_in( 'administrator' );
		$standard = $this->current()[0];
		foreach ( $standard['sections'] as $index => $section ) {
			if ( 'objective' === $section['key'] ) {
				$standard['sections'][ $index ]['enabled']  = false;
				$standard['sections'][ $index ]['required'] = false;
			}
		}

		$saved = $this->put_templates( array( $standard ) )->get_data()[0];
		$this->assertTrue( $saved['sections'][0]['enabled'] );
		$this->assertTrue( $saved['sections'][0]['required'] );
	}

	/**
	 * The built-in template can't be deleted.
	 *
	 * @covers TC-BRF-003e
	 */
	public function test_standard_cannot_be_deleted(): void {
		$this->sign_in( 'administrator' );

		$response = $this->put_templates( array( $this->landing_page() ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'templates', $response->get_data()['data']['params'] );
		$this->assertFalse( get_option( BriefTemplates::OPTION ) );
	}

	/**
	 * Without `eorb_manage_workflows`: 403, before the body is checked; signed out: 401.
	 *
	 * @covers TC-BRF-003f
	 */
	public function test_needs_manage_workflows(): void {
		$maya = $this->sign_in( 'editor' );
		get_userdata( $maya )->remove_cap( 'eorb_manage_workflows' );
		$this->assertFalse( current_user_can( 'eorb_manage_workflows' ) );

		$this->assertSame( 200, $this->call( 'GET', '/brief-templates' )->get_status() );
		$this->assertSame( 403, $this->put_templates( 'not a list' )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->put_templates( 'not a list' )->get_status() );
		$this->assertSame( 401, $this->call( 'GET', '/brief-templates' )->get_status() );
	}

	/**
	 * A custom section needs a label; a post type follows one template only.
	 *
	 * @covers TC-BRF-003g
	 */
	public function test_validation(): void {
		$this->sign_in( 'administrator' );
		$standard = $this->current()[0];

		$landing               = $this->landing_page();
		$landing['sections'][] = array(
			'label' => '  ',
			'help'  => 'Empty label',
		);
		$response              = $this->put_templates( array( $standard, $landing ) );
		$this->assertSame( 400, $response->get_status() );
		$params = $response->get_data()['data']['params'];
		$this->assertArrayHasKey( 'templates.1.sections.' . ( count( $landing['sections'] ) - 1 ) . '.label', $params );

		$twin         = $this->landing_page();
		$twin['name'] = 'Another page brief';
		$response     = $this->put_templates( array( $standard, $this->landing_page(), $twin ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'templates.2.post_types', $response->get_data()['data']['params'] );

		$nameless         = $this->landing_page();
		$nameless['name'] = '';
		$response         = $this->put_templates( array( $standard, $nameless ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'templates.1.name', $response->get_data()['data']['params'] );

		$this->assertFalse( get_option( BriefTemplates::OPTION ) );
	}

	/**
	 * Hiding Reference links leaves stored links in the brief.
	 *
	 * @covers TC-BRF-003d
	 */
	public function test_hidden_links_are_kept(): void {
		$this->sign_in( 'administrator' );
		$task = $this->make_task( array( 'create_post' => false ) );
		$this->call(
			'PUT',
			'/tasks/' . $task . '/brief',
			array(
				'sections' => array( 'objective' => 'Why' ),
				'links'    => array(
					array(
						'url'   => 'https://example.com/a',
						'label' => 'A',
					),
				),
			)
		);

		$standard = $this->current()[0];
		foreach ( $standard['sections'] as $index => $section ) {
			if ( 'links' === $section['key'] ) {
				$standard['sections'][ $index ]['enabled'] = false;
			}
		}
		$this->assertSame( 200, $this->put_templates( array( $standard ) )->get_status() );

		$brief = $this->call( 'GET', '/tasks/' . $task . '/brief' )->get_data();
		$this->assertNotContains( 'links', array_column( $brief['template']['sections'], 'key' ) );
		$this->assertCount( 1, $brief['links'] );
	}
}
