<?php
/**
 * Settings reads (constant → saved → default), validation and saving.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Settings;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Settings\SettingsRegistry;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Settings\Tabs\GeneralTab;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-SET-001, EO-SET-004 and EO-CORE-011 at the service level.
 */
final class SettingsRepositoryTest extends TestCase {

	/**
	 * Options by name.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Defined constants for the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $constants = array();

	protected function set_up(): void {
		parent::set_up();
		$this->options   = array();
		$this->constants = array();

		Functions\stubTranslationFunctions();
		Functions\stubs(
			array(
				'get_bloginfo'           => 'Lumen',
				'wp_specialchars_decode' => static fn( string $text ): string => $text,
				'sanitize_text_field'    => static fn( string $text ): string => trim( $text ),
				'sanitize_email'         => static fn( string $email ): string => $email,
				'is_email'               => static fn( string $email ) => false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false,
			)
		);
		Functions\when( 'get_option' )->alias( fn( string $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
	}

	/**
	 * A repository over the General tab.
	 */
	private function repository(): SettingsRepository {
		$registry = new SettingsRegistry( static fn(): bool => true );
		$registry->add_schema( new GeneralTab() );

		return new SettingsRepository( $registry, null, fn( string $name ) => $this->constants[ $name ] ?? null );
	}

	/**
	 * Defaults when nothing is saved.
	 *
	 * @covers TC-SET-004
	 */
	public function test_defaults(): void {
		$values = $this->repository()->all( 'general' );

		$this->assertSame( 'Lumen', $values['email_sender_name'] );
		$this->assertSame( 5, $values['email_grouping_minutes'] );
		$this->assertSame( 10, $values['editor_version_interval_minutes'] );
		$this->assertFalse( $values['color_scheme_default'] );
		$this->assertCount( 24, $values['notifications'] ); // `sent_back` shares the `changes_requested` row (R94).
		$this->assertTrue( $values['notifications']['gate_overridden']['email'] );
	}

	/**
	 * A wp-config constant wins, shows as locked and can't be changed through a save.
	 *
	 * @covers TC-CORE-011
	 */
	public function test_constant_locks_field(): void {
		$this->constants['EORB_DELETE_DATA_ON_UNINSTALL'] = true;
		$this->options['eorb_settings_general']           = array( 'delete_data_on_uninstall' => false );
		$repository                                       = $this->repository();

		$this->assertTrue( $repository->get( 'general', 'delete_data_on_uninstall' ) );
		$this->assertSame( array( 'delete_data_on_uninstall' => 'EORB_DELETE_DATA_ON_UNINSTALL' ), $repository->locked( 'general' ) );

		try {
			$repository->save( 'general', array( 'delete_data_on_uninstall' => false ), 1 );
			$this->fail( 'Expected 409.' );
		} catch ( RestError $error ) {
			$this->assertSame( 'eorb_locked_by_constant', $error->error_code() );
			$this->assertSame( 409, $error->status() );
		}
	}

	/**
	 * `require_campaign` saves and reads like any other field (no tier, ADR-024).
	 */
	public function test_require_campaign_is_saved(): void {
		$this->assertFalse( $this->repository()->get( 'general', 'require_campaign' ) );

		Actions\expectDone( 'eorb_settings_saved' )->once()->with( 'general', array( 'require_campaign' ), 1 );
		$this->assertSame( array( 'require_campaign' ), $this->repository()->save( 'general', array( 'require_campaign' => true ), 1 ) );
		$this->assertTrue( $this->repository()->get( 'general', 'require_campaign' ) );
	}

	/**
	 * Every invalid field is reported; nothing is stored.
	 *
	 * @covers TC-SET-001g
	 */
	public function test_invalid_values(): void {
		try {
			$this->repository()->save(
				'general',
				array(
					'email_sender_name'               => "Two\nlines",
					'email_reply_to'                  => 'nope',
					'editor_version_interval_minutes' => 0,
					'color_scheme_default'            => 'yes',
					'canonical_allowed_params'        => array_fill( 0, 31, 'a' ),
					'notifications'                   => array( 'gate_overridden' => array( 'email' => false ) ),
					'not_a_setting'                   => array(),
				),
				1
			);
			$this->fail( 'Expected 400.' );
		} catch ( RestError $error ) {
			$this->assertSame( 'rest_invalid_param', $error->error_code() );
			$this->assertSame(
				'Invalid parameter(s): email_sender_name, email_reply_to, editor_version_interval_minutes, color_scheme_default, canonical_allowed_params, notifications, not_a_setting',
				$error->getMessage()
			);
		}
		$this->assertSame( array(), $this->options );
	}

	/**
	 * A stored value that no longer validates reads as the default.
	 */
	public function test_bad_stored_value_reads_default(): void {
		$this->options['eorb_settings_general'] = array(
			'email_grouping_minutes' => 500,
			'notifications'          => array(
				'approved'        => array( 'email' => false ),
				'gate_overridden' => array( 'email' => false ),
				'gone_event'      => array( 'email' => true ),
			),
		);
		$values                                 = $this->repository()->all( 'general' );

		$this->assertSame( 5, $values['email_grouping_minutes'] );
		$this->assertFalse( $values['notifications']['approved']['email'] );
		$this->assertTrue( $values['notifications']['gate_overridden']['email'] );
		$this->assertArrayNotHasKey( 'gone_event', $values['notifications'] );
	}
}
