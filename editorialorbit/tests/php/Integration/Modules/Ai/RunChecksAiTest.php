<?php
/**
 * The `run-checks` ability with `include_ai`: the brand-voice check runs in the same call
 * through the site's AI provider (a mock here) and counts against the AI cap (EO-AGT-006).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Ai;

use EditorialOrbit\Modules\Agents\Abilities\RestBridge;
use EditorialOrbit\Modules\Agents\Abilities\RunChecksAbility;

/**
 * TC-AGT-006b.
 */
final class RunChecksAiTest extends AiTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		foreach ( array( 'ai_usage', 'check_results' ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test set-up.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'eorb_' . $table ) );
		}
		wp_cache_flush();
	}

	/**
	 * Turn AI on with a brand voice.
	 *
	 * @param array<string, mixed> $values More settings.
	 */
	private function voice_on( array $values = array() ): void {
		$this->ai_on( $values );
		$this->assert_status(
			200,
			$this->call(
				'PUT',
				'/ai/brand-voice',
				array(
					'tone'       => array( 'clear' ),
					'guidelines' => 'Plain words.',
				)
			)
		);
	}

	/**
	 * The ability as the agent server builds it.
	 */
	private function ability(): RunChecksAbility {
		return new RunChecksAbility( new RestBridge() );
	}

	/**
	 * The brand-voice result from a run-checks answer.
	 *
	 * @param array<string, mixed> $data Structured result.
	 * @return array<string, mixed>|null
	 */
	private static function brand( array $data ): ?array {
		foreach ( $data['results'] as $result ) {
			if ( 'brand_voice' === $result['check'] ) {
				return $result;
			}
		}

		return null;
	}

	/**
	 * `include_ai` runs the brand check now through the provider, logs `eorb_ai_usage` and
	 * returns the fresh result; with the cap used up it returns the stored result and says the
	 * check didn't run.
	 *
	 * @covers TC-AGT-006b
	 */
	public function test_include_ai_runs_the_brand_check_in_the_same_call(): void {
		$this->voice_on(
			array(
				'cap_type'  => 'cost',
				'cap_value' => 1.0,
			)
		);
		$task = $this->new_task( 'Lumen 3.0' );
		$this->save_text( $task->id, array( 'Awesome sauce, folks. ' . self::words( 60 ) ) );

		// Without include_ai: no provider call, nothing stored yet.
		$plain = $this->ability()->execute( array( 'task' => $task->id ) );
		$this->assertSame( array(), $this->sent, 'No provider call without include_ai.' );
		$this->assertNull( self::brand( $plain->data ) );

		$this->mock(
			200,
			self::claude(
				array(
					'issues' => array(
						array(
							'quote'      => 'Awesome sauce',
							'rule'       => 'Clear, not slangy',
							'suggestion' => 'Useful',
							'severity'   => 'medium',
						),
					),
				)
			)
		);
		$ran = $this->ability()->execute(
			array(
				'task'       => $task->id,
				'include_ai' => true,
			)
		);
		$this->assertCount( 1, $this->sent, 'One provider call in the same request.' );
		$this->assertSame( 1, $this->count_rows( 'ai_usage', 'feature', 'brand_check' ) );
		$brand = self::brand( $ran->data );
		$this->assertNotNull( $brand, (string) wp_json_encode( $ran->data ) );
		$this->assertFalse( $brand['passed'] );
		$this->assertSame( 1, count( $brand['items'] ) );
		$this->assertSame( 'Awesome sauce', $brand['items'][0]['quote'] );
		$this->assertStringContainsString( 'ran just now', $ran->summary );
		$this->assertSame( 0, $this->count_rows( 'check_results', 'status', 'queued' ), 'Nothing is left queued.' );

		// Cap used up: no call; the stored result comes back with a note.
		$this->voice_on(
			array(
				'cap_type'  => 'cost',
				'cap_value' => 0.0001,
			)
		);
		$this->save_text( $task->id, array( 'Changed. ' . self::words( 60 ) ) );
		$calls  = count( $this->sent );
		$capped = $this->ability()->execute(
			array(
				'task'       => $task->id,
				'include_ai' => true,
			)
		);
		$this->assertCount( $calls, $this->sent, 'No provider call once the cap is reached.' );
		$this->assertStringContainsString( 'The brand-voice check didn\'t run: This month\'s AI limit has been reached.', $capped->summary );
		$stored = self::brand( $capped->data );
		$this->assertNotNull( $stored, 'The latest stored result is still returned.' );
		$this->assertSame( 'Awesome sauce', $stored['items'][0]['quote'] );
	}

	/**
	 * `POST /tasks/{id}/checks/brand-voice` with `wait` answers the stored row; without it the
	 * job is queued as before.
	 *
	 * @covers TC-AGT-006b
	 */
	public function test_wait_returns_the_result(): void {
		$this->voice_on();
		$task = $this->new_task( 'Lumen 3.0' );
		$this->save_text( $task->id, array( self::words( 80 ) ) );
		$this->mock( 200, self::claude( array( 'issues' => array() ) ) );

		$now = $this->call( 'POST', '/tasks/' . $task->id . '/checks/brand-voice', array( 'wait' => true ) );
		$this->assert_status( 200, $now );
		$this->assertFalse( $now->get_data()['queued'] );
		$this->assertSame( 'ok', $now->get_data()['check']['status'] );
		$this->assertSame( 'manual', $now->get_data()['check']['trigger'] );

		$this->mock( 500, array( 'error' => array( 'message' => 'Server error' ) ) );
		$this->mock( 500, array( 'error' => array( 'message' => 'Server error' ) ) );
		$this->save_text( $task->id, array( 'Changed. ' . self::words( 80 ) ) );
		$failed = $this->call( 'POST', '/tasks/' . $task->id . '/checks/brand-voice', array( 'wait' => true ) );
		$this->assertSame( 502, $failed->get_status(), (string) wp_json_encode( $failed->get_data() ) );

		$this->assert_status( 202, $this->call( 'POST', '/tasks/' . $task->id . '/checks/brand-voice' ) );
	}
}
