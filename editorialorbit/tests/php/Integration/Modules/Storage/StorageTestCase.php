<?php
/**
 * Shared set-up for the Storage & CDN tests: Library and Storage loaded, a fake S3 service.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Storage;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Modules\ModuleLoader;
use EditorialOrbit\Core\Settings\Rest\SettingsController;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Storage\Cdn\CdnRewriter;
use EditorialOrbit\Modules\Storage\Jobs\BulkOffloadJob;
use EditorialOrbit\Modules\Storage\Jobs\CopyBackJob;
use EditorialOrbit\Modules\Storage\StorageGuard;
use EditorialOrbit\Modules\Storage\StorageService;
use EditorialOrbit\Modules\Storage\StorageServiceProvider;
use EditorialOrbit\Modules\Storage\StorageTab;
use EditorialOrbit\Plugin;
use EditorialOrbit\Tests\Integration\Modules\Library\LibraryTestCase;

/**
 * Base for the Storage tests.
 */
abstract class StorageTestCase extends LibraryTestCase {

	public const KEY    = 'AKIAEXAMPLEKEY3F9A';
	public const SECRET = 'wJalrXUtnFEMIK7MDENGbPxRfiCYx2Lq';

	/**
	 * The fake service.
	 *
	 * @var FakeS3
	 */
	protected FakeS3 $s3;

	/**
	 * Constants the settings see (on top of the real ones).
	 *
	 * @var array<string, mixed>
	 */
	protected array $constants = array();

	public function set_up(): void {
		parent::set_up();

		$container       = Plugin::instance()->container();
		$this->constants = array();
		$this->rebind_settings();
		$existing = null;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof StorageServiceProvider ) {
				$existing = $provider;
			}
		}
		if ( null === $existing ) {
			Plugin::instance()->add_provider( new StorageServiceProvider() );
		} else {
			$existing->register( $container );
			$existing->boot();
		}
		self::make_effective( 'storage' );
		$switches            = (array) get_option( ModuleLoader::OPTION, array() );
		$switches['storage'] = true;
		update_option( ModuleLoader::OPTION, $switches );

		delete_option( StorageTab::OPTION );
		delete_option( BulkOffloadJob::OPTION );
		delete_option( CopyBackJob::OPTION );
		delete_option( StorageGuard::CONFLICT_OPTION );

		$this->s3 = ( new FakeS3() )->install();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	public function tear_down(): void {
		$this->s3->uninstall();
		parent::tear_down();
	}

	/**
	 * Mark a module as loaded in the module loader (its provider is added by the test).
	 *
	 * @param string $key Module key.
	 */
	protected static function make_effective( string $key ): void {
		$loader   = Plugin::instance()->container()->get( ModuleLoader::class );
		$property = new \ReflectionProperty( ModuleLoader::class, 'effective' );
		$property->setAccessible( true );
		$effective = (array) $property->getValue( $loader );
		if ( ! in_array( $key, $effective, true ) ) {
			$effective[] = $key;
			$property->setValue( $loader, $effective );
		}
	}

	/**
	 * Rebuild the settings repository and controller so they see `$this->constants` (by reference).
	 */
	protected function rebind_settings(): void {
		$container = Plugin::instance()->container();
		$fake      = &$this->constants;
		$reader    = static function ( string $name ) use ( &$fake ) {
			if ( array_key_exists( $name, $fake ) ) {
				return $fake[ $name ];
			}
			return defined( $name ) ? constant( $name ) : null;
		};
		$container->singleton(
			SettingsRepository::class,
			static fn( $c ): SettingsRepository => new SettingsRepository( $c->get( SettingsRegistry::class ), $c->has( ActivityLogger::class ) ? $c->get( ActivityLogger::class ) : null, Closure::fromCallable( $reader ) )
		);
		$container->singleton(
			SettingsController::class,
			static fn( $c ): SettingsController => new SettingsController( $c->get( SettingsRegistry::class ), $c->get( SettingsRepository::class ) )
		);
	}

	/**
	 * The storage service.
	 */
	protected function storage(): StorageService {
		return $this->get( StorageService::class );
	}

	/**
	 * Save working settings (as an admin) and optionally pass a test.
	 *
	 * @param array<string, mixed> $extra  More values.
	 * @param bool                 $tested Run a passing test and turn offload on.
	 */
	protected function configure( array $extra = array(), bool $tested = true ): void {
		$user = wp_get_current_user()->ID;
		$this->get( SettingsRepository::class )->save(
			StorageTab::KEY,
			$extra + array(
				'provider'   => 'other',
				'access_key' => self::KEY,
				'secret'     => self::SECRET,
				'bucket'     => 'eo-test',
				'endpoint'   => FakeS3::ENDPOINT,
				'region'     => 'us-east-1',
				'path_style' => true,
			),
			$user
		);
		$this->storage()->flush();
		if ( $tested ) {
			$this->assertTrue( $this->storage()->test()['passed'], (string) wp_json_encode( $this->storage()->test()['steps'] ) );
			$this->get( SettingsRepository::class )->save( StorageTab::KEY, array( 'offload_enabled' => true ), $user );
		}
		$this->get( CdnRewriter::class )->flush();
	}
}
