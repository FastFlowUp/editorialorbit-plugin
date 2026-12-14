<?php
/**
 * `eorb_sso_metadata_refresh`: re-read provider metadata every day (EO-SSO-001, sso.md §10).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Jobs;

use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Connections\MetadataReader;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Changes (a new certificate, a new sign-in address) are applied and logged. A refresh that
 * fails keeps the last good values; the third failure in a row notifies administrators once.
 */
class MetadataRefreshJob {

	public const HOOK         = 'eorb_sso_metadata_refresh';
	public const FAILURE_STEP = 3;

	/**
	 * Reader.
	 *
	 * @var MetadataReader
	 */
	private MetadataReader $reader;

	/**
	 * Log.
	 *
	 * @var SsoLog
	 */
	private SsoLog $log;

	/**
	 * Notifications.
	 *
	 * @var Notifier|null
	 */
	private ?Notifier $notifier;

	/**
	 * Build.
	 *
	 * @param MetadataReader $reader   Reader.
	 * @param SsoLog         $log      Log.
	 * @param Notifier|null  $notifier Notifications.
	 */
	public function __construct( MetadataReader $reader, SsoLog $log, ?Notifier $notifier ) {
		$this->reader   = $reader;
		$this->log      = $log;
		$this->notifier = $notifier;
	}

	/**
	 * Refresh every SAML connection with a metadata address (site, and the network's on the main site).
	 */
	public function run(): void {
		$repositories = array( new ConnectionRepository() );
		if ( is_multisite() && is_main_site() ) {
			$repositories[] = new ConnectionRepository( true );
		}
		foreach ( $repositories as $repository ) {
			foreach ( $repository->all() as $connection ) {
				if ( 'saml' === $connection->protocol() && '' !== $connection->str( 'metadata_url' ) ) {
					$this->refresh( $connection, $repository );
				}
			}
		}
	}

	/**
	 * Refresh one connection.
	 *
	 * @param Connection           $connection Connection.
	 * @param ConnectionRepository $repository Its repository.
	 */
	public function refresh( Connection $connection, ConnectionRepository $repository ): void {
		try {
			$parsed = $this->reader->parse( $this->reader->fetch( $connection->str( 'metadata_url' ) ) );
		} catch ( Throwable $error ) {
			$failures = $connection->int( 'metadata_failures' ) + 1;
			$repository->update( $connection->id(), array( 'metadata_failures' => min( 255, $failures ) ) );
			if ( self::FAILURE_STEP === $failures ) {
				$this->log->log(
					'sso.metadata_failed',
					$connection->id(),
					array(
						'connection' => $connection->slug(),
						'failures'   => $failures,
					),
					array(
						'actor_id'    => 0,
						'actor_label' => SsoLog::ACTOR_PROVIDER,
					)
				);
				$this->notify( $connection );
			}
			return;
		}

		if ( $parsed['hash'] === $connection->str( 'metadata_hash' ) ) {
			$repository->update(
				$connection->id(),
				array(
					'metadata_failures'     => 0,
					'metadata_refreshed_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			return;
		}

		$columns = MetadataReader::columns( $connection, $parsed );
		$changes = array();
		foreach ( array( 'idp_entity_id', 'idp_sso_url', 'idp_slo_url' ) as $key ) {
			if ( $connection->str( $key ) !== $columns[ $key ] ) {
				$changes[] = $key;
			}
		}
		$before = array_column( $connection->idp_certificates(), 'fingerprint_sha256' );
		$after  = array_column( (array) $columns['idp_certificates'], 'fingerprint_sha256' );
		if ( $before !== $after ) {
			$changes[] = 'certificates';
		}
		$repository->update( $connection->id(), $columns );
		$this->log->log(
			'sso.metadata_refreshed',
			$connection->id(),
			array(
				'connection' => $connection->slug(),
				'changes'    => $changes,
			),
			array(
				'actor_id'    => 0,
				'actor_label' => SsoLog::ACTOR_PROVIDER,
			)
		);
	}

	/**
	 * Tell administrators once.
	 *
	 * @param Connection $connection Connection.
	 */
	private function notify( Connection $connection ): void {
		if ( null === $this->notifier ) {
			return;
		}
		$this->notifier->notify(
			'sso_metadata_failed',
			$this->notifier->users_with_capability( 'eorb_manage_sso' ),
			array(
				'actor_id'    => 0,
				'capability'  => 'eorb_manage_sso',
				'object_type' => 'sso',
				'object_id'   => $connection->id(),
				'link'        => 'admin.php?page=eorb-settings&tab=sso&connection=' . $connection->id(),
				'vars'        => array(
					'connection' => $connection->name(),
					'provider'   => (string) wp_parse_url( $connection->str( 'metadata_url' ), PHP_URL_HOST ),
				),
			)
		);
	}
}
