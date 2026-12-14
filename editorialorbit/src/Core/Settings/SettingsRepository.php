<?php
/**
 * Reads and writes the `eorb_settings_<tab>` options.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Settings;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Security\Crypto;
use EditorialOrbit\Core\Security\SecretUnavailable;
use EditorialOrbit\Core\Security\Secrets;
use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST inline errors); the screens escape them where they show them.

/**
 * Every settings read goes **wp-config constant → saved value → default** (settings-schema.md,
 * SET rule 3). A save validates every submitted field, stores nothing if one fails, writes only
 * its own tab's option (SET rule 4), fires `eorb_settings_saved` and logs `settings.saved` with
 * the changed keys only, never values (EO-SET-001, security.md §2).
 *
 * Saving merges: fields left out of a save keep their stored value.
 *
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class SettingsRepository {

	/**
	 * Tabs and their schemas.
	 *
	 * @var SettingsRegistry
	 */
	private SettingsRegistry $registry;

	/**
	 * Activity log, when available.
	 *
	 * @var ActivityLogger|null
	 */
	private ?ActivityLogger $activity;

	/**
	 * `fn( string $name ): bool|null` reads a constant (null = not defined). Tests swap it.
	 *
	 * @var Closure
	 */
	private Closure $constant;

	/**
	 * Build the repository.
	 *
	 * @param SettingsRegistry    $registry Tabs and schemas.
	 * @param ActivityLogger|null $activity Activity log.
	 * @param Closure|null        $constant `fn( string $name ): mixed` returning null when undefined.
	 */
	public function __construct( SettingsRegistry $registry, ?ActivityLogger $activity = null, ?Closure $constant = null ) {
		$this->registry = $registry;
		$this->activity = $activity;
		$this->constant = $constant ?? static fn( string $name ) => defined( $name ) ? constant( $name ) : null;
	}

	/**
	 * One effective value; null for an unknown tab or key.
	 *
	 * @param string $tab Tab key.
	 * @param string $key Field key.
	 * @return mixed
	 */
	public function get( string $tab, string $key ) {
		$fields = $this->registry->fields( $tab );
		if ( ! isset( $fields[ $key ] ) ) {
			return null;
		}

		return $this->effective( $key, $fields[ $key ], $this->stored( $tab ) );
	}

	/**
	 * Every effective value of a tab.
	 *
	 * @param string $tab Tab key.
	 * @return array<string, mixed>
	 */
	public function all( string $tab ): array {
		$stored = $this->stored( $tab );
		$values = array();
		foreach ( $this->registry->fields( $tab ) as $key => $spec ) {
			if ( 'secret' === $spec['type'] ) {
				continue; // Write-only: never read back (security.md §2).
			}
			$values[ $key ] = $this->effective( $key, $spec, $stored );
		}

		return $values;
	}

	/**
	 * The secrets resolver, sharing this repository's constant reader.
	 */
	public function secrets_service(): Secrets {
		return new Secrets( new Crypto( $this->constant ), $this->constant );
	}

	/**
	 * Secret fields, masked: key => `{set, last4, locked, unavailable}` (EO-STO-003).
	 *
	 * @param string $tab Tab key.
	 * @return array<string, array{set: bool, last4: string, locked: bool, unavailable: bool}>
	 */
	public function secrets( string $tab ): array {
		$stored  = $this->stored( $tab );
		$service = $this->secrets_service();
		$masked  = array();
		foreach ( $this->registry->fields( $tab ) as $key => $spec ) {
			if ( 'secret' === $spec['type'] ) {
				$masked[ $key ] = $service->mask( is_string( $stored[ $key ] ?? null ) ? $stored[ $key ] : '', $spec['constant'] ?? null );
			}
		}

		return $masked;
	}

	/**
	 * One secret in plain text: constant → decrypted saved value → empty.
	 *
	 * @param string $tab Tab key.
	 * @param string $key Field key.
	 * @throws SecretUnavailable When the saved value can't be decrypted.
	 */
	public function secret( string $tab, string $key ): string {
		$spec   = $this->registry->fields( $tab )[ $key ] ?? null;
		$stored = $this->stored( $tab )[ $key ] ?? '';
		if ( null === $spec || 'secret' !== $spec['type'] ) {
			return '';
		}

		return $this->secrets_service()->resolve( is_string( $stored ) ? $stored : '', $spec['constant'] ?? null );
	}

	/**
	 * Fields set by a wp-config constant: key => constant name.
	 *
	 * @param string $tab Tab key.
	 * @return array<string, string>
	 */
	public function locked( string $tab ): array {
		$locked = array();
		foreach ( $this->registry->fields( $tab ) as $key => $spec ) {
			if ( isset( $spec['constant'] ) && null !== ( $this->constant )( $spec['constant'] ) ) {
				$locked[ $key ] = $spec['constant'];
			}
		}

		return $locked;
	}

	/**
	 * Validate and store submitted values.
	 *
	 * @param string              $tab     Tab key.
	 * @param array<mixed, mixed> $values  Submitted values.
	 * @param int                 $user_id Who saves.
	 * @return list<string> Changed keys.
	 * @throws RestError `400 rest_invalid_param` with `data.params`; `409 eorb_locked_by_constant` with `data.keys`.
	 */
	public function save( string $tab, array $values, int $user_id ): array {
		$fields  = $this->registry->fields( $tab );
		$current = $this->all( $tab );
		$locked  = $this->locked( $tab );
		$errors  = array();
		$clean   = array();
		$blocked = array();
		$secrets = array();

		foreach ( $values as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $fields[ $key ] ) ) {
				$errors[ $key ] = __( 'This isn\'t a setting on this tab.', 'editorialorbit' );
				continue;
			}
			$spec = $fields[ $key ];

			if ( 'secret' === $spec['type'] ) {
				// Write-only: empty or left out keeps the saved value; a constant wins (EO-STO-002, EO-STO-003).
				if ( null === $value || '' === $value || isset( $locked[ $key ] ) ) {
					continue;
				}
				try {
					$secrets[ $key ] = $this->encrypt_secret( $spec, $value );
				} catch ( InvalidArgumentException $error ) {
					$errors[ $key ] = $error->getMessage();
				}
				continue;
			}

			try {
				$clean[ $key ] = $this->validate( $spec, $value, $current[ $key ] );
			} catch ( InvalidArgumentException $error ) {
				$errors[ $key ] = $error->getMessage();
				continue;
			}

			if ( isset( $locked[ $key ] ) && $clean[ $key ] !== $current[ $key ] ) {
				$blocked[] = $key;
			}
		}

		if ( array() !== $errors ) {
			throw new RestError(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) ),
				400,
				array( 'params' => $errors )
			);
		}

		if ( array() !== $blocked ) {
			throw new RestError(
				'eorb_locked_by_constant',
				__( 'Some of these settings are set in wp-config.php and can\'t be changed here.', 'editorialorbit' ),
				409,
				array( 'keys' => $blocked )
			);
		}

		$changed = array();
		foreach ( $clean as $key => $value ) {
			if ( isset( $locked[ $key ] ) ) {
				unset( $clean[ $key ] );
				continue;
			}
			if ( $value !== $current[ $key ] ) {
				$changed[] = $key;
			}
		}

		$changed = array_merge( $changed, array_keys( $secrets ) );

		if ( array() === $changed ) {
			return array();
		}

		update_option( SettingsRegistry::option_name( $tab ), array_merge( $this->stored( $tab ), array_intersect_key( $clean, array_flip( $changed ) ), $secrets ) );

		/**
		 * Fires after a settings tab is saved.
		 *
		 * @param string       $tab          Tab key.
		 * @param list<string> $changed_keys Keys whose value changed.
		 * @param int          $user_id      Who saved.
		 */
		do_action( 'eorb_settings_saved', $tab, $changed, $user_id );

		$this->activity?->log(
			'settings.saved',
			'settings',
			0,
			array(
				'actor_id' => $user_id,
				'meta'     => array(
					'tab'          => $tab,
					'changed_keys' => $changed,
				),
			)
		);

		return $changed;
	}

	/**
	 * Validate and encrypt one secret.
	 *
	 * @param array $spec  Field spec.
	 * @param mixed $value Submitted value.
	 * @phpstan-param FieldSpec $spec
	 * @throws InvalidArgumentException With the inline error message.
	 */
	private function encrypt_secret( array $spec, $value ): string {
		$min = $spec['min'] ?? 1;
		$max = $spec['max'] ?? 500;
		if ( ! is_string( $value ) || 1 === preg_match( '/\s/', $value ) || strlen( $value ) < $min || strlen( $value ) > $max ) {
			/* translators: 1: fewest characters, 2: most characters. */
			throw new InvalidArgumentException( sprintf( __( 'Use %1$d to %2$d characters, with no spaces.', 'editorialorbit' ), $min, $max ) );
		}

		$crypto = new Crypto( $this->constant );
		if ( ! $crypto->can_encrypt() ) {
			throw new InvalidArgumentException( __( 'Set unique WordPress salts or EORB_ENCRYPTION_KEY first.', 'editorialorbit' ) );
		}

		return $crypto->encrypt( $value );
	}

	/**
	 * The stored option as an array.
	 *
	 * @param string $tab Tab key.
	 * @return array<string, mixed>
	 */
	private function stored( string $tab ): array {
		$stored = get_option( SettingsRegistry::option_name( $tab ), array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Constant → saved → default.
	 *
	 * @param string               $key    Field key.
	 * @param array                $spec   Field spec.
	 * @param array<string, mixed> $stored Stored option.
	 * @phpstan-param FieldSpec $spec
	 * @return mixed
	 */
	private function effective( string $key, array $spec, array $stored ) {
		$default = $spec['default'] ?? null;
		if ( $default instanceof Closure ) {
			$default = $default();
		}

		if ( isset( $spec['constant'] ) ) {
			$constant = ( $this->constant )( $spec['constant'] );
			if ( null !== $constant ) {
				try {
					return $this->validate( $spec, self::coerce( $spec['type'], $constant ), $default );
				} catch ( InvalidArgumentException $error ) {
					return $default;
				}
			}
		}

		if ( ! array_key_exists( $key, $stored ) ) {
			return $default;
		}

		if ( isset( $spec['normalize'] ) ) {
			return ( $spec['normalize'] )( $stored[ $key ] );
		}

		try {
			return $this->validate( $spec, $stored[ $key ], $default );
		} catch ( InvalidArgumentException $error ) {
			return $default; // A stored value that no longer validates reads as the default.
		}
	}

	/**
	 * Validate one value against its spec.
	 *
	 * @param array $spec    Field spec.
	 * @param mixed $value   Submitted value.
	 * @param mixed $current Current effective value (for merging custom values).
	 * @phpstan-param FieldSpec $spec
	 * @return mixed The clean value.
	 * @throws InvalidArgumentException With the inline error message.
	 */
	private function validate( array $spec, $value, $current ) {
		switch ( $spec['type'] ) {
			case 'bool':
				if ( ! is_bool( $value ) ) {
					throw new InvalidArgumentException( __( 'Choose on or off.', 'editorialorbit' ) );
				}
				return $value;

			case 'int':
				if ( is_string( $value ) && 1 === preg_match( '/^-?\d+$/', $value ) ) {
					$value = (int) $value;
				}
				$min = $spec['min'] ?? PHP_INT_MIN;
				$max = $spec['max'] ?? PHP_INT_MAX;
				if ( ! is_int( $value ) || $value < $min || $value > $max ) {
					/* translators: 1: smallest number, 2: largest number. */
					throw new InvalidArgumentException( sprintf( __( 'Enter a whole number from %1$d to %2$d.', 'editorialorbit' ), $min, $max ) );
				}
				return $value;

			case 'string':
				$min = $spec['min'] ?? 0;
				$max = $spec['max'] ?? 1000;
				if ( ! is_string( $value ) || 1 === preg_match( '/[\r\n]/', $value ) ) {
					throw new InvalidArgumentException( __( 'Enter text on one line.', 'editorialorbit' ) );
				}
				$value  = sanitize_text_field( $value );
				$length = mb_strlen( $value );
				if ( $length < $min || $length > $max ) {
					/* translators: 1: fewest characters, 2: most characters. */
					throw new InvalidArgumentException( sprintf( __( 'Use %1$d to %2$d characters.', 'editorialorbit' ), $min, $max ) );
				}
				return $value;

			case 'email':
				if ( ! is_string( $value ) ) {
					throw new InvalidArgumentException( __( 'Enter an email address, or leave it empty.', 'editorialorbit' ) );
				}
				$value = trim( $value );
				if ( '' !== $value && false === is_email( $value ) ) {
					throw new InvalidArgumentException( __( 'Enter an email address, or leave it empty.', 'editorialorbit' ) );
				}
				return '' === $value ? '' : sanitize_email( $value );

			case 'string_list':
				return self::validate_list( $spec, $value );

			case 'custom':
				if ( ! isset( $spec['validate'] ) ) {
					throw new InvalidArgumentException( __( 'This setting can\'t be changed here.', 'editorialorbit' ) );
				}
				return ( $spec['validate'] )( $value, $current );
		}

		throw new InvalidArgumentException( __( 'This setting can\'t be changed here.', 'editorialorbit' ) );
	}

	/**
	 * A list of unique strings, each matching the pattern.
	 *
	 * @param array $spec  Field spec.
	 * @param mixed $value Submitted value.
	 * @phpstan-param FieldSpec $spec
	 * @return list<string>
	 * @throws InvalidArgumentException With the inline error message.
	 */
	private static function validate_list( array $spec, $value ): array {
		$max = $spec['max_items'] ?? 100;
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > $max ) {
			/* translators: %d: most items. */
			throw new InvalidArgumentException( sprintf( __( 'Add up to %d items.', 'editorialorbit' ), $max ) );
		}

		$clean = array();
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) || ( isset( $spec['pattern'] ) && 1 !== preg_match( $spec['pattern'], $item ) ) ) {
				/* translators: %s: the item that isn't valid. */
				throw new InvalidArgumentException( sprintf( __( '"%s" isn\'t allowed here.', 'editorialorbit' ), is_scalar( $item ) ? (string) $item : '' ) );
			}
			$clean[] = $item;
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Turn a wp-config constant into the field's type.
	 *
	 * @param string $type  Field type.
	 * @param mixed  $value Constant value.
	 * @return mixed
	 */
	private static function coerce( string $type, $value ) {
		if ( 'bool' === $type && ! is_bool( $value ) ) {
			return (bool) filter_var( $value, FILTER_VALIDATE_BOOLEAN );
		}

		return $value;
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
