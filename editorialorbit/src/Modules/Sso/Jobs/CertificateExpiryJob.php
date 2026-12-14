<?php
/**
 * `eorb_sso_certificate_check`: warn before certificates expire (EO-SSO-002, sso.md §10).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Jobs;

use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\Connections\ConnectionRepository;
use EditorialOrbit\Modules\Sso\Support\SsoLog;

defined( 'ABSPATH' ) || exit;

/**
 * Provider and site certificates that expire within 30 days, then within 7 days, notify
 * administrators once per step and certificate. Steps already sent are remembered in the
 * option `eorb_sso_cert_notices` (fingerprint => steps), so re-runs send nothing new.
 */
class CertificateExpiryJob {

	public const HOOK   = 'eorb_sso_certificate_check';
	public const OPTION = 'eorb_sso_cert_notices';
	public const STEPS  = array( 30, 7 );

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
	 * @param SsoLog        $log      Log.
	 * @param Notifier|null $notifier Notifications.
	 */
	public function __construct( SsoLog $log, ?Notifier $notifier ) {
		$this->log      = $log;
		$this->notifier = $notifier;
	}

	/**
	 * Check every connection.
	 *
	 * @param int|null $now Clock (tests).
	 * @return int Notices sent.
	 */
	public function run( ?int $now = null ): int {
		$now     = $now ?? time();
		$sent    = get_option( self::OPTION, array() );
		$sent    = is_array( $sent ) ? $sent : array();
		$count   = 0;
		$current = array();
		foreach ( ( new ConnectionRepository() )->all() as $connection ) {
			if ( 'saml' !== $connection->protocol() ) {
				continue;
			}
			$certs = array_merge( $connection->idp_certificates(), $connection->sp_certificates() );
			foreach ( $certs as $cert ) {
				$fingerprint = $cert['fingerprint_sha256'];
				$after       = is_string( $cert['not_after'] ) ? strtotime( $cert['not_after'] . ' UTC' ) : false;
				if ( '' === $fingerprint || false === $after ) {
					continue;
				}
				$current[ $fingerprint ] = true;
				$days                    = (int) floor( ( $after - $now ) / DAY_IN_SECONDS );
				if ( $days < 0 ) {
					continue;
				}
				$done = array_map( 'intval', (array) ( $sent[ $fingerprint ] ?? array() ) );
				$due  = array_values( array_filter( self::STEPS, static fn( int $step ): bool => $days <= $step && ! in_array( $step, $done, true ) ) );
				if ( array() === $due ) {
					continue;
				}
				$sent[ $fingerprint ] = array_values( array_unique( array_merge( $done, $due ) ) );
				$this->notify( $connection, $fingerprint, (int) $after, isset( $cert['private_key'] ) );
				++$count;
			}
		}
		// Forget certificates that are gone.
		$sent = array_intersect_key( $sent, $current );
		update_option( self::OPTION, $sent, false );

		return $count;
	}

	/**
	 * One notice.
	 *
	 * @param Connection $connection  Connection.
	 * @param string     $fingerprint Fingerprint.
	 * @param int        $not_after   Expiry.
	 * @param bool       $site        Whether it's the site's own certificate.
	 */
	private function notify( Connection $connection, string $fingerprint, int $not_after, bool $site ): void {
		$date = wp_date( get_option( 'date_format' ) ? (string) get_option( 'date_format' ) : 'j M Y', $not_after );
		$this->log->log(
			'sso.certificate_expiring',
			$connection->id(),
			array(
				'connection'  => $connection->slug(),
				'fingerprint' => $fingerprint,
				'not_after'   => gmdate( 'Y-m-d H:i:s', $not_after ),
				'kind'        => $site ? 'site' : 'provider',
			),
			array(
				'actor_id'    => 0,
				'actor_label' => SsoLog::ACTOR_PROVIDER,
			)
		);
		if ( null === $this->notifier ) {
			return;
		}
		$this->notifier->notify(
			'sso_certificate_expiring',
			$this->notifier->users_with_capability( 'eorb_manage_sso' ),
			array(
				'actor_id'    => 0,
				'capability'  => 'eorb_manage_sso',
				'object_type' => 'sso',
				'object_id'   => $connection->id(),
				'link'        => 'admin.php?page=eorb-settings&tab=sso&connection=' . $connection->id(),
				'vars'        => array(
					'connection' => $connection->name(),
					'date'       => (string) $date,
					'provider'   => $connection->name(),
				),
			)
		);
	}
}
