<?php
/**
 * Off-site backups of the editorial data through EditorialOrbit Cloud (M8-T21, EO-CLD-030; R682).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Database\Schema;
use EditorialOrbit\Modules\Cloud\Backups\BackupCipher;
use EditorialOrbit\Modules\Cloud\Backups\BackupRepository;
use EditorialOrbit\Support\RemoteData;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * - **Nightly** (job `eorb_cloud_backup`, daily while Backups is on): export the editorial tables,
 *   encrypt them with the site's backup key (BackupCipher) and upload the result signed
 *   (`POST /v1/backups`). A backup the site can't make is reported (`POST /v1/backups/failed`),
 *   so the cloud alerts the organisation after two failed nights.
 * - **Restore** always runs here: download the backup signed, decrypt it, show a dry run (rows per
 *   table in the backup and now, what comes back and what goes away), and after an administrator
 *   types the backup's date, back up the current data (`before_restore`), replace the tables in
 *   one transaction and log it here (Activity log `cloud.backup_restored`) and at the cloud.
 * - A restore asked for from the account arrives as a request the administrators see on
 *   EditorialOrbit screens; it runs only after the same dry run and confirmation here.
 *
 * Only this cloud feature asks CloudSettings::service_enabled( 'backups' ) (ADR-024).
 */
class CloudBackups {

	/**
	 * Daily job.
	 */
	public const JOB = 'eorb_cloud_backup';

	/**
	 * Last result and open requests (not autoloaded): `{last, failures, requests, fetched_at}`.
	 */
	public const OPTION = 'eorb_cloud_backups';

	/**
	 * Build it.
	 *
	 * @param CloudClient         $client  Client.
	 * @param BackupRepository    $tables  Editorial tables.
	 * @param BackupCipher        $cipher  Key and format.
	 * @param ActivityLogger|null $log     Activity log.
	 */
	public function __construct( private CloudClient $client, private BackupRepository $tables, private BackupCipher $cipher, private ?ActivityLogger $log = null ) {
	}

	/**
	 * Whether Backups may be used now.
	 */
	public function enabled(): bool {
		return $this->client->settings()->service_enabled( 'backups' );
	}

