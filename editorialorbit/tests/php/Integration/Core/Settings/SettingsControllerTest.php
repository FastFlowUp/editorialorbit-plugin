<?php
/**
 * `GET|PUT /settings/{tab}` against real WordPress (inside wp-env).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Settings;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Settings\Rest\SettingsController;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Settings\SettingsServiceProvider;
use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * EO-SET-001 and EO-SET-004 through the REST route.
 */
final class SettingsControllerTest extends RestTestCase {

	/**
	 * `eorb_settings_saved` calls, as [tab, changed keys, user].
	 *
	 * @var array<int, array{0: string, 1: array<int, string>, 2: int}>
	 */
	private array $saved = array();

	/**
	 * Activity entries written, by action.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $logged = array();

	public function set_up(): void {
		parent::set_up();

		// Fresh Settings services: no instance built by an earlier test is reused.
		( new SettingsServiceProvider() )->register( Plugin::instance()->container() );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();

		delete_option( 'eorb_settings_general' );

		$this->saved  = array();
		$this->logged = array();
		add_action(
			'eorb_settings_saved',
			function ( string $tab, array $changed, int $user_id ): void {
				$this->saved[] = array( $tab, $changed, $user_id );
			},
			10,
			3
		);
		add_action(
			'eorb_activity_logged',
			function ( int $id, array $entry ): void {
				$this->logged[] = $entry;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		( new SettingsServiceProvider() )->register( Plugin::instance()->container() );
		parent::tear_down();
	}

	/**
	 * Sign in as an administrator.
	 */
	private function as_admin(): int {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );

