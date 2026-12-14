<?php
/**
 * `wp editorialorbit sso …`: status, connections, break-glass and test links (EO-SSO-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Cli;

use Closure;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Sso\Connections\ConnectionResolver;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use EditorialOrbit\Modules\Sso\Test\TestResultStore;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Manage single sign-on from the command line.
 */
final class SsoCommand {

	/**
	 * Container getter.
	 *
	 * @var Closure(): Container
	 */
	private Closure $container;

	/**
	 * Build.
	 *
	 * @param Closure $container fn(): Container.
	 * @phpstan-param Closure(): Container $container
	 */
	public function __construct( Closure $container ) {
		$this->container = $container;
	}

	/**
	 * Show whether single sign-on is required and who the emergency admin is.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit sso status
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Named.
	 */
	public function status( array $args = array(), array $assoc_args = array() ): void {
		unset( $args, $assoc_args );
		$settings  = ( $this->container )()->get( SsoSettings::class );
		$emergency = get_userdata( $settings->emergency_admin_id() );
		WP_CLI::line( 'Require single sign-on: ' . ( $settings->require_sso() ? 'on' : 'off' ) . ( SsoSettings::disabled_by_constant() ? ' (EORB_SSO_DISABLE is set)' : '' ) );
		WP_CLI::line( 'Emergency admin: ' . ( false === $emergency ? 'none' : $emergency->user_login ) );
		WP_CLI::line( 'Active sign-in providers: ' . count( ( $this->container )()->get( ConnectionResolver::class )->active() ) );
	}

	/**
	 * List sign-in providers.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args       Positional.
	 * @param array<string, string> $assoc_args Named.
	 */
	public function connections( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		$rows = array();
		foreach ( ( $this->container )()->get( ConnectionResolver::class )->site()->all() as $connection ) {
			$rows[] = array(
				'id'       => $connection->id(),
				'slug'     => $connection->slug(),
				'name'     => $connection->name(),
				'protocol' => $connection->protocol(),
				'status'   => $connection->status(),
			);
		}
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'id', 'slug', 'name', 'protocol', 'status' ) );
	}

	/**
	 * Switch Require single sign-on off.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit sso require off
	 *
	 * @param array<int, string>    $args       `off`.
	 * @param array<string, string> $assoc_args Named.
	 */
	public function require( array $args = array(), array $assoc_args = array() ): void {
		unset( $assoc_args );
		if ( 'off' !== ( $args[0] ?? '' ) ) {
			WP_CLI::error( 'Use: wp editorialorbit sso require off' );
		}
		$settings = ( $this->container )()->get( SsoSettings::class );
		$before   = $settings->require_sso_stored();
		$settings->update( array( 'require_sso' => false ) );
		( $this->container )()->get( SsoLog::class )->log(
			'sso.require_changed',
			0,
			array( 'via' => 'cli' ),
			array(
				'actor_id'    => 0,
				'actor_label' => 'WP-CLI',
				'source'      => 'cli',
				'before'      => $before,
				'after'       => false,
			)
		);
		WP_CLI::success( 'Require single sign-on is off. Everyone can sign in with a password again.' );
	}

	/**
	 * Choose the emergency admin.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : Login, email or ID of an administrator.
	 *
	 * @subcommand emergency-admin
	 * @param array<int, string>    $args       User.
	 * @param array<string, string> $assoc_args Named.
	 */
	public function emergency_admin( array $args = array(), array $assoc_args = array() ): void {
		unset( $assoc_args );
		$value = (string) ( $args[0] ?? '' );
		$user  = is_numeric( $value ) ? get_userdata( (int) $value ) : ( get_user_by( 'login', $value ) ?: get_user_by( 'email', $value ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- either lookup.
		if ( false === $user || ! in_array( 'administrator', (array) $user->roles, true ) ) {
			WP_CLI::error( 'Choose an administrator.' );
		}
		$auth                       = get_option( 'eorb_settings_auth', array() );
		$auth                       = is_array( $auth ) ? $auth : array();
		$before                     = (int) ( $auth['emergency_admin_id'] ?? 0 );
		$auth['emergency_admin_id'] = $user->ID;
		update_option( 'eorb_settings_auth', $auth );
		( $this->container )()->get( SsoLog::class )->log(
			'sso.emergency_admin_changed',
			$user->ID,
			array( 'via' => 'cli' ),
			array(
				'actor_id'    => 0,
				'actor_label' => 'WP-CLI',
				'source'      => 'cli',
				'before'      => $before,
				'after'       => $user->ID,
			)
		);
		WP_CLI::success( sprintf( 'The emergency admin is now %s.', $user->user_login ) );
	}

	/**
	 * Print a test sign-in link for a provider (open it while signed in as that admin).
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : The provider's slug.
	 *
	 * --user=<user>
	 * : The administrator who will open the link.
	 *
	 * @param array<int, string>    $args       Slug.
	 * @param array<string, string> $assoc_args `user`.
	 */
	public function test( array $args = array(), array $assoc_args = array() ): void {
		$connection = ( $this->container )()->get( ConnectionResolver::class )->by_slug( (string) ( $args[0] ?? '' ) );
		$user       = get_user_by( 'login', (string) ( $assoc_args['user'] ?? '' ) );
		if ( null === $connection ) {
			WP_CLI::error( 'No sign-in provider with that slug.' );
		}
		if ( false === $user || ! user_can( $user, 'eorb_manage_sso' ) ) {
			WP_CLI::error( 'Give --user=<login> of an administrator who can manage single sign-on.' );
		}
		$test_id = ( $this->container )()->get( TestResultStore::class )->start( $user->ID, $connection->id() );
		WP_CLI::line(
			add_query_arg(
				array(
					'action'     => 'eorb_sso',
					'connection' => $connection->slug(),
					'eorb_test'  => $test_id,
				),
				wp_login_url()
			)
		);
		WP_CLI::line( 'Test ID: ' . $test_id . ' (15 minutes). Read the result in Settings › Single sign-on.' );
	}
}
