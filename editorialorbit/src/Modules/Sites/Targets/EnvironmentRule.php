<?php
/**
 * Staging never publishes to production, main-site side (M2-T53, EO-HUB-019, R59a).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Targets;

use Closure;
use EditorialOrbit\Modules\Sites\Site;

defined( 'ABSPATH' ) || exit;

/**
 * A main site whose environment isn't `production` sends nothing to a site whose environment is
 * `production`: the site's own report wins over the Add site choice (TC-HUB-019j), and the Add
 * site choice counts for an older connector that reports none (TC-HUB-019h). Only
 * `EORB_ALLOW_STAGING_TO_PRODUCTION` in this site's wp-config lets the push go, and then the
 * site must allow it too (TC-HUB-019e, 019f). Both sides check: a modified main site is still
 * refused by the site's Verifier (R353).
 */
class EnvironmentRule {

	/**
	 * Build the rule.
	 *
	 * @param Closure $environment Returns this site's environment.
	 * @phpstan-param Closure(): string $environment
	 */
	public function __construct( private Closure $environment ) {
	}

	/**
	 * This main site's environment.
	 */
	public function master_environment(): string {
		return ( $this->environment )();
	}

	/**
	 * Whether a push to this site is held back here.
	 *
	 * @param Site $site Site.
	 */
	public function blocks( Site $site ): bool {
		if ( $site->is_local || 'production' === $this->master_environment() || 'production' !== $site->effective_environment() ) {
			return false;
		}

		return ! ( defined( 'EORB_ALLOW_STAGING_TO_PRODUCTION' ) && true === constant( 'EORB_ALLOW_STAGING_TO_PRODUCTION' ) );
	}
}
