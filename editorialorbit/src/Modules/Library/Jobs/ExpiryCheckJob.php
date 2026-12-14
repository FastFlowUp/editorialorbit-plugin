<?php
/**
 * `eorb_asset_expiry_check`: daily at 07:00, warn about assets that expire soon (EO-LIB-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Jobs;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Library\Usage\UsageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Assets that expire from today to `expiry_warning_days` (14) ahead and weren't notified yet:
 * one `asset_expiring` admin alert to people with `eorb_manage_library` listing each asset and
 * every post that uses it, then `expiry_notified_at` is set so a second run sends nothing.
 */
class ExpiryCheckJob {

	public const HOOK   = 'eorb_asset_expiry_check';
	public const MODULE = 'library';
	public const TIME   = '07:00';

	/**
	 * Build it.
	 *
	 * @param AssetMetaRepository $assets   Asset meta.
	 * @param UsageRepository     $usage    Usage.
	 * @param JobScheduler        $jobs     Jobs.
	 * @param Notifier|null       $notifier Notifications.
	 */
	public function __construct( private AssetMetaRepository $assets, private UsageRepository $usage, private JobScheduler $jobs, private ?Notifier $notifier ) {}

	/**
	 * Hook the handler and keep the daily run scheduled.
	 */
	public function boot(): void {
		add_action( self::HOOK, array( $this, 'handle' ) );
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$this->jobs->schedule_daily( self::HOOK, self::TIME, self::MODULE );
		}
	}

	/**
	 * The daily job's action callback (actions return nothing).
	 */
	public function handle(): void {
		$this->run();
	}

	/**
	 * Run the check.
	 *
	 * @return int Assets notified.
	 */
	public function run(): int {
		$settings = get_option( 'eorb_settings_library', array() );
		$days     = is_array( $settings ) && isset( $settings['expiry_warning_days'] ) ? max( 1, min( 90, (int) $settings['expiry_warning_days'] ) ) : 14;
		$today    = current_datetime()->format( 'Y-m-d' );
		$to       = current_datetime()->modify( '+' . $days . ' days' )->format( 'Y-m-d' );

		$rows = $this->assets->expiring_unnotified( $today, $to );
		if ( array() === $rows ) {
			return 0;
		}

		$lines = array();
		foreach ( $rows as $row ) {
			$id       = (int) $row['attachment_id'];
			$expires  = (string) $row['expires_on'];
			$post_ids = array_values( array_unique( array_map( static fn( array $use ): int => $use['post_id'], $this->usage->posts_using( $id ) ) ) ); // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.useFound -- descriptive parameter name.

			/**
			 * Fires for each asset that expires soon (EO-LIB-005).
			 *
			 * @param int    $attachment_id Attachment.
			 * @param string $expires_on    Expiry date.
			 * @param int[]  $post_ids      Posts that use it.
			 */
			do_action( 'eorb_asset_expiring', $id, $expires, $post_ids );

			$titles  = array_map( static fn( int $post_id ): string => (string) get_the_title( $post_id ), $post_ids );
			$lines[] = sprintf(
				/* translators: 1: file name, 2: date, 3: post titles or "not used". */
				__( '%1$s expires on %2$s. Used in: %3$s', 'editorialorbit' ),
				get_the_title( $id ),
				wp_date( get_option( 'date_format' ), (int) strtotime( $expires . ' 12:00:00' ) ),
				array() === $titles ? __( 'no posts', 'editorialorbit' ) : implode( ', ', $titles )
			);
			$this->assets->upsert( $id, array( 'expiry_notified_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		}

		if ( null !== $this->notifier ) {
			$this->notifier->notify(
				'asset_expiring',
				$this->notifier->users_with_capability( 'eorb_manage_library' ),
				array(
					'actor_id'    => 0,
					'object_type' => 'attachment',
					'object_id'   => (int) $rows[0]['attachment_id'],
					'capability'  => 'eorb_manage_library',
					'link'        => 'upload.php?mode=list&eorb_status=expiring',
					'vars'        => array(
						'n'       => (string) count( $rows ),
						'details' => implode( "\n", $lines ),
					),
				)
			);
		}

		return count( $rows );
	}
}
