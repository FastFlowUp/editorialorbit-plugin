<?php
/**
 * `wp editorialorbit modules list|enable|disable` (EO-CORE-002, EO-CORE-003, EO-SET-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Cli;

use EditorialOrbit\Core\Modules\DependencyResolver;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Settings\ModuleSwitcher;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Lists modules and switches them on or off on the current site (use --url on multisite).
 * The same rules as Settings › Modules apply; a module's data is kept when it is turned off.
 */
final class ModulesCommand extends Command {

	/**
	 * Switching logic, shared with REST.
	 *
	 * @var ModuleSwitcher
	 */
	private ModuleSwitcher $switcher;

	/**
	 * Dependency logic.
	 *
	 * @var DependencyResolver
	 */
	private DependencyResolver $resolver;

	/**
	 * Build the command.
	 *
	 * @param ModuleSwitcher     $switcher Switching logic.
	 * @param DependencyResolver $resolver Dependency logic.
	 */
	public function __construct( ModuleSwitcher $switcher, DependencyResolver $resolver ) {
		$this->switcher = $switcher;
		$this->resolver = $resolver;
	}

	/**
	 * List every module with its switch, whether it loads, and its dependencies.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit modules list
	 *
	 * @subcommand list
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function list_( array $args, array $assoc_args ): void {
		unset( $args );

		$switches  = $this->switcher->switches();
		$effective = $this->switcher->effective( $switches );
		$items     = array();

		foreach ( $this->switcher->registry()->all() as $key => $definition ) {
			$items[] = array(
				'key'        => $key,
				'enabled'    => ! empty( $switches[ $key ] ) ? 'on' : 'off',
				'effective'  => in_array( $key, $effective, true ) ? 'yes' : 'no',
				'depends'    => implode( ', ', $this->resolver->dependencies( $key ) ),
				'dependants' => implode( ', ', $this->resolver->dependants( $key ) ),
				'locked'     => (string) $this->switcher->lock( $key ),
			);
		}

		$this->print_items( $assoc_args, $items, array( 'key', 'enabled', 'effective', 'depends', 'dependants', 'locked' ) );
	}

	/**
	 * Turn modules on. Modules they need are turned on too.
	 *
	 * ## OPTIONS
	 *
	 * <key>...
	 * : Module keys, e.g. briefs.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit modules enable briefs
	 *
	 * @param array<int, string>   $args       Module keys.
	 * @param array<string, mixed> $assoc_args Flags (none).
	 */
	public function enable( array $args, array $assoc_args ): void {
		$this->switch_to( $args, true, $assoc_args );
	}

	/**
	 * Turn modules off. Modules that need them turn off too, after you confirm. Data is kept.
	 *
	 * ## OPTIONS
	 *
	 * <key>...
	 * : Module keys, e.g. plan.
	 *
	 * [--yes]
	 * : Turn off modules that need these without asking.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit modules disable briefs
	 *     wp editorialorbit modules disable plan --yes
	 *
	 * @param array<int, string>   $args       Module keys.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function disable( array $args, array $assoc_args ): void {
		$this->switch_to( $args, false, $assoc_args );
	}

	/**
	 * Apply a change and report it.
	 *
	 * @param array<int, string>   $keys       Module keys.
	 * @param bool                 $on         New state.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	private function switch_to( array $keys, bool $on, array $assoc_args ): void {
		$requested = array_fill_keys( array_map( 'strtolower', $keys ), $on );

		try {
			$change = $this->attempt( $requested, false );
		} catch ( RestError $e ) {
			if ( 'eorb_confirm_required' !== $e->error_code() ) {
				$this->fail( $e->getMessage() );
				return;
			}

			WP_CLI::confirm( $e->getMessage(), $assoc_args );

			try {
				$change = $this->attempt( $requested, true );
			} catch ( RestError $retry ) {
				$this->fail( $retry->getMessage() );
				return;
			}
		}

		if ( array() === $change['added'] && array() === $change['removed'] ) {
			$this->success( 'Nothing to change.' );
			return;
		}

		$lines = array();
		if ( array() !== $change['added'] ) {
			$lines[] = 'Turned on: ' . implode( ', ', $change['added'] ) . '.';
		}
		if ( array() !== $change['removed'] ) {
			$lines[] = 'Turned off: ' . implode( ', ', $change['removed'] ) . '. Their data is kept.';
		}

		$this->success( implode( ' ', $lines ) );
	}

	/**
	 * Run the switcher as the current WP-CLI user (`--user`), source `cli`.
	 *
	 * @param array<string, bool> $requested Key => on.
	 * @param bool                $confirm   Whether dependants may turn off too.
	 * @return array{added: array<int, string>, removed: array<int, string>}
	 * @throws RestError When the change is refused.
	 */
	private function attempt( array $requested, bool $confirm ): array {
		return $this->switcher->change( $requested, $confirm, get_current_user_id(), ModuleSwitcher::SOURCE_CLI );
	}
}
