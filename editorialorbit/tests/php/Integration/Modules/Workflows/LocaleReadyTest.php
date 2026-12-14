<?php
/**
 * Locale-ready tasks and content (M1-T113, R54d, EO-CORE-015).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Workflows;

use EditorialOrbit\Core\Locale\LocaleDefaults;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Workflows\Editor\ContentService;
use EditorialOrbit\Plugin;

/**
 * Every new task gets the site's locale unless it brings one; its content copies it. Clients
 * may send `locale` and `translation_group`, which are validated. Data only (R54d).
 */
final class LocaleReadyTest extends WorkflowsTestCase {

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global: routes again, on the services registered above.
		rest_get_server();

		add_filter( 'locale', array( $this, 'site_locale' ) );
	}

	public function tear_down(): void {
		remove_filter( 'locale', array( $this, 'site_locale' ) );
		parent::tear_down();
	}

	/**
	 * The site's locale in these tests.
	 */
	public function site_locale(): string {
		return 'de_DE';
	}

	/**
	 * UI, REST, the editor and a raw insert (the path templates and imports take) without a
	 * locale: the task and its content get `de_DE`, no group.
	 *
	 * @covers TC-CORE-015b
	 */
	public function test_new_tasks_default_to_the_site_locale_and_content_copies_it(): void {
		$this->sign_in( 'editor' );

		$ids = array();

		// UI (service create, as the Plan's quick add does).
		$ids['ui'] = $this->make_task( array( 'title' => 'From the Plan' ) );

		// REST.
		$response = $this->call( 'POST', '/tasks', array( 'title' => 'From REST' ) );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'de_DE', $response->get_data()['locale'] );
		$this->assertNull( $response->get_data()['translation_group'] );
		$ids['rest'] = (int) $response->get_data()['id'];

		// Posts › Add New (EO-WF-018).
		$post   = self::factory()->post->create_and_get( array( 'post_status' => 'draft' ) );
		$linked = Plugin::instance()->container()->get( PostLinker::class )->ensure_task( $post );
		$this->assertNotNull( $linked );
		$ids['editor'] = $linked->id;

		// Templates and imports insert through the repository too.
		$ids['import'] = $this->repository()->insert(
			array(
				'post_type' => 'post',
				'title'     => 'From an import bundle',
				'status'    => 'draft',
				'origin'    => 'import',
			)
		);

		$contents = Plugin::instance()->container()->get( ContentService::class );
		foreach ( $ids as $path => $id ) {
			$this->repository()->forget();
			$task = $this->repository()->get( $id );
			$this->assertNotNull( $task );
			$this->assertSame( 'de_DE', $task->locale, $path );
			$this->assertNull( $task->translation_group, $path );
			$this->assertSame( 'de_DE', $contents->for_task( $task )->locale, $path );
		}
	}

	/**
	 * A locale sent on create is kept, and the content copies it.
	 *
	 * @covers TC-CORE-015b
	 */
	public function test_a_locale_sent_on_create_is_kept(): void {
		$this->sign_in( 'editor' );
		$group = $this->make_task();

		$response = $this->call(
			'POST',
			'/tasks',
			array(
				'title'             => 'Preise im vierten Quartal',
				'locale'            => 'fr_FR',
				'translation_group' => $group,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'fr_FR', $response->get_data()['locale'] );
		$this->assertSame( $group, $response->get_data()['translation_group'] );

		$content = Plugin::instance()->container()->get( ContentService::class )->find( (int) $response->get_data()['id'] );
		$this->assertNotNull( $content );
		$this->assertSame( 'fr_FR', $content->locale );
		$this->assertSame( $group, $content->translation_group );

		$bad = $this->call(
			'POST',
			'/tasks',
			array(
				'title'  => 'Bad locale',
				'locale' => 'en-US',
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'eorb_invalid_locale', $bad->get_data()['code'] );
	}

	/**
	 * PATCH validates both fields: WordPress locale codes and a group the user can view.
	 * The TC's `editor1` is an Author here: WordPress Editors hold `eorb_edit_all_tasks` and
	 * see every task, so "private to someone else" needs a narrower role.
	 *
	 * @covers TC-CORE-015c
	 */
	public function test_patch_validates_locale_and_translation_group(): void {
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $other );
		$private = $this->make_task(
			array(
				'title'       => 'Someone else\'s',
				'create_post' => false,
			)
		);

		$this->sign_in( 'author' );
		$visible = $this->make_task( array( 'create_post' => false ) );
		$task    = $this->make_task( array( 'create_post' => false ) );

		foreach ( array( 'fr_FR', 'pt_BR_formal' ) as $locale ) {
			$response = $this->call( 'PATCH', '/tasks/' . $task, array( 'locale' => $locale ) );
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$this->assertSame( $locale, $response->get_data()['locale'] );
		}

		foreach ( array( 'French', 'en-US', '', 'abcd_EF', 'de_DE_' . str_repeat( 'x', 20 ) ) as $locale ) {
			$response = $this->call( 'PATCH', '/tasks/' . $task, array( 'locale' => $locale ) );
			$this->assertSame( 400, $response->get_status(), $locale );
			$this->assertSame( 'eorb_invalid_locale', $response->get_data()['code'], $locale );
		}

		$response = $this->call( 'PATCH', '/tasks/' . $task, array( 'translation_group' => $visible ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $visible, $response->get_data()['translation_group'] );
		$this->assertContains( 'task.updated', $this->actions( $task ) );

		foreach ( array( $private, 99999 ) as $group ) {
			$response = $this->call( 'PATCH', '/tasks/' . $task, array( 'translation_group' => $group ) );
			$this->assertSame( 400, $response->get_status(), (string) $group );
			$this->assertSame( 'eorb_invalid_translation_group', $response->get_data()['code'] );
		}

		$this->repository()->forget();
		$saved = $this->repository()->get( $task );
		$this->assertNotNull( $saved );
		$this->assertSame( 'pt_BR_formal', $saved->locale );
		$this->assertSame( $visible, $saved->translation_group );

		// Null leaves the group.
		$response = $this->call( 'PATCH', '/tasks/' . $task, array( 'translation_group' => null ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $response->get_data()['translation_group'] );
	}

	/**
	 * Archiving the group's first task leaves the group ID on the others.
	 *
	 * @covers TC-CORE-015e
	 */
	public function test_deleting_the_first_task_keeps_the_group(): void {
		$this->sign_in( 'editor' );
		$first  = $this->make_task( array( 'title' => 'English' ) );
		$second = $this->make_task(
			array(
				'title'             => 'Deutsch',
				'translation_group' => $first,
			)
		);
		$third  = $this->make_task(
			array(
				'title'             => 'Français',
				'locale'            => 'fr_FR',
				'translation_group' => $first,
			)
		);

		$this->assertSame( 200, $this->call( 'DELETE', '/tasks/' . $first )->get_status() );

		$this->repository()->forget();
		foreach ( array( $second, $third ) as $id ) {
			$task = $this->repository()->get( $id );
			$this->assertNotNull( $task );
			$this->assertSame( $first, $task->translation_group );
		}

		// The unchanged group still saves with other changes after its first task left.
		$response = $this->call(
			'PATCH',
			'/tasks/' . $second,
			array(
				'title'             => 'Deutsch (neu)',
				'translation_group' => $first,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $first, $response->get_data()['translation_group'] );
	}

	/**
	 * The locale pattern of data-model.md.
	 *
	 * @covers TC-CORE-015c
	 */
	public function test_locale_pattern(): void {
		foreach ( array( 'en_US', 'de_DE', 'pt_BR_formal', 'ast', 'de_CH_informal', 'en' ) as $ok ) {
			$this->assertTrue( LocaleDefaults::is_valid_locale( $ok ), $ok );
		}
		foreach ( array( 'French', 'en-US', 'EN_us', '', 'e', 'en_US_', null, 5 ) as $bad ) {
			$this->assertFalse( LocaleDefaults::is_valid_locale( $bad ), (string) wp_json_encode( $bad ) );
		}
	}
}
