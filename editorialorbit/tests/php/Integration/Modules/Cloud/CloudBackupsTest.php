<?php
/**
 * Backups through EditorialOrbit Cloud on the site (M8-T21, EO-CLD-030).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Cloud;

use EditorialOrbit\Modules\Cloud\Backups\BackupCipher;
use EditorialOrbit\Modules\Cloud\CloudBackups;
use EditorialOrbit\Modules\Cloud\CloudServiceProvider;

/**
 * The mock cloud keeps uploads in memory as R2 would; the site's export, encryption, dry run and
 * restore run for real against the test database.
 */
final class CloudBackupsTest extends CloudTestCase {

	/**
	 * Stored backups: id => [backup, bytes].
	 *
	 * @var array<string, array{0: array<string, mixed>, 1: string}>
	 */
	private array $stored = array();

	/**
	 * Restore reports the cloud got.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $reports = array();

	/**
	 * Open requests the account made.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $requests = array();

	/**
	 * Canary task ids to remove (a restore commits its transaction).
	 *
	 * @var list<int>
	 */
	private array $canaries = array();

	/**
	 * Fail uploads with this status.
	 *
	 * @var int|null
	 */
	private ?int $fail_uploads = null;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->stored                                     = array();
		$this->reports                                    = array();
		$this->requests                                   = array();
		$this->cloud->routes['POST /v1/backups']          = function ( array $body ): array {
			if ( null !== $this->fail_uploads ) {
				return array( $this->fail_uploads, MockCloud::error( 'eorb_backup_storage_failed', 'EditorialOrbit Cloud couldn’t store this backup.', $this->fail_uploads ) );
			}
			$id     = wp_generate_uuid4();
			$bytes  = (string) base64_decode( (string) $body['data'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the mock's storage.
			$backup = array(
				'id'              => $id,
				'status'          => 'stored',
				'trigger'         => $body['trigger'],
				'size_bytes'      => strlen( $bytes ),
				'sha256'          => $body['sha256'],
				'key_fingerprint' => $body['key_fingerprint'],
				'manifest'        => $body['manifest'],
				'created_at'      => gmdate( 'Y-m-d\TH:i:s.000\Z', time() - 3600 ),
			);
			$this->assertSame( hash( 'sha256', $bytes ), $body['sha256'] );
			$this->stored[ $id ] = array( $backup, $bytes );
			return array( 201, array( 'backup' => $backup ) );
		};
		$this->cloud->routes['GET /v1/backups']           = fn(): array => array(
			200,
			array(
				'backups'          => array_values( array_map( static fn( array $b ): array => $b[0], $this->stored ) ),
				'restore_requests' => $this->requests,
				'retention_days'   => 30,
			),
		);
		$this->cloud->routes['GET /v1/backups/download']  = function ( array $body, array $request ): array {
			$id = (string) ( $request['query']['id'] ?? '' );
			if ( ! isset( $this->stored[ $id ] ) ) {
				return array( 404, MockCloud::error( 'eorb_backup_not_found', 'Gone.', 404 ) );
			}
			return array(
				200,
				array(
					'backup' => $this->stored[ $id ][0],
					'data'   => base64_encode( $this->stored[ $id ][1] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the mock's storage.
				),
			);
		};
		$this->cloud->routes['POST /v1/backups/restores'] = function ( array $body ): array {
			$this->reports[] = $body;
			return array( 200, array( 'restore' => array( 'status' => $body['status'] ) ) );
		};
		$this->cloud->routes['POST /v1/backups/failed']   = function ( array $body ): array {
			$this->reports[] = array( 'failed' => $body );
			return array( 200, array( 'recorded' => true ) );
		};
	}

	/**
	 * Tear down: the canary rows a restore committed.
	 */
	public function tear_down(): void {
		global $wpdb;
		foreach ( $this->canaries as $id ) {
			$wpdb->delete( $wpdb->prefix . 'eorb_tasks', array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test clean-up.
		}
		// A restore commits its own transaction, which commits the test's too: undo everything this
		// test left (the connection, activity rows) before committing, so later tests start clean.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE action LIKE %s', $wpdb->prefix . 'eorb_activity', 'cloud.%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test clean-up.
		delete_option( CloudBackups::OPTION );
		CloudServiceProvider::uninstall();
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the clean-up outlives the test's rollback.
		$this->canaries = array();
		parent::tear_down();
	}

	/**
	 * A task row that only this test knows.
	 *
	 * @param string $title Title.
	 */
	private function canary( string $title ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
			$wpdb->prefix . 'eorb_tasks',
			array(
				'title'      => $title,
				'post_type'  => 'post',
				'status'     => 'draft',
				'created_by' => get_current_user_id(),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$id               = (int) $wpdb->insert_id;
		$this->canaries[] = $id;

		return $id;
	}

	/**
	 * The task's title, or null when it's gone.
	 *
	 * @param int $id Task.
	 */
	private function task_title( int $id ): ?string {
		global $wpdb;
		$title = $wpdb->get_var( $wpdb->prepare( 'SELECT title FROM %i WHERE id = %d', $wpdb->prefix . 'eorb_tasks', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.

		return null === $title ? null : (string) $title;
	}

	/**
	 * The backup's date as the site shows it.
	 *
	 * @param string $id Backup.
	 */
	private function date_of( string $id ): string {
		return (string) wp_date( 'Y-m-d', (int) strtotime( (string) $this->stored[ $id ][0]['created_at'] ) );
	}

	/**
	 * The nightly backup is encrypted with a key the cloud never sees; a deleted task comes back
	 * after a dry run and a restore confirmed with the backup's date; both sides log it.
	 *
	 * @covers TC-CLD-030
	 */
	public function test_nightly_backup_and_restore(): void {
		$this->connect();
		$task = $this->canary( 'Cloud backup canary 7f3a' );

		do_action( CloudBackups::JOB ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- plugin job hook constant.
		$this->assertCount( 1, $this->stored );
		$id              = (string) array_key_first( $this->stored );
		[ $meta, $blob ] = $this->stored[ $id ];
		$this->assertSame( 'nightly', $meta['trigger'] );
		$this->assertStringStartsWith( 'EOB1', $blob );
		$this->assertStringNotContainsString( 'canary 7f3a', $blob, 'The cloud holds ciphertext only.' );
		$this->assertGreaterThanOrEqual( 1, $meta['manifest']['tables']['tasks'] );

		// The key never left the site, and another key can't open the backup.
		$key = $this->container()->get( CloudBackups::class )->key_text();
		$this->assertIsArray( $key );
		$this->assertStringNotContainsString( $key['key'], (string) wp_json_encode( $this->cloud->requests ) );
		$this->assertSame( $key['fingerprint'], $meta['key_fingerprint'] );
		try {
			BackupCipher::open( $blob, random_bytes( 32 ) );
			$this->fail( 'Another key must not open the backup.' );
		} catch ( \RuntimeException $error ) {
			$this->assertStringContainsString( 'another backup key', $error->getMessage() );
		}

		// Delete the task, then look before restoring.
		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'eorb_tasks', array( 'id' => $task ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the data loss the backup covers.
		$this->assertNull( $this->task_title( $task ) );

		$dry = $this->rest( 'POST', '/cloud/backups/' . $id . '/dry-run' );
		$this->assertSame( 200, $dry->get_status(), (string) wp_json_encode( $dry->get_data() ) );
		$this->assertSame( 1, $dry->get_data()['tables']['tasks']['comes_back'] );
		$this->assertSame( $this->date_of( $id ), $dry->get_data()['date'] );
		$this->assertNull( $this->task_title( $task ), 'A dry run changes nothing.' );

		$wrong = $this->rest( 'POST', '/cloud/backups/' . $id . '/restore', array( 'confirm' => '1999-01-01' ) );
		$this->assertSame( 400, $wrong->get_status() );
		$this->assertNull( $this->task_title( $task ) );

		$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE action = %s', $wpdb->prefix . 'eorb_activity', 'cloud.backup_restored' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$done   = $this->rest( 'POST', '/cloud/backups/' . $id . '/restore', array( 'confirm' => $this->date_of( $id ) ) );
		$this->assertSame( 200, $done->get_status(), (string) wp_json_encode( $done->get_data() ) );
		$this->assertSame( 'Cloud backup canary 7f3a', $this->task_title( $task ) );
		$this->assertNotNull( $done->get_data()['safety_backup'], 'Today’s data was backed up first.' );
		$this->assertSame( 'before_restore', $this->stored[ $done->get_data()['safety_backup'] ][0]['trigger'] );

		// Logged on both sides.
		$this->assertSame( 'restored', end( $this->reports )['status'] );
		$this->assertSame( $id, end( $this->reports )['backup_id'] );
		$logged = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE action = %s', $wpdb->prefix . 'eorb_activity', 'cloud.backup_restored' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		$this->assertSame( $before + 1, (int) $logged );
	}

	/**
	 * A restore asked for in the account waits for an administrator: a notice on EditorialOrbit
	 * screens, the same dry run and confirmation, or Decline.
	 *
	 * @covers TC-CLD-030
	 */
	public function test_account_request_waits_for_the_site(): void {
		$this->connect();
		$this->canary( 'Requested restore canary' );
		$this->rest( 'POST', '/cloud/backups' );
		$id             = (string) array_key_first( $this->stored );
		$this->requests = array(
			array(
				'id'           => wp_generate_uuid4(),
				'backup_id'    => $id,
				'source'       => 'account',
				'status'       => 'requested',
				'requested_at' => gmdate( 'c' ),
			),
		);
		$list           = $this->rest( 'GET', '/cloud/backups' );
		$this->assertCount( 1, $list->get_data()['restore_requests'] );

		$_GET['page'] = 'eorb-home';
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'A restore is waiting for you', $html );

		$declined = $this->rest( 'POST', '/cloud/backups/requests/' . $this->requests[0]['id'] . '/decline', array( 'backup_id' => $id ) );
		$this->assertSame( 200, $declined->get_status() );
		$this->assertSame( 'cancelled', end( $this->reports )['status'] );
		$this->assertSame( $this->requests[0]['id'], end( $this->reports )['restore_id'] );
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->assertStringNotContainsString( 'A restore is waiting for you', (string) ob_get_clean() );
	}

	/**
	 * A failed upload is recorded on the site (the cloud alerts after the second night); nothing
	 * is scheduled or sent before the site connects.
	 *
	 * @covers TC-CLD-030b
	 * @covers TC-CLD-007
	 */
	public function test_failures_and_schedule(): void {
		$backups = $this->container()->get( CloudBackups::class );
		$backups->schedule();
		$this->assertFalse( wp_next_scheduled( CloudBackups::JOB ) );
		$this->assertInstanceOf( \WP_Error::class, $backups->run() );
		$this->assertSame( array(), $this->cloud_requests() );

		$this->connect();
		$this->assertNotFalse( wp_next_scheduled( CloudBackups::JOB ), 'Connected with Backups on: nightly.' );

		$this->fail_uploads = 503;
		do_action( CloudBackups::JOB ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- plugin job hook constant.
		do_action( CloudBackups::JOB ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- plugin job hook constant.
		$cached = $backups->cached();
		$this->assertFalse( $cached['last']['ok'] );
		$this->assertSame( 2, $cached['failures'] );

		$this->fail_uploads = null;
		do_action( CloudBackups::JOB ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- plugin job hook constant.
		$this->assertSame( 0, $backups->cached()['failures'] );

		// Backups switched off here: no more nightly job.
		$this->rest( 'PATCH', '/cloud/services', array( 'services' => array( 'backups' => false ) ) );
		$this->assertFalse( wp_next_scheduled( CloudBackups::JOB ) );
	}

	/**
	 * A backup made with another key (a rebuilt site) opens with the pasted key only.
	 *
	 * @covers TC-CLD-030
	 */
	public function test_restore_with_a_pasted_key(): void {
		$this->connect();
		$this->canary( 'Pasted key canary' );
		$backups = $this->container()->get( CloudBackups::class );
		$backups->run();
		$id  = (string) array_key_first( $this->stored );
		$old = $backups->key_text();
		$this->assertIsArray( $old );

		// The site loses its key (a rebuild): a new key is made for new backups.
		$this->settings()->update( array( 'backup_key' => null ) );
		$this->settings()->flush();
		$refused = $this->rest( 'POST', '/cloud/backups/' . $id . '/dry-run' );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertStringContainsString( 'another backup key', $refused->get_data()['message'] );

		$this->assertSame( 400, $this->rest( 'POST', '/cloud/backups/' . $id . '/dry-run', array( 'backup_key' => 'not-a-key' ) )->get_status() );
		$ok = $this->rest( 'POST', '/cloud/backups/' . $id . '/dry-run', array( 'backup_key' => $old['key'] ) );
		$this->assertSame( 200, $ok->get_status(), (string) wp_json_encode( $ok->get_data() ) );
	}

	/**
	 * Only administrators.
	 */
	public function test_routes_need_manage_options(): void {
		$this->connect();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->rest( 'GET', '/cloud/backups' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/cloud/backups/key' )->get_status() );
	}
}
