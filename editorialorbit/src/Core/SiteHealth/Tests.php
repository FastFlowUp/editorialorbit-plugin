<?php
/**
 * EditorialOrbit tests on Tools › Site Health › Status (EO-CORE-013, support.md §3.1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\SiteHealth;

use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Database\SchemaRepository;
use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Settings\ModuleSwitcher;

defined( 'ABSPATH' ) || exit;

/**
 * Direct tests only: they run locally, read stored state and never make a request
 * (support.md §3, EO-CORE-011). Each is a method returning core's result array.
 */
class Tests {

	public const SCHEMA  = 'eorb_schema_version';
	public const MODULES = 'eorb_modules';
	public const LATE    = 'eorb_background_jobs';
	public const FAILED  = 'eorb_failed_jobs';

	/**
	 * Schema version and tables.
	 *
	 * @var Migrator
	 */
	private Migrator $migrator;

	/**
	 * Which tables exist.
	 *
	 * @var SchemaRepository
	 */
	private SchemaRepository $schema;

	/**
	 * Saved switches and what they make effective.
	 *
	 * @var ModuleSwitcher
	 */
	private ModuleSwitcher $switcher;

	/**
	 * Module dependencies.
	 *
	 * @var DependencyResolver
	 */
	private DependencyResolver $resolver;

	/**
	 * Modules loaded on this request (for `EORB_MODULES_FORCE_OFF`).
	 *
	 * @var ModuleLoader
	 */
	private ModuleLoader $loader;

	/**
	 * Action Scheduler counts.
	 *
	 * @var JobStats
	 */
	private JobStats $jobs;

	/**
	 * Posts published without approval.
	 *
	 * @var PublishedWithoutApproval
	 */
	private PublishedWithoutApproval $gate;

	/**
	 * Build the tests.
	 *
	 * @param Migrator                 $migrator Schema version.
	 * @param SchemaRepository         $schema   Which tables exist.
	 * @param ModuleSwitcher           $switcher Saved switches.
	 * @param DependencyResolver       $resolver Module dependencies.
	 * @param ModuleLoader             $loader   Loaded modules.
	 * @param JobStats                 $jobs     Action Scheduler counts.
	 * @param PublishedWithoutApproval $gate     Posts published without approval.
	 */
	public function __construct( Migrator $migrator, SchemaRepository $schema, ModuleSwitcher $switcher, DependencyResolver $resolver, ModuleLoader $loader, JobStats $jobs, PublishedWithoutApproval $gate ) {
		$this->migrator = $migrator;
		$this->schema   = $schema;
		$this->switcher = $switcher;
		$this->resolver = $resolver;
		$this->loader   = $loader;
		$this->jobs     = $jobs;
		$this->gate     = $gate;
	}

	/**
	 * `site_status_tests`: add the EditorialOrbit direct tests.
	 *
	 * @param mixed $tests Core's tests: `{direct: {...}, async: {...}}`.
	 * @return mixed
	 */
	public function register( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}

		$ours = array(
			self::SCHEMA  => array(
				'label' => __( 'EditorialOrbit database', 'editorialorbit' ),
				'test'  => array( $this, 'schema_version' ),
			),
			self::MODULES => array(
				'label' => __( 'EditorialOrbit features', 'editorialorbit' ),
				'test'  => array( $this, 'modules' ),
			),
			self::LATE    => array(
				'label' => __( 'EditorialOrbit background jobs', 'editorialorbit' ),
				'test'  => array( $this, 'late_jobs' ),
			),
			self::FAILED  => array(
				'label' => __( 'EditorialOrbit failed background jobs', 'editorialorbit' ),
				'test'  => array( $this, 'failed_jobs' ),
			),
		);

		// Tests register only for loaded modules (support.md §3): the check belongs to Workflows.
		if ( $this->loader->is_effective( 'workflows' ) ) {
			$ours[ PublishedWithoutApproval::TEST ] = array(
				'label' => __( 'Posts published without approval', 'editorialorbit' ),
				'test'  => array( $this->gate, 'run' ),
			);
		}

		/**
		 * Filters the EditorialOrbit tests added to Site Health (a module adds its connection tests).
		 *
		 * @param array<string, array{label: string, test: callable}> $ours Direct tests by ID.
		 */
		$ours = apply_filters( 'eorb_site_health_tests', $ours );

		$tests['direct'] = ( isset( $tests['direct'] ) && is_array( $tests['direct'] ) ? $tests['direct'] : array() ) + (array) $ours;

