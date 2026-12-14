<?php
/**
 * This site's SAML metadata (EO-SSO-001, EO-SSO-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Saml;

use EditorialOrbit\Modules\Sso\Connections\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * Entity ID, ACS (HTTP-POST), SLO (HTTP-Redirect), NameID format and the site's certificates:
 * both the current and the next one while a new certificate is being rolled out.
 */
final class SpMetadata {

	/**
	 * The metadata XML.
	 *
	 * @param Connection $connection Connection with a current SP certificate.
	 */
	public static function xml( Connection $connection ): string {
		$settings = SamlSettingsFactory::for_metadata( $connection );

		return (string) $settings->getSPMetadata( true, null, 86400 * 7 );
	}
}
