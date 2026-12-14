<?php
/**
 * The contract every core area and module implements to join the plugin.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Lifecycle: register() for every provider first, then boot() for every provider.
 * activate() and deactivate() run from the plugin's activation and deactivation hooks.
 */
interface ServiceProvider {

	/**
	 * Put services into the container. No hooks and no side effects here.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void;

	/**
	 * Add hooks. Runs after every provider has registered.
	 */
	public function boot(): void;

	/**
	 * Install what this area needs: tables, capabilities, default options, scheduled jobs.
	 * Must be safe to run more than once.
	 */
	public function activate(): void;

	/**
	 * Undo runtime state on deactivation (recurring jobs, rewrite rules). Never deletes data.
	 */
	public function deactivate(): void;
}