		return $user;
	}

	/**
	 * Every General field with its default; nothing locked, no secrets.
	 *
	 * @covers TC-SET-004
	 */
	public function test_general_reads_defaults(): void {
		$this->as_admin();

		$response = $this->call( 'GET', '/settings/general' );
		$this->assertSame( 200, $response->get_status() );

		$data   = $response->get_data();
		$values = (array) $data['values'];

		$this->assertSame( get_bloginfo( 'name' ), $values['email_sender_name'] );
		$this->assertSame( '', $values['email_reply_to'] );
		$this->assertSame( 5, $values['email_grouping_minutes'] );
		$this->assertFalse( $values['delete_data_on_uninstall'] );
		$this->assertFalse( $values['require_campaign'] );
		$this->assertSame( array(), $values['canonical_allowed_params'] );
		$this->assertFalse( $values['color_scheme_default'] );
		$this->assertSame( 10, $values['editor_version_interval_minutes'] );

		$notifications = $values['notifications'];
		$this->assertCount( 25, $notifications ); // 25 core events in 24 rows (`sent_back` shares the `changes_requested` row, R94) + `posts_losing_traffic` from the Reports module (R487).
		$this->assertArrayNotHasKey( 'sent_back', $notifications );
		$this->assertSame(
			array(
				'in_app' => true,
				'email'  => true,
			),
			$notifications['assigned']
		);
		$this->assertFalse( $notifications['reassigned_away']['email'] );
		$this->assertSame(
			array(
				'in_app' => true,
				'email'  => true,
			),
			$notifications['agent_disconnected']
		);
		$this->assertArrayNotHasKey( 'intake_received', $notifications );
		$this->assertArrayNotHasKey( 'publishing_paused', $notifications );

		$this->assertSame( array(), (array) $data['locked'] );
		$this->assertSame( array(), (array) $data['secrets'] );
	}

	/**
	 * A save stores the values, merges a partial notifications object, fires the hook and logs
	 * `settings.saved` with the changed keys only.
	 *
	 * @covers TC-SET-001d
	 * @covers TC-CORE-007
	 */
	public function test_save_stores_and_logs_changed_keys(): void {
		$user = $this->as_admin();

		$response = $this->call(
			'PUT',
			'/settings/general',
			array(
				'values' => array(
					'email_sender_name'      => 'Lumen Editorial',
					'email_reply_to'         => 'editors@lumen.test',
					'email_grouping_minutes' => 5,
					'notifications'          => array( 'approved' => array( 'email' => false ) ),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$values = (array) $response->get_data()['values'];
		$this->assertSame( 'Lumen Editorial', $values['email_sender_name'] );
		$this->assertFalse( $values['notifications']['approved']['email'] );
		$this->assertTrue( $values['notifications']['approved']['in_app'] );

		$stored = get_option( 'eorb_settings_general' );
		$this->assertSame( 'editors@lumen.test', $stored['email_reply_to'] );
		$this->assertArrayNotHasKey( 'email_grouping_minutes', $stored, 'unchanged keys are not written' );

		$changed = array( 'email_sender_name', 'email_reply_to', 'notifications' );
		$this->assertSame( array( array( 'general', $changed, $user ) ), $this->saved );

		$entries = array_values( array_filter( $this->logged, static fn( array $e ): bool => 'settings.saved' === $e['action'] ) );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'general', $entries[0]['meta']['tab'] );
		$this->assertSame( $changed, $entries[0]['meta']['changed_keys'] );
		$this->assertStringNotContainsString( 'Lumen', (string) wp_json_encode( $entries[0] ) );
	}

	/**
	 * Invalid values: 400 with an inline error per key, nothing stored.
	 *
	 * @covers TC-SET-001g
	 */
	public function test_invalid_values_store_nothing(): void {
		$this->as_admin();
		update_option( 'eorb_settings_general', array( 'email_sender_name' => 'Before' ) );

		$response = $this->call(
			'PUT',
			'/settings/general',
			array(
				'values' => array(
					'email_reply_to'         => 'not-an-email',
					'email_sender_name'      => str_repeat( 'a', 101 ),
					'email_grouping_minutes' => 61,
				),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'rest_invalid_param', $data['code'] );
		$this->assertEqualsCanonicalizing( array( 'email_reply_to', 'email_sender_name', 'email_grouping_minutes' ), array_keys( $data['data']['params'] ) );
		$this->assertSame( array( 'email_sender_name' => 'Before' ), get_option( 'eorb_settings_general' ) );
		$this->assertSame( array(), $this->saved );
	}

	/**
	 * `canonical_allowed_params`: pattern and length checked.
	 *
	 * @covers TC-SET-001g
	 */
	public function test_canonical_params_validated(): void {
		$this->as_admin();

		$bad = $this->call( 'PUT', '/settings/general', array( 'values' => array( 'canonical_allowed_params' => array( 'utm_source', 'Bad Param' ) ) ) );
		$this->assertSame( 400, $bad->get_status() );

		$good = $this->call( 'PUT', '/settings/general', array( 'values' => array( 'canonical_allowed_params' => array( 'page', 'lang', 'page' ) ) ) );
		$this->assertSame( 200, $good->get_status() );
		$this->assertSame( array( 'page', 'lang' ), get_option( 'eorb_settings_general' )['canonical_allowed_params'] );
	}

	/**
	 * Email for `gate_overridden` can't be turned off.
	 *
	 * @covers TC-SET-004f
	 */
	public function test_gate_overridden_email_stays_on(): void {
		$this->as_admin();

		$response = $this->call( 'PUT', '/settings/general', array( 'values' => array( 'notifications' => array( 'gate_overridden' => array( 'email' => false ) ) ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertArrayHasKey( 'notifications', $response->get_data()['data']['params'] );
		$this->assertFalse( get_option( 'eorb_settings_general' ) );
	}

	/**
	 * Admin alerts and parked events aren't toggleable.
	 *
	 * @covers TC-SET-004g
	 */
	public function test_admin_alerts_are_not_toggleable(): void {
		$this->as_admin();

		foreach ( array( 'publishing_paused', 'intake_received' ) as $key ) {
			$response = $this->call( 'PUT', '/settings/general', array( 'values' => array( 'notifications' => array( $key => array( 'email' => false ) ) ) ) );
			$this->assertSame( 400, $response->get_status(), $key );
		}
		$this->assertFalse( get_option( 'eorb_settings_general' ) );
	}

	/**
	 * Unknown keys and a missing `values` object are refused.
	 */
	public function test_unknown_key_and_missing_values_refused(): void {
		$this->as_admin();

		$this->assertSame( 400, $this->call( 'PUT', '/settings/general', array( 'values' => array( 'nope' => 1 ) ) )->get_status() );
		$this->assertSame( 400, $this->call( 'PUT', '/settings/general', array() )->get_status() );
	}

	/**
	 * Saving General touches no other tab's option (SET rule 4).
	 *
	 * @covers TC-SET-001j
	 */
	public function test_save_touches_only_its_own_option(): void {
		global $wpdb;
		$this->as_admin();
		update_option( 'eorb_settings_workflows', array( 'editor_poll_seconds' => 45 ) );

		$read   = static function () use ( $wpdb ): array {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test reads every settings option to diff them.
			return $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'eorb\\_settings\\_%' AND option_name <> 'eorb_settings_general'", ARRAY_A );
		};
		$before = $read();

		$this->assertSame( 200, $this->call( 'PUT', '/settings/general', array( 'values' => array( 'email_grouping_minutes' => 15 ) ) )->get_status() );

		$this->assertSame( $before, $read() );
		$this->assertSame( 15, get_option( 'eorb_settings_general' )['email_grouping_minutes'] );
	}

	/**
	 * Signed out gets 401 and stores nothing; an editor gets 403.
	 *
	 * @covers TC-SET-001k
	 * @covers SEC-02
	 */
	public function test_signed_out_and_editor_refused(): void {
		$put = $this->call( 'PUT', '/settings/general', array( 'values' => array( 'email_grouping_minutes' => 15 ) ) );
		$this->assertSame( 401, $put->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$get = $this->call( 'GET', '/settings/general' );
		$this->assertSame( 403, $get->get_status() );
		$this->assertSame( 'rest_forbidden', $get->get_data()['code'] );

		$this->assertFalse( get_option( 'eorb_settings_general' ) );
	}

	/**
	 * A tab that isn't registered (or whose module is off) answers 404 `eorb_tab_hidden`.
	 */
	public function test_unknown_tab_is_hidden(): void {
		$this->as_admin();

		$response = $this->call( 'GET', '/settings/storage' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'eorb_tab_hidden', $response->get_data()['code'] );
	}

	/**
	 * An editor with `eorb_manage_settings` but not `eorb_manage_integrations` or
	 * `eorb_manage_workflows`: integration and workflow tabs are hidden and their routes refuse.
	 *
	 * @covers TC-SET-001c
	 */
	public function test_tabs_follow_capabilities(): void {
		$role = get_role( 'editor' );
		$role->add_cap( 'eorb_manage_settings' );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );

		// An `ai` tab registered the way Pro will register it.
		$registry = Plugin::instance()->container()->get( SettingsRegistry::class );
		$registry->add_schema(
			new class() implements TabSchema {
				public function key(): string {
					return 'ai';
				}
				public function capability(): string {
					return 'eorb_manage_integrations';
				}
				public function module(): ?string {
					return null;
				}
				public function fields(): array {
					return array();
				}
			}
		);

		$response = $this->call( 'GET', '/settings/ai' );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );

		$all_on  = new SettingsRegistry( static fn(): bool => true );
		$visible = array_keys( $all_on->visible_tabs( $editor ) );
		foreach ( array( 'storage', 'ai', 'analytics', 'agents', 'sites', 'steps', 'sign-in', 'sso' ) as $hidden ) {
			$this->assertNotContains( $hidden, $visible, $hidden );
		}
		foreach ( array( 'general', 'fields', 'users', 'modules', 'activity' ) as $shown ) {
			$this->assertContains( $shown, $visible, $shown );
		}

		$role->remove_cap( 'eorb_manage_settings' );
	}

	/**
	 * Saving a write-only key logs `settings.saved` with the key's name and no part of the value:
	 * not in the Activity log row, the hook, the stored option or the response (security.md §2).
	 *
	 * @covers TC-CORE-007e
	 */
	public function test_secrets_never_reach_the_activity_log(): void {
		global $wpdb;

		$user      = $this->as_admin();
		$container = Plugin::instance()->container();
		$registry  = $container->get( SettingsRegistry::class );
		$registry->add_schema(
			new class() implements TabSchema {
				public function key(): string {
					return 'ai';
				}
				public function capability(): string {
					return 'eorb_manage_integrations';
				}
				public function module(): ?string {
					return null;
				}
				public function fields(): array {
					return array(
						'api_key' => array(
							'type' => 'secret',
							'min'  => 20,
							'max'  => 200,
						),
						'model'   => array(
							'type'    => 'string',
							'default' => 'small',
						),
					);
				}
			}
		);

		// A fixed encryption key, so the test doesn't depend on the test site's salts.
		$key        = base64_encode( str_repeat( 'k', 32 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the documented constant format.
		$repository = new SettingsRepository(
			$registry,
			$container->has( ActivityLogger::class ) ? $container->get( ActivityLogger::class ) : null,
			static fn( string $name ) => 'EORB_ENCRYPTION_KEY' === $name ? $key : ( defined( $name ) ? constant( $name ) : null )
		);
		$container->instance( SettingsRepository::class, $repository );
		$container->instance( SettingsController::class, new SettingsController( $registry, $repository ) );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, rebuilt with the swapped controller.
		rest_get_server();

		$secret   = 'sk-live-T13-9f8e7d6c5b4a3210';
		$started  = (int) $wpdb->get_var( "SELECT COALESCE( MAX( id ), 0 ) FROM {$wpdb->prefix}eorb_activity" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads the log under test.
		$response = $this->call(
			'PUT',
			'/settings/ai',
			array(
				'values' => array(
					'api_key' => $secret,
					'model'   => 'large',
				),
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'api_key', (array) $data['values'] );
		$this->assertTrue( $data['secrets']['api_key']['set'] );

		$fragments = array( $secret, substr( $secret, 0, 12 ), 'T13-9f8e7d', '5b4a3210' );

		// The hook and the logged entry name the key and nothing more.
		$this->assertSame( array( array( 'ai', array( 'model', 'api_key' ), $user ) ), $this->saved );
		$entries = array_values( array_filter( $this->logged, static fn( array $e ): bool => 'settings.saved' === $e['action'] ) );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'ai', $entries[0]['meta']['tab'] );
		$this->assertContains( 'api_key', $entries[0]['meta']['changed_keys'] );

		// The row in `eorb_activity`, every column.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}eorb_activity WHERE id > %d", $started ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads the log under test.
		$this->assertNotEmpty( $rows );
		$saved_rows = array_values( array_filter( $rows, static fn( array $row ): bool => 'settings.saved' === $row['action'] ) );
		$this->assertCount( 1, $saved_rows );
		$this->assertStringContainsString( 'api_key', (string) wp_json_encode( $saved_rows[0] ) );

		$stored = get_option( 'eorb_settings_ai' );
		foreach ( $fragments as $fragment ) {
			$this->assertStringNotContainsString( $fragment, (string) wp_json_encode( $rows ), 'activity row' );
			$this->assertStringNotContainsString( $fragment, (string) wp_json_encode( $entries ), 'logged entry' );
			$this->assertStringNotContainsString( $fragment, (string) wp_json_encode( $data ), 'response' );
			$this->assertStringNotContainsString( $fragment, (string) wp_json_encode( $stored ), 'stored option is encrypted' );
		}
		$this->assertSame( $secret, $repository->secret( 'ai', 'api_key' ) );

		delete_option( 'eorb_settings_ai' );
	}
}
