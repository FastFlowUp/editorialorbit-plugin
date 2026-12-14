<?php
/**
 * One switchable module: key, provider class, dependencies, default.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Modules;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * An immutable row of the Module switches table (ADR-006, overview.md §2.1).
 *
 * Every module is part of the one plugin (ADR-024): there are no tiers. The provider is a
 * class name string, so the table can list modules whose code arrives in a later
 * milestone: the loader checks the class exists before use.
 */
final class ModuleDefinition {

	/**
	 * Module keys: lower case, digits and underscores, starting with a letter.
	 */
	private const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

	/**
	 * Module key, as stored in `eorb_modules`.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Fully qualified service provider class, or null when not built yet.
	 *
	 * @var string|null
	 */
	private ?string $provider;

	/**
	 * Keys this module needs on.
	 *
	 * @var array<int, string>
	 */
	private array $depends_on;

	/**
	 * Whether the module is on by default.
	 *
	 * @var bool
	 */
	private bool $default_on;

	/**
	 * Build a definition. Use define().
	 *
	 * @param string             $key        Module key.
	 * @param string|null        $provider   Service provider class.
	 * @param array<int, string> $depends_on Keys this module needs on.
	 * @param bool               $default_on On by default.
	 * @throws InvalidArgumentException On a bad key or dependency.
	 */
	private function __construct( string $key, ?string $provider, array $depends_on, bool $default_on ) {
		if ( 1 !== preg_match( self::KEY_PATTERN, $key ) || ModuleRegistry::CORE === $key ) {
			throw new InvalidArgumentException( sprintf( 'Invalid module key "%s".', esc_html( $key ) ) );
		}

		foreach ( $depends_on as $dependency ) {
			if ( 1 !== preg_match( self::KEY_PATTERN, $dependency ) || $dependency === $key ) {
				throw new InvalidArgumentException( sprintf( 'Invalid dependency "%1$s" for module "%2$s".', esc_html( $dependency ), esc_html( $key ) ) );
			}
		}

		$this->key        = $key;
		$this->provider   = ( null === $provider || '' === $provider ) ? null : ltrim( $provider, '\\' );
		$this->depends_on = array_values( array_unique( $depends_on ) );
		$this->default_on = $default_on;
	}

	/**
	 * A module.
	 *
	 * For a key the Module switches table already lists without a provider, only the
	 * provider is taken; the table's dependencies and default stay (ModuleRegistry::add()).
	 *
	 * @param string             $key        Module key.
	 * @param string|null        $provider   Service provider class.
	 * @param array<int, string> $depends_on Keys this module needs on.
	 * @param bool               $default_on On by default.
	 */
	public static function define( string $key, ?string $provider, array $depends_on = array(), bool $default_on = true ): self {
		return new self( $key, $provider, $depends_on, $default_on );
	}

	/**
	 * The same definition with another provider class.
	 *
	 * @param string $provider Service provider class.
	 */
	public function with_provider( string $provider ): self {
		return new self( $this->key, $provider, $this->depends_on, $this->default_on );
	}

	/**
	 * Module key.
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * Service provider class, or null when the module isn't built yet.
	 */
	public function provider(): ?string {
		return $this->provider;
	}

	/**
	 * Keys this module needs on.
	 *
	 * @return array<int, string>
	 */
	public function depends_on(): array {
		return $this->depends_on;
	}

	/**
	 * Whether the module is on by default.
	 */
	public function default_on(): bool {
		return $this->default_on;
	}
}
