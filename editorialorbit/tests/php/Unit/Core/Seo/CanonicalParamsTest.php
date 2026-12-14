<?php
/**
 * Allowed canonical URL parameters (M1-T88, EO-WF-029).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Seo;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Seo\CanonicalParams;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Settings\Tabs\GeneralTab;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * Only parameters on Settings › General › Publishing's list (plus `eorb_canonical_allowed_params`) stay.
 *
 * @covers TC-WF-029e
 */
final class CanonicalParamsTest extends TestCase {

	/**
	 * A cleaner with an allowed list in settings.
	 *
	 * @param string[] $allowed Stored list.
	 */
	private function params( array $allowed ): CanonicalParams {
		Functions\stubTranslationFunctions();
		$option = SettingsRegistry::option_name( 'general' );
		Functions\when( 'get_option' )->alias(
			static function ( string $name, $fallback = false ) use ( $option, $allowed ) {
				return $option === $name ? array( 'canonical_allowed_params' => $allowed ) : $fallback;
			}
		);
		$registry = new SettingsRegistry( static fn(): bool => true );
		$registry->add_schema( new GeneralTab() );

		return new CanonicalParams( new SettingsRepository( $registry, null, static fn() => null ) );
	}

	public function test_parameters_not_allowed_are_removed_and_named(): void {
		$result = $this->params( array( 'utm_campaign' ) )->clean( 'https://lumen.com/p?utm_campaign=x&ref=y' );

		$this->assertSame( 'https://lumen.com/p?utm_campaign=x', $result['url'] );
		$this->assertSame( array( 'ref' ), $result['removed'] );
	}

	public function test_default_removes_every_parameter_and_keeps_the_fragment(): void {
		$result = $this->params( array() )->clean( 'https://lumen.com/p?a=1&b=2&a=3#top' );

		$this->assertSame( 'https://lumen.com/p#top', $result['url'] );
		$this->assertSame( array( 'a', 'b' ), $result['removed'] );
	}

	public function test_url_without_query_is_unchanged(): void {
		$result = ( new CanonicalParams() )->clean( 'https://lumen.com/p' );

		$this->assertSame( 'https://lumen.com/p', $result['url'] );
		$this->assertSame( array(), $result['removed'] );
	}

	public function test_filter_adds_allowed_parameters_case_insensitively(): void {
		Filters\expectApplied( 'eorb_canonical_allowed_params' )->once()->andReturnUsing(
			static fn( array $params ): array => array_merge( $params, array( 'Page' ) )
		);

		$result = $this->params( array( 'utm_source' ) )->clean( 'https://lumen.com/p?page=2&utm_source=n&x=1' );

		$this->assertSame( 'https://lumen.com/p?page=2&utm_source=n', $result['url'] );
		$this->assertSame( array( 'x' ), $result['removed'] );
	}
}
