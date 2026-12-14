<?php
/**
 * Library and protocol versions (connector-protocol.md §9).
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore;

defined( 'ABSPATH' ) || exit;

/**
 * `VERSION` is the library's SemVer, reported in health as `connector_core_version` and compared
 * with the main site's `min_connector_core`. The protocol is an integer each side advertises as
 * `{min, max}`; the pair uses the highest common one (v1 at launch).
 */
final class Version {

	public const VERSION = '1.0.0';

	public const PROTOCOL_MIN = 1;
	public const PROTOCOL_MAX = 1;
}
