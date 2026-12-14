<?php
/**
 * `eorb_settings_agents` (settings-schema.md §12b) and the kill switch (EO-AGT-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Agents;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON to agents, never as HTML.

/**
 * Read straight from the option on every call, so a change (Turn off agent access) applies from
 * the very next request (TC-AGT-011d). Values that no longer validate read as the defaults.
 */
class AgentsSettings {

	public const OPTION   = 'eorb_settings_agents';
	public const CONSTANT = 'EORB_AGENTS_DISABLE';

	/**
	 * Abilities and whether each is on by default (agents.md §2).
	 */
	public const ABILITY_DEFAULTS = array(
		'list-tasks'        => true,
		'get-task'          => true,
		'create-task'       => true,
		'draft-content'     => true,
		'add-comment'       => true,
		'submit-for-review' => true,
		'run-checks'        => true,
		'get-report'        => true,
		'approve-task'      => false,
		'publish-task'      => false,
	);

	/**
	 * Abilities that need `confirm: true` to switch on (EO-AGT-008).
	 */
	public const CONFIRMED = array( 'approve-task', 'publish-task' );

	/**
	 * Limits: key => [default, min, max] (EO-AGT-010).
	 */
	public const LIMITS = array(
		'calls_per_min'      => array( 60, 10, 600 ),
		'writes_per_hour'    => array( 100, 10, 1000 ),
		'site_calls_per_min' => array( 300, 50, 3000 ),
		'creates_per_hour'   => array( 20, 1, 200 ),
	);

	/**
	 * The rows of "What agents can do" (EO-AGT-008): key => [plain name, sentence, abilities].
	 * "Find and read tasks" switches `list-tasks` and `get-task` together.
	 *
	 * @return array<string, array{0: string, 1: string, 2: list<string>}>
	 */
	public static function rows(): array {
		return array(
			'read'    => array( __( 'Find and read tasks', 'editorialorbit' ), __( 'Search tasks and read their details, brief and content.', 'editorialorbit' ), array( 'list-tasks', 'get-task' ) ),
			'create'  => array( __( 'Create tasks', 'editorialorbit' ), __( 'Add tasks the way + New › Task does.', 'editorialorbit' ), array( 'create-task' ) ),
			'draft'   => array( __( 'Write drafts', 'editorialorbit' ), __( 'Write into the editor as a new version, or as suggestions once a task is in review.', 'editorialorbit' ), array( 'draft-content' ) ),
			'comment' => array( __( 'Add comments', 'editorialorbit' ), __( 'Comment on tasks, marked "by agent".', 'editorialorbit' ), array( 'add-comment' ) ),
			'submit'  => array( __( 'Submit for review', 'editorialorbit' ), __( 'Send a finished draft to its reviewers.', 'editorialorbit' ), array( 'submit-for-review' ) ),
			'checks'  => array( __( 'Run checks', 'editorialorbit' ), __( 'Run the approval check, brand rules and readiness checks.', 'editorialorbit' ), array( 'run-checks' ) ),
			'reports' => array( __( 'Read reports', 'editorialorbit' ), __( 'Read the figures Reports shows the person.', 'editorialorbit' ), array( 'get-report' ) ),
			'approve' => array( __( 'Approve tasks', 'editorialorbit' ), __( 'Approve for people who can approve. Off unless you switch it on.', 'editorialorbit' ), array( 'approve-task' ) ),
			'publish' => array( __( 'Schedule and publish', 'editorialorbit' ), __( 'Schedule or publish for people who can publish. Off unless you switch it on.', 'editorialorbit' ), array( 'publish-task' ) ),
		);
	}

	/**
	 * The stored option.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Whether `EORB_AGENTS_DISABLE` turns agent access off (read-only switch).
	 */
	public function disabled_by_constant(): bool {
		return defined( self::CONSTANT ) && (bool) constant( self::CONSTANT );
	}

	/**
	 * Whether the kill switch is on: every agent call is refused (`403 eorb_agents_off`).
	 */
	public function is_off(): bool {
		if ( $this->disabled_by_constant() ) {
			return true;
		}
		$stored = $this->stored();

		return array_key_exists( 'enabled', $stored ) && false === $stored['enabled'];
	}

	/**
	 * Ability switches for the site.
	 *
	 * @return array<string, bool>
	 */
	public function abilities(): array {
		$stored = $this->stored();
		try {
			return isset( $stored['abilities'] ) ? self::valid_abilities( $stored['abilities'] ) : self::ABILITY_DEFAULTS;
		} catch ( InvalidArgumentException $error ) {
			return self::ABILITY_DEFAULTS;
		}
	}