		return $tests;
	}

	/**
	 * `eorb_schema_version`: the stored schema version matches the code and every table exists.
	 *
	 * @return array<string, mixed>
	 */
	public function schema_version(): array {
		$stored  = $this->migrator->stored_version();
		$target  = $this->migrator->target_version();
		$missing = $this->schema->missing_tables();

		if ( $stored >= $target && array() === $missing ) {
			return self::result(
				self::SCHEMA,
				'good',
				__( 'EditorialOrbit database is up to date', 'editorialorbit' ),
				sprintf(
					/* translators: %d: schema version. */
					__( 'Database version %d, with every table in place.', 'editorialorbit' ),
					$stored
				)
			);
		}

		$description = sprintf(
			/* translators: 1: stored version, 2: expected version. */
			__( 'The database is at version %1$d; this version of EditorialOrbit needs %2$d.', 'editorialorbit' ),
			$stored,
			$target
		);
		if ( array() !== $missing ) {
			$description .= ' ' . sprintf(
				/* translators: %d: number of missing tables. */
				_n( '%d table is missing.', '%d tables are missing.', count( $missing ), 'editorialorbit' ),
				count( $missing )
			);
		}
		$description .= ' ' . __( 'Reload any admin page to finish the update, or run "wp editorialorbit db migrate".', 'editorialorbit' );

		return self::result( self::SCHEMA, 'critical', __( "EditorialOrbit database update didn't finish", 'editorialorbit' ), $description );
	}

	/**
	 * `eorb_modules`: every switched-on module can run (its dependencies are on and it isn't forced off).
	 *
	 * @return array<string, mixed>
	 */
	public function modules(): array {
		$problems = $this->module_problems();
		$on       = $this->switcher->effective();

		if ( array() === $problems ) {
			return self::result(
				self::MODULES,
				'good',
				__( 'EditorialOrbit features are running as set', 'editorialorbit' ),
				sprintf(
					/* translators: %s: comma list of module keys. */
					__( 'On: %s.', 'editorialorbit' ),
					array() === $on ? __( 'none', 'editorialorbit' ) : implode( ', ', $on )
				)
			);
		}

		$items = '';
		foreach ( $problems as $key => $reason ) {
			$items .= sprintf( '<li><code>%1$s</code>: %2$s</li>', esc_html( $key ), esc_html( $reason ) );
		}

		return self::result(
			self::MODULES,
			'recommended',
			__( 'Some EditorialOrbit features are switched on but not running', 'editorialorbit' ),
			sprintf(
				'<p>%1$s</p><ul>%2$s</ul>',
				esc_html__( 'Turn on what they need in Settings › Modules, or turn them off.', 'editorialorbit' ),
				$items
			),
			true,
			sprintf(
				'<p><a href="%1$s">%2$s</a></p>',
				esc_url( admin_url( 'admin.php?page=eorb-settings&tab=modules' ) ),
				esc_html__( 'Open Settings › Modules', 'editorialorbit' )
			)
		);
	}

	/**
	 * Modules switched on that don't load, and why. Modules not built yet (no provider)
	 * aren't problems.
	 *
	 * @return array<string, string> Key => reason.
	 */
	public function module_problems(): array {
		$switches   = $this->switcher->switches();
		$effective  = $this->switcher->effective( $switches );
		$forced_off = $this->loader->forced_off();
		$problems   = array();

		foreach ( $this->switcher->registry()->all() as $key => $definition ) {
			if ( empty( $switches[ $key ] ) || in_array( $key, $effective, true ) ) {
				continue;
			}
			$provider = $definition->provider();
			if ( null === $provider || ! class_exists( $provider ) ) {
				continue;
			}

			if ( in_array( $key, $forced_off, true ) ) {
				$problems[ $key ] = __( 'turned off in wp-config.php (EORB_MODULES_FORCE_OFF)', 'editorialorbit' );
				continue;
			}

			$off              = array_values( array_diff( $this->resolver->dependencies( $key ), $effective ) );
			$problems[ $key ] = array() === $off
				? __( "couldn't start", 'editorialorbit' )
				: sprintf(
					/* translators: %s: comma list of module keys. */
					__( 'needs %s, which is off', 'editorialorbit' ),
					implode( ', ', $off )
				);
		}

		return $problems;
	}

	/**
	 * `eorb_background_jobs`: no EditorialOrbit job is more than an hour late.
	 *
	 * @return array<string, mixed>
	 */
	public function late_jobs(): array {
		if ( ! $this->jobs->is_ready() ) {
			return self::result( self::LATE, 'recommended', __( "EditorialOrbit background jobs can't run", 'editorialorbit' ), __( 'Action Scheduler, which runs EditorialOrbit background jobs, is not loaded.', 'editorialorbit' ) );
		}

		$late  = $this->jobs->past_due( time() - JobStats::LATE_AFTER );
		$total = array_sum( $late );

		if ( 0 === $total ) {
			return self::result( self::LATE, 'good', __( 'EditorialOrbit background jobs are running on time', 'editorialorbit' ), __( 'No EditorialOrbit background job is more than an hour late.', 'editorialorbit' ) );
		}

		$description = esc_html(
			sprintf(
				/* translators: %d: number of jobs. */
				_n( '%d background job is more than an hour late.', '%d background jobs are more than an hour late.', $total, 'editorialorbit' ),
				$total
			)
		);
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$description .= ' ' . esc_html__( "WordPress's own scheduler is turned off (DISABLE_WP_CRON), so scheduled tasks on your server must run it.", 'editorialorbit' );
		} else {
			$description .= ' ' . esc_html__( 'Background jobs run when people visit the site. On a quiet site, ask your host to run WordPress scheduled tasks every few minutes.', 'editorialorbit' );
		}

		return self::result(
			self::LATE,
			$total > JobStats::CRITICAL_LATE ? 'critical' : 'recommended',
			__( 'EditorialOrbit background jobs are running late', 'editorialorbit' ),
			'<p>' . $description . '</p>' . self::group_list( $late ),
			true,
			self::scheduled_actions_link( 'past-due' )
		);
	}

	/**
	 * `eorb_failed_jobs`: no EditorialOrbit job failed in the last 24 hours.
	 *
	 * @return array<string, mixed>
	 */
	public function failed_jobs(): array {
		$failed = $this->jobs->is_ready() ? $this->jobs->failed_since( time() - JobStats::FAILED_WINDOW ) : array();
		$total  = array_sum( $failed );

		if ( 0 === $total ) {
			return self::result( self::FAILED, 'good', __( 'No EditorialOrbit background jobs failed', 'editorialorbit' ), __( 'No EditorialOrbit background job failed in the last 24 hours.', 'editorialorbit' ) );
		}

		return self::result(
			self::FAILED,
			'recommended',
			__( 'Some EditorialOrbit background jobs failed in the last 24 hours', 'editorialorbit' ),
			'<p>' . esc_html(
				sprintf(
					/* translators: %d: number of jobs. */
					_n( '%d background job failed.', '%d background jobs failed.', $total, 'editorialorbit' ),
					$total
				)
			) . '</p>' . self::group_list( $failed ),
			true,
			self::scheduled_actions_link( 'failed' )
		);
	}

	/**
	 * A Site Health result array (core's shape) with the EditorialOrbit badge.
	 *
	 * @param string $test        Test ID.
	 * @param string $status      `good`, `recommended` or `critical`.
	 * @param string $label       Heading.
	 * @param string $description Text, or escaped HTML when $is_html.
	 * @param bool   $is_html     Whether $description is already escaped HTML.
	 * @param string $actions     Escaped HTML for the actions line.
	 * @return array<string, mixed>
	 */
	public static function result( string $test, string $status, string $label, string $description, bool $is_html = false, string $actions = '' ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => 'EditorialOrbit',
				'color' => 'critical' === $status ? 'red' : 'blue',
			),
			'description' => $is_html ? $description : '<p>' . esc_html( $description ) . '</p>',
			'actions'     => $actions,
			'test'        => $test,
		);
	}

	/**
	 * Counts per group as an HTML list.
	 *
	 * @param array<string, int> $counts Group => count.
	 */
	private static function group_list( array $counts ): string {
		$items = '';
		foreach ( $counts as $group => $count ) {
			$items .= sprintf( '<li><code>%1$s</code>: %2$d</li>', esc_html( $group ), $count );
		}

		return '<ul>' . $items . '</ul>';
	}

	/**
	 * Link to Tools › Scheduled Actions with one status, filtered to EditorialOrbit jobs.
	 *
	 * @param string $status Action Scheduler status.
	 */
	private static function scheduled_actions_link( string $status ): string {
		$url = add_query_arg(
			array(
				'page'   => 'action-scheduler',
				'status' => $status,
				's'      => 'eorb_',
			),
			admin_url( 'tools.php' )
		);

		return sprintf( '<p><a href="%1$s">%2$s</a></p>', esc_url( $url ), esc_html__( 'Open Scheduled Actions', 'editorialorbit' ) );
	}
}
