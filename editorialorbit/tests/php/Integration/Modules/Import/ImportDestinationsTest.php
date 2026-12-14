<?php
/**
 * Publishing destinations with the Sites module (M2-T23, EO-IMP-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Import;

use EditorialOrbit\Modules\Import\ImportRun;
use EditorialOrbit\Modules\Sites\Schema;
use EditorialOrbit\Modules\Sites\Site;
use EditorialOrbit\Modules\Sites\SiteRepository;
use EditorialOrbit\Modules\Sites\SitesServiceProvider;
use EditorialOrbit\Modules\Sites\Targets\PublishTarget;
use EditorialOrbit\Modules\Sites\Targets\PublishTargetRepository;
use EditorialOrbit\Plugin;

/**
 * `with-destinations.zip`: one task published to lumen.com (here: this site), blog.lumen.com
 * (paired) and partners.lumen.com (not paired).
 */
final class ImportDestinationsTest extends ImportTestCase {

	public function set_up(): void {
		$schema = new Schema();
		if ( ! $schema->is_current() || array() !== $schema->missing() ) {
			$schema->install();
		}
		global $wpdb;
		foreach ( array_keys( Schema::bodies() ) as $table ) {
			$wpdb->query( 'TRUNCATE TABLE ' . $wpdb->prefix . $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- test set-up, before the transaction.
		}
		$container = Plugin::instance()->container();
		if ( ! $container->has( SiteRepository::class ) ) {
			$existing = null;
			foreach ( Plugin::instance()->providers() as $provider ) {
				if ( $provider instanceof SitesServiceProvider ) {
					$existing = $provider;
				}
			}
			if ( null === $existing ) {
				Plugin::instance()->add_provider( new SitesServiceProvider() );
			} else {
				$existing->register( $container );
			}
		}

		parent::set_up();

		$sites = $this->container()->get( SiteRepository::class );
		$sites->ensure_local();
		$sites->create(
			array(
				'url'         => 'https://blog.lumen.com',
				'name'        => 'Lumen blog',
				'environment' => 'production',
				'status'      => Site::STATUS_PAIRED,
			) + self::paired_keys( 'blog' )
		);
	}

	/**
	 * Key columns of a paired site (no real pairing: nothing is pushed in this test).
	 *
	 * @param string $name Site name.
	 * @return array<string, string>
	 */
	private static function paired_keys( string $name ): array {
		return array(
			'key_id'     => 'key-' . $name,
			'public_key' => base64_encode( str_repeat( 'k', 32 ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a fake key.
			'api_url'    => 'https://' . $name . '.lumen.com/wp-json/',
		);
	}

	/**
	 * The fixture with lumen.com pointing at this site.
	 */
	private function bundle(): string {
		$home = untrailingslashit( home_url() );
		$dir  = $this->unzip_fixture( 'with-destinations.zip' );
		self::rewrite(
			$dir,
			'tasks.json',
			static function ( array $data ) use ( $home ): array {
				foreach ( $data['records'] as $index => $record ) {
					foreach ( (array) ( $record['destinations'] ?? array() ) as $d => $destination ) {
						if ( 'https://lumen.com' === $destination['site_url'] ) {
							$data['records'][ $index ]['destinations'][ $d ]['site_url'] = $home;
						}
					}
				}
				return $data;
			}
		);
		self::zip_dir( $dir, $dir . '.zip' );

		return $dir . '.zip';
	}

	/**
	 * Destinations link to paired sites without pushing.
	 *
	 * @covers TC-IMP-010b
	 * @covers TC-IMP-010c
	 */
	public function test_destinations_link_to_paired_sites_without_pushing(): void {
		$pushes = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$pushes ) {
				++$pushes;
				return $pre;
			}
		);

		$run = $this->import( $this->bundle() );
		$this->assertSame( ImportRun::DONE, $run->status, (string) $run->error );

		$task_id = (int) $this->local( 'tasks', 'cmp-task-launch' );
		$targets = $this->container()->get( PublishTargetRepository::class )->for_task( $task_id );
		$this->assertCount( 2, $targets );
		$blog = $this->container()->get( SiteRepository::class )->find_by_url( 'https://blog.lumen.com' );
		$this->assertNotNull( $blog );
		$remote = array_values( array_filter( $targets, static fn( PublishTarget $target ): bool => $target->site_id === $blog->id ) )[0];
		$this->assertSame( PublishTarget::LIVE, $remote->status );
		$this->assertSame( 2201, $remote->remote_id );
		$this->assertSame( 'https://blog.lumen.com/launch/', $remote->permalink );
		$this->assertSame( 'Launch post | blog.lumen.com', $remote->seo_overrides['title'] );
		$this->assertSame( 0, $pushes, 'Nothing is pushed.' );

		$report = $this->report( $run );
		$this->assertSame( 'https://partners.lumen.com', $report['unmatched_sites'][0]['url'] );
		$this->assertSame( 'Pair https://partners.lumen.com and re-run', $report['unmatched_sites'][0]['message'] );

		// Pair the partner site and run again: linked, no duplicates.
		$this->container()->get( SiteRepository::class )->create(
			array(
				'url'         => 'https://partners.lumen.com',
				'name'        => 'Partners',
				'environment' => 'production',
				'status'      => Site::STATUS_PAIRED,
			) + self::paired_keys( 'partners' )
		);
		$again = $this->import( $this->bundle(), array( 'overwrite' => true ) );
		$this->assertSame( array(), $this->report( $again )['unmatched_sites'] );
		$this->assertCount( 3, $this->container()->get( PublishTargetRepository::class )->for_task( $task_id ) );
		$this->import( $this->bundle() );
		$this->assertCount( 3, $this->container()->get( PublishTargetRepository::class )->for_task( $task_id ) );
	}
}