	/**
	 * Whether the site lets agents use an ability.
	 *
	 * @param string $ability Ability name.
	 */
	public function ability_on( string $ability ): bool {
		return ! empty( $this->abilities()[ $ability ] );
	}

	/**
	 * Sign-in methods.
	 *
	 * @return array{app_passwords: bool, oauth: bool}
	 */
	public function auth(): array {
		$stored = $this->stored();
		try {
			return isset( $stored['auth'] ) ? self::valid_auth( $stored['auth'] ) : self::default_auth();
		} catch ( InvalidArgumentException $error ) {
			return self::default_auth();
		}
	}

	/**
	 * Limits.
	 *
	 * @return array<string, int>
	 */
	public function limits(): array {
		$stored = $this->stored();
		try {
			return isset( $stored['limits'] ) ? self::valid_limits( $stored['limits'] ) : self::default_limits();
		} catch ( InvalidArgumentException $error ) {
			return self::default_limits();
		}
	}

	/**
	 * Origins of browser-based MCP apps allowed to call.
	 *
	 * @return list<string>
	 */
	public function allowed_origins(): array {
		$stored  = $this->stored();
		$origins = isset( $stored['allowed_origins'] ) && is_array( $stored['allowed_origins'] ) ? $stored['allowed_origins'] : array();

		return array_values( array_filter( array_map( 'strval', $origins ), static fn( string $o ): bool => 1 === preg_match( self::ORIGIN_PATTERN, $o ) ) );
	}

	public const ORIGIN_PATTERN = '#^https://[a-z0-9.-]+(:\d{1,5})?$#i';

	/**
	 * Default sign-in methods.
	 *
	 * @return array{app_passwords: bool, oauth: bool}
	 */
	public static function default_auth(): array {
		return array(
			'app_passwords' => true,
			'oauth'         => true,
		);
	}

	/**
	 * Default limits.
	 *
	 * @return array<string, int>
	 */
	public static function default_limits(): array {
		return array_map( static fn( array $row ): int => $row[0], self::LIMITS );
	}

	/**
	 * Validate ability switches; keys left out keep their default.
	 *
	 * @param mixed $value Submitted.
	 * @return array<string, bool>
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function valid_abilities( $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( esc_html__( 'Choose what agents can do.', 'editorialorbit' ) );
		}
		$out = self::ABILITY_DEFAULTS;
		foreach ( $value as $key => $on ) {
			if ( ! array_key_exists( (string) $key, self::ABILITY_DEFAULTS ) || ! is_bool( $on ) ) {
				throw new InvalidArgumentException( esc_html__( 'Choose on or off for each thing agents can do.', 'editorialorbit' ) );
			}
			$out[ (string) $key ] = $on;
		}

		return $out;
	}

	/**
	 * Validate sign-in methods.
	 *
	 * @param mixed $value Submitted.
	 * @return array{app_passwords: bool, oauth: bool}
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function valid_auth( $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( esc_html__( 'Choose how agents sign in.', 'editorialorbit' ) );
		}
		$out = self::default_auth();
		foreach ( array( 'app_passwords', 'oauth' ) as $key ) {
			if ( array_key_exists( $key, $value ) ) {
				if ( ! is_bool( $value[ $key ] ) ) {
					throw new InvalidArgumentException( esc_html__( 'Choose on or off.', 'editorialorbit' ) );
				}
				$out[ $key ] = $value[ $key ];
			}
		}

		return $out;
	}

	/**
	 * Validate limits; each in its range.
	 *
	 * @param mixed $value Submitted.
	 * @return array<string, int>
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function valid_limits( $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( esc_html__( 'Enter the limits.', 'editorialorbit' ) );
		}
		$out = self::default_limits();
		foreach ( self::LIMITS as $key => [ , $min, $max ] ) {
			if ( ! array_key_exists( $key, $value ) ) {
				continue;
			}
			$number = $value[ $key ];
			if ( is_string( $number ) && 1 === preg_match( '/^\d+$/', $number ) ) {
				$number = (int) $number;
			}
			if ( ! is_int( $number ) || $number < $min || $number > $max ) {
				/* translators: 1: smallest number, 2: largest number. */
				throw new InvalidArgumentException( esc_html( sprintf( __( 'Enter a whole number from %1$d to %2$d.', 'editorialorbit' ), $min, $max ) ) );
			}
			$out[ $key ] = $number;
		}

		return $out;
	}
}