	/**
	 * What the screen shows without asking the cloud.
	 *
	 * @return array<string, mixed>
	 */
	public function cached(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Make and upload a backup now.
	 *
	 * @param string $trigger `nightly`, `manual` or `before_restore`.
	 * @return array<string, mixed>|WP_Error The stored backup.
	 */
	public function run( string $trigger = 'manual' ) {
		if ( ! $this->enabled() ) {
			return $this->off();
		}
		try {
			$key    = $this->cipher->key();
			$export = array(
				'format'         => 1,
				'site_url'       => home_url( '/' ),
				'site_uuid'      => $this->client->settings()->site_uuid(),
				'made_at'        => gmdate( 'c' ),
				'plugin_version' => defined( 'EORB_VERSION' ) ? (string) EORB_VERSION : '',
				'schema_version' => Schema::VERSION,
				'tables'         => $this->tables->export(),
			);
			$counts = array_map( 'count', $export['tables'] );
			$blob   = BackupCipher::seal( $export, $key );
		} catch ( Throwable $error ) {
			$message = $error->getMessage();
			$this->client->request(
				'POST',
				'/v1/backups/failed',
				array(
					'trigger' => $trigger,
					'error'   => $message,
				)
			);
			return $this->failed( $trigger, $message );
		}

		$result = $this->client->request(
			'POST',
			'/v1/backups',
			array(
				'trigger'         => $trigger,
				'key_fingerprint' => BackupCipher::fingerprint( $key ),
				'sha256'          => hash( 'sha256', $blob ),
				'data'            => base64_encode( $blob ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the encrypted backup in JSON.
				'manifest'        => array(
					'tables'         => $counts,
					'plugin_version' => $export['plugin_version'],
					'schema_version' => Schema::VERSION,
				),
			),
			array(),
			120
		);
		if ( ! $result->ok() ) {
			return $this->failed( $trigger, '' !== $result->message ? $result->message : __( 'Couldn’t reach EditorialOrbit Cloud.', 'editorialorbit' ), $result->to_wp_error() );
		}
		$backup = is_array( $result->body()['backup'] ?? null ) ? (array) RemoteData::clean( $result->body()['backup'] ) : array();
		$this->remember(
			array(
				'last'     => array(
					'ok'      => true,
					'at'      => gmdate( 'c' ),
					'id'      => (string) ( $backup['id'] ?? '' ),
					'trigger' => $trigger,
					'tables'  => $counts,
				),
				'failures' => 0,
			)
		);
		$this->activity(
			'cloud.backup_made',
			array(
				'trigger' => $trigger,
				'backup'  => (string) ( $backup['id'] ?? '' ),
				'size'    => strlen( $blob ),
			)
		);

		return $backup;
	}

	/**
	 * Backups at the cloud and requests to restore (and remember the requests for the notice).
	 *
	 * @param bool $organization Every site of the organisation, not only this one.
	 * @return array<string, mixed>|WP_Error
	 */
	public function list( bool $organization = false ) {
		if ( ! $this->enabled() ) {
			return $this->off();
		}
		$result = $this->client->request( 'GET', '/v1/backups', null, $organization ? array( 'scope' => 'organization' ) : array() );
		if ( ! $result->ok() ) {
			return $result->to_wp_error() ?? $this->unreachable();
		}
		$body     = $result->body();
		$requests = RemoteData::records( $body['restore_requests'] ?? null );
		$this->remember(
			array(
				'requests'   => $requests,
				'fetched_at' => time(),
			)
		);

		return array(
			'backups'          => RemoteData::records( $body['backups'] ?? null ),
			'restore_requests' => $requests,
			'retention_days'   => (int) ( $body['retention_days'] ?? 30 ),
			'key_fingerprint'  => $this->fingerprint(),
		);
	}

	/**
	 * What restoring a backup would do, without changing anything.
	 *
	 * @param string      $id        Backup id.
	 * @param string|null $key_text  A pasted backup key (another site's backup).
	 * @return array<string, mixed>|WP_Error
	 */
	public function dry_run( string $id, ?string $key_text = null ) {
		$opened = $this->open( $id, $key_text );
		if ( $opened instanceof WP_Error ) {
			return $opened;
		}
		[ $backup, $data ] = $opened;
		$now               = $this->tables->counts();
		$tables            = array();
		foreach ( BackupRepository::TABLES as $table ) {
			$rows   = is_array( $data['tables'][ $table ] ?? null ) ? $data['tables'][ $table ] : array();
			$before = array_map( 'strval', array_filter( array_map( static fn( $row ) => is_array( $row ) ? ( $row['id'] ?? null ) : null, $rows ), static fn( $value ): bool => null !== $value ) );
			$live   = $this->tables->ids( $table );
			$entry  = array(
				'backup' => count( $rows ),
				'now'    => $now[ $table ] ?? 0,
			);
			if ( array() !== $live || array() !== $before ) {
				$entry['comes_back'] = count( array_diff( $before, $live ) );
				$entry['goes_away']  = count( array_diff( $live, $before ) );
			}
			$tables[ $table ] = $entry;
		}

		return array(
			'backup'  => $backup,
			'made_at' => (string) ( $data['made_at'] ?? $backup['created_at'] ?? '' ),
			'date'    => $this->date_of( $backup ),
			'site'    => (string) ( $data['site_url'] ?? '' ),
			'tables'  => $tables,
		);
	}

	/**
	 * Restore a backup after the administrator typed its date.
	 *
	 * @param string      $id         Backup id.
	 * @param string      $confirm    The backup's date as shown (YYYY-MM-DD, site time).
	 * @param string|null $restore_id The account's request this answers.
	 * @param string|null $key_text   A pasted backup key.
	 * @return array<string, mixed>|WP_Error
	 */
	public function restore( string $id, string $confirm, ?string $restore_id = null, ?string $key_text = null ) {
		$opened = $this->open( $id, $key_text );
		if ( $opened instanceof WP_Error ) {
			return $opened;
		}
		[ $backup, $data ] = $opened;
		$date              = $this->date_of( $backup );
		if ( trim( $confirm ) !== $date ) {
			/* translators: %s: the backup's date. */
			return new WP_Error( 'eorb_backup_confirm', sprintf( __( 'Type %s to confirm.', 'editorialorbit' ), $date ), array( 'status' => 400 ) );
		}

		// Today's data first, so this restore can be undone.
		$safety = $this->run( 'before_restore' );
		try {
			$written = $this->tables->replace( (array) $data['tables'] );
		} catch ( Throwable $error ) {
			$this->report( $id, 'failed', $restore_id, array( 'error' => $error->getMessage() ) );
			$this->activity(
				'cloud.backup_restore_failed',
				array(
					'backup' => $id,
					'error'  => $error->getMessage(),
				)
			);
			return new WP_Error( 'eorb_backup_restore_failed', __( 'The restore didn’t finish, so nothing was changed.', 'editorialorbit' ), array( 'status' => 500 ) );
		}
		wp_cache_flush();
		$this->report( $id, 'restored', $restore_id, array( 'tables' => $written ) );
		$this->activity(
			'cloud.backup_restored',
			array(
				'backup'  => $id,
				'made_at' => $date,
				'tables'  => $written,
				'request' => $restore_id,
			)
		);
		if ( null !== $restore_id ) {
			$this->forget_request( $restore_id );
		}

		return array(
			'restored'       => true,
			'date'           => $date,
			'tables'         => $written,
			'safety_backup'  => is_array( $safety ) ? ( $safety['id'] ?? null ) : null,
			'safety_problem' => $safety instanceof WP_Error ? $safety->get_error_message() : null,
		);
	}

	/**
	 * Say no to a restore the account asked for.
	 *
	 * @param string $restore_id Request.
	 * @param string $backup_id  Backup.
	 * @return true|WP_Error
	 */
	public function decline( string $restore_id, string $backup_id ) {
		if ( ! $this->enabled() ) {
			return $this->off();
		}
		$result = $this->report( $backup_id, 'cancelled', $restore_id );
		$this->forget_request( $restore_id );
		$this->activity( 'cloud.backup_restore_declined', array( 'request' => $restore_id ) );

		return $result->ok() ? true : ( $result->to_wp_error() ?? $this->unreachable() );
	}

	/**
	 * The backup key as text to keep somewhere safe, and its fingerprint.
	 *
	 * @return array{key: string, fingerprint: string}|WP_Error
	 */
	public function key_text() {
		try {
			$key = $this->cipher->key();
		} catch ( Throwable $error ) {
			return new WP_Error( 'eorb_backup_key', $error->getMessage(), array( 'status' => 409 ) );
		}
		$this->activity( 'cloud.backup_key_viewed', array() );

		return array(
			'key'         => BackupCipher::export_key( $key ),
			'fingerprint' => BackupCipher::fingerprint( $key ),
		);
	}

	/**
	 * Open requests to restore (the cached list; for the notice).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function requests(): array {
		$requests = $this->cached()['requests'] ?? array();

		return is_array( $requests ) ? array_values( array_filter( $requests, 'is_array' ) ) : array();
	}

	/**
	 * Job `eorb_cloud_backup`.
	 */
	public function job(): void {
		if ( ! $this->enabled() ) {
			$this->schedule();
			return;
		}
		$this->run( 'nightly' );
		$this->list();
	}

	/**
	 * Schedule the nightly backup while Backups is on (a quiet hour, site time); stop it otherwise.
	 */
	public function schedule(): void {
		$next = wp_next_scheduled( self::JOB );
		if ( ! $this->enabled() ) {
			if ( false !== $next ) {
				wp_clear_scheduled_hook( self::JOB );
			}
			return;
		}
		if ( false !== $next ) {
			return;
		}
		$minute = hexdec( substr( md5( home_url() ), 0, 4 ) ) % 120;
		$start  = ( new \DateTimeImmutable( 'tomorrow 02:00', wp_timezone() ) )->modify( "+{$minute} minutes" );
		wp_schedule_event( $start->getTimestamp(), 'daily', self::JOB );
	}

	/**
	 * The key's fingerprint, or null when there's no key yet.
	 */
	private function fingerprint(): ?string {
		$stored = $this->client->settings()->get( 'backup_key' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}
		try {
			return BackupCipher::fingerprint( $this->cipher->key() );
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Download and decrypt a backup.
	 *
	 * @param string      $id       Backup id.
	 * @param string|null $key_text Pasted key.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}|WP_Error
	 */
	private function open( string $id, ?string $key_text ) {
		if ( ! $this->enabled() ) {
			return $this->off();
		}
		if ( 1 !== preg_match( '/^[0-9a-f-]{36}$/', $id ) ) {
			return new WP_Error( 'eorb_backup_not_found', __( 'That backup doesn’t exist.', 'editorialorbit' ), array( 'status' => 404 ) );
		}
		$result = $this->client->request( 'GET', '/v1/backups/download', null, array( 'id' => $id ), 120 );
		if ( ! $result->ok() ) {
			return $result->to_wp_error() ?? $this->unreachable();
		}
		$body   = $result->body();
		$blob   = is_string( $body['data'] ?? null ) ? base64_decode( $body['data'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the encrypted backup in JSON.
		$backup = is_array( $body['backup'] ?? null ) ? (array) RemoteData::clean( $body['backup'] ) : array();
		if ( false === $blob || ! hash_equals( (string) ( $backup['sha256'] ?? '' ), hash( 'sha256', $blob ) ) ) {
			return new WP_Error( 'eorb_backup_damaged', __( 'The backup didn’t arrive whole. Try again.', 'editorialorbit' ), array( 'status' => 502 ) );
		}
		try {
			$key = null;
			if ( null !== $key_text && '' !== trim( $key_text ) ) {
				$key = BackupCipher::import_key( $key_text );
				if ( null === $key ) {
					return new WP_Error( 'eorb_backup_key', __( 'That isn’t a backup key. It starts with eobk_.', 'editorialorbit' ), array( 'status' => 400 ) );
				}
			}
			$data = BackupCipher::open( $blob, $key ?? $this->cipher->key() );
		} catch ( Throwable $error ) {
			return new WP_Error( 'eorb_backup_unreadable', $error->getMessage(), array( 'status' => 409 ) );
		}

		return array( $backup, $data );
	}

	/**
	 * The backup's date in site time (what the administrator types to confirm).
	 *
	 * @param array<string, mixed> $backup Backup.
	 */
	private function date_of( array $backup ): string {
		$time = strtotime( (string) ( $backup['created_at'] ?? '' ) );

		return false === $time ? '' : (string) wp_date( 'Y-m-d', $time );
	}

	/**
	 * Tell the cloud how a restore went.
	 *
	 * @param string               $backup_id  Backup.
	 * @param string               $status     `restored`, `failed` or `cancelled`.
	 * @param string|null          $restore_id Request.
	 * @param array<string, mixed> $result     Counts or the error.
	 */
	private function report( string $backup_id, string $status, ?string $restore_id, array $result = array() ): CloudResult {
		$body = array(
			'backup_id' => $backup_id,
			'status'    => $status,
			'result'    => $result,
		);
		if ( null !== $restore_id ) {
			$body['restore_id'] = $restore_id;
		}

		return $this->client->request( 'POST', '/v1/backups/restores', $body );
	}

	/**
	 * Record a failed backup.
	 *
	 * @param string        $trigger Trigger.
	 * @param string        $message Why.
	 * @param WP_Error|null $error   The cloud's refusal.
	 */
	private function failed( string $trigger, string $message, ?WP_Error $error = null ): WP_Error {
		$failures = (int) ( $this->cached()['failures'] ?? 0 ) + 1;
		$this->remember(
			array(
				'last'     => array(
					'ok'      => false,
					'at'      => gmdate( 'c' ),
					'trigger' => $trigger,
					'error'   => RemoteData::text( $message, 500 ),
				),
				'failures' => $failures,
			)
		);
		$this->activity(
			'cloud.backup_failed',
			array(
				'trigger' => $trigger,
				'error'   => $message,
			)
		);

		return $error ?? new WP_Error( 'eorb_backup_failed', $message, array( 'status' => 500 ) );
	}

	/**
	 * Merge keys into the cached state.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function remember( array $values ): void {
		update_option( self::OPTION, array_merge( $this->cached(), $values ), false );
	}

	/**
	 * Drop an answered request from the cache.
	 *
	 * @param string $restore_id Request.
	 */
	private function forget_request( string $restore_id ): void {
		$this->remember( array( 'requests' => array_values( array_filter( $this->requests(), static fn( array $r ): bool => ( $r['id'] ?? '' ) !== $restore_id ) ) ) );
	}

	/**
	 * An Activity log entry.
	 *
	 * @param string               $action Action.
	 * @param array<string, mixed> $data   Data.
	 */
	private function activity( string $action, array $data ): void {
		if ( null === $this->log ) {
			return;
		}
		try {
			$this->log->log( $action, 'site', 0, array( 'meta' => $data ) );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * The service isn't available.
	 */
	private function off(): WP_Error {
		return new WP_Error( 'eorb_cloud_service_off', __( 'Backups through EditorialOrbit Cloud aren’t on for this site. Connect it to EditorialOrbit Cloud with a plan and turn Backups on.', 'editorialorbit' ), array( 'status' => 409 ) );
	}

	/**
	 * No answer.
	 */
	private function unreachable(): WP_Error {
		return new WP_Error( 'eorb_cloud_unreachable', __( 'Couldn’t reach EditorialOrbit Cloud. Your site works as usual; try again later.', 'editorialorbit' ), array( 'status' => 502 ) );
	}
}
