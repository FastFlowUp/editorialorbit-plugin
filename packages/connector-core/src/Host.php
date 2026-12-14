<?php
/**
 * What the bundling plugin tells connector-core when it boots.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * The Connector plugin boots with `plugin = editorialorbit-connector`, capability
 * `manage_options` and `owns_previews = true` (it registers the `eorb-preview` status and the
 * signed preview page itself). Pro, as a destination, passes `editorialorbit-pro`,
 * `eorb_manage_integrations`, and `owns_previews = false` because the free plugin already
 * registers the status and renders preview copies (EO-WF-034).
 */
final class Host {

	public const CONNECTOR = 'editorialorbit-connector';
	public const PRO       = 'editorialorbit-pro';

	/**
	 * Bundling plugin's slug.
	 *
	 * @var string
	 */
	public readonly string $plugin;

	/**
	 * Bundling plugin's version.
	 *
	 * @var string
	 */
	public readonly string $plugin_version;

	/**
	 * Capability for the site's own pairing routes and screen.
	 *
	 * @var string
	 */
	public readonly string $capability;

	/**
	 * Whether connector-core registers `eorb-preview` and renders signed preview links.
	 *
	 * @var bool
	 */
	public readonly bool $owns_previews;

	/**
	 * Whether the site runs EditorialOrbit Workflows (health `workflows_on`).
	 *
	 * @var Closure(): bool
	 */
	public readonly Closure $workflows_on;

	/**
	 * Describe the host.
	 *
	 * @param string       $plugin         Slug.
	 * @param string       $plugin_version Version.
	 * @param string       $capability     Capability.
	 * @param bool         $owns_previews  Whether connector-core owns preview rendering.
	 * @param Closure|null $workflows_on   Returns whether Workflows is on; false when null.
	 * @phpstan-param (Closure(): bool)|null $workflows_on
	 */
	public function __construct( string $plugin, string $plugin_version, string $capability, bool $owns_previews, ?Closure $workflows_on = null ) {
		$this->plugin         = $plugin;
		$this->plugin_version = $plugin_version;
		$this->capability     = $capability;
		$this->owns_previews  = $owns_previews;
		$this->workflows_on   = $workflows_on ?? static fn(): bool => false;
	}
}
