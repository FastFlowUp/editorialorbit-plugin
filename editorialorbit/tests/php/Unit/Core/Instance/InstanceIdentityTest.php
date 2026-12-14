<?php
/**
 * The identity key and the environment (EO-CORE-017, M2-T50).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Instance;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Instance\InstanceIdentity;
use EditorialOrbit\Core\Instance\InstanceService;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * The identity key, normalise() (R64d), detect() with the staging-host list, and the shared vectors that keep the
 * full plugin and connector-core in step.
 */
final class InstanceIdentityTest extends TestCase {

	/**
	 * Constants a test defines: name => value.
	 *
	 * @var array<string, mixed>
	 */
	private array $constants = array( 'WP_ENVIRONMENT_TYPE' => 'production' );

	/**
	 * Rules for a host and a WordPress environment type.
	 *
	 * @param string $url  Address.
	 * @param string $type `wp_get_environment_type()`.
	 */
	private function identity( string $url, string $type = 'production' ): InstanceIdentity {
		Functions\when( 'wp_get_environment_type' )->justReturn( $type );

		return new InstanceIdentity(
			fn( string $name ) => $this->constants[ $name ] ?? null,
			static fn(): string => $url,
			static fn(): array => array()
		);
	}

	/**
	 * The identity key ignores the scheme, a leading `www.`, default ports, trailing slashes,
	 * the query and the fragment; anything else counts.
	 *
	 * @covers TC-CORE-017b
	 */
	public function test_normalise(): void {
		$cases = array(
			'HTTPS://Lumen.COM:443/'     => 'lumen.com',
			'http://lumen.com:80'        => 'lumen.com',
			'https://www.lumen.com/'     => 'lumen.com',
			'http://WWW.lumen.com//'     => 'lumen.com',
			'https://lumen.com:8443/'    => 'lumen.com:8443',
			'https://lumen.com/news/'    => 'lumen.com/news',
			'https://www2.lumen.com'     => 'www2.lumen.com',
			'https://news.lumen.com'     => 'news.lumen.com',
			'https://lumen.com/?p=1#top' => 'lumen.com',
		);
		foreach ( $cases as $url => $key ) {
			$this->assertSame( $key, InstanceIdentity::normalise( $url ), $url );
		}
		$this->assertSame( 'https://www.lumen.com', InstanceIdentity::display( 'HTTPS://WWW.Lumen.com:443/' ) );
		$this->assertTrue( InstanceIdentity::same( 'https://www.lumen.com/', 'http://lumen.com' ) );
	}

	/**
	 * Only `production` is ever turned into `staging` or `local`; the admin's list and the
	 * filter add hosts.
	 *
	 * @covers TC-CORE-017c
	 */
	public function test_detect(): void {
		$production = array(
			'https://lumen.com'                  => 'production',
			'https://staging.lumen.com'          => 'staging',
			'https://eu.staging.lumen.com'       => 'staging',
			'https://lumen.wpengine.com'         => 'staging',
			'https://lumen.kinsta.cloud'         => 'staging',
			'https://dev-lumen.pantheonsite.io'  => 'staging',
			'https://live-lumen.pantheonsite.io' => 'production',
			'http://lumen.test'                  => 'local',
			'http://localhost:8888'              => 'local',
			'http://127.0.0.1'                   => 'local',
			'https://lumen.ddev.site'            => 'local',
		);
		foreach ( $production as $url => $expected ) {
			$this->assertSame( $expected, $this->identity( $url )->detect(), $url );
		}

		$this->assertSame( 'staging', $this->identity( 'https://lumen.com', 'staging' )->detect() );
		$this->assertSame( 'development', $this->identity( 'https://lumen.com', 'development' )->detect() );
		$this->assertSame( 'development', $this->identity( 'https://staging.lumen.com', 'development' )->detect() );

		$this->constants['EORB_STAGING_DOMAINS'] = 'preview.lumen.com, *.review.lumen.com';
		$this->assertSame( 'staging', $this->identity( 'https://preview.lumen.com' )->detect() );
		$this->assertSame( 'staging', $this->identity( 'https://eu.review.lumen.com' )->detect() );

		Filters\expectApplied( 'eorb_staging_domain_patterns' )->andReturnUsing(
			static fn( array $patterns ): array => array_merge( $patterns, array( 'qa.lumen.com' ) )
		);
		$this->assertSame( 'staging', $this->identity( 'https://qa.lumen.com' )->detect() );
	}

	/**
	 * The `eorb_instance_environment` filter has the last word.
	 *
	 * @covers TC-CORE-017c
	 */
	public function test_the_filter_has_the_last_word(): void {
		Functions\when( 'get_option' )->justReturn( null );
		Filters\expectApplied( 'eorb_instance_environment' )->andReturn( 'development' );

		$service = new InstanceService( $this->identity( 'https://staging.lumen.com' ) );

		$this->assertSame( 'development', $service->current_environment() );
	}

	/**
	 * The full plugin and connector-core agree on every shared vector, so a main site and a
	 * Connector-only site agree on what a new address is.
	 *
	 * @covers TC-CORE-018t
	 */
	public function test_shared_vectors(): void {
		$file = dirname( __DIR__, 6 ) . '/packages/connector-core/tests/vectors/identity.json';
		$this->assertFileExists( $file );
		$vectors = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local fixture.
		$this->assertIsArray( $vectors );
		$this->assertNotEmpty( $vectors['keys'] );

		foreach ( $vectors['keys'] as $case ) {
			$this->assertSame( $case['key'], InstanceIdentity::normalise( $case['url'] ), $case['url'] );
		}
		foreach ( $vectors['cases'] as $case ) {
			$this->assertSame( $case['changed'], ! InstanceIdentity::same( $case['a'], $case['b'] ), $case['a'] . ' / ' . $case['b'] );
		}
		foreach ( $vectors['environments'] as $case ) {
			$this->assertSame( $case['environment'], $this->identity( $case['url'], $case['type'] )->detect(), $case['type'] . ' ' . $case['url'] );
		}
	}
}
