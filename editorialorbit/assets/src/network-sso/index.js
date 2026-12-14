/**
 * Network Admin › EditorialOrbit › Single sign-on (EO-SSO-017, R55b; M6-T37).
 *
 * The site screen's views (list, setup wizard `&action=setup&step=1…5`, connection page
 * `&connection={id}`, test sign-in) on the network's connections, plus "Sites can use their
 * own provider". Mounted by `Modules\Sso\Network\NetworkAdminPage`.
 */
import { useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Page, PageHeader } from '@editorialorbit/ui';
import { mount } from '@editorialorbit/ui/wp';
import { readBoot, shortcutsOn } from '../common/boot';
import { createApi } from '../settings/api';
import { SettingsContext } from '../settings/context';
import SsoSection from '../settings-sso/SsoSection';
import { readContext, readView } from '../settings-sso/sso-utils';
import { createNetworkApi } from './network-api';
import { NetworkRules } from './NetworkRules';
import '../settings/settings.scss';

/**
 * The page.
 *
 * @param {Object} props
 * @param {Object} props.boot Boot data.
 */
function NetworkSso( { boot } ) {
	const siteApi = useMemo( () => createApi( boot ), [ boot ] );
	const api = useMemo( () => createNetworkApi( siteApi ), [ siteApi ] );
	const context = useMemo(
		() => ( { boot, api, setForm: () => {} } ),
		[ boot, api ]
	);
	const settings = readContext( window.eorbSsoSettings );
	const onList = readView( window.location.search ).name === 'list';

	return (
		<SettingsContext.Provider value={ context }>
			<Page width="form" className="eo-network-sso">
				<PageHeader
					variant="settings"
					title={ __( 'Single sign-on', 'editorialorbit' ) }
					description={ __(
						'One sign-in provider for every site on this network.',
						'editorialorbit'
					) }
				/>
				<SsoSection />
				{ onList && ! settings.disabledByConstant && (
					<NetworkRules
						api={ siteApi }
						initial={ settings.network.allowSiteOverride }
					/>
				) }
			</Page>
		</SettingsContext.Provider>
	);
}

const boot = readBoot();

mount( '#eo-app', <NetworkSso boot={ boot } />, {
	shortcutsEnabled: shortcutsOn( boot ),
} );
