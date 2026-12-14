/**
 * Settings › Admin › Single sign-on (SCR-SSO-01, SCR-SSO-02; M6-T15, M6-T16, M6-T20).
 *
 * One section with four views chosen by the URL, all on `page=eorb-settings&tab=sso`:
 * - the list (sign-in providers, Sign-in rules, the Automatic account updates strip);
 * - the setup wizard `&action=setup&step=1…5[&connection={id}]`;
 * - one connection `&connection={id}`;
 * - Automatic account updates `&view=provisioning&connection={id}[&section=people|groups|log]`.
 *
 * Views move with `history.pushState`; Back and Forward work. With `EORB_SSO_DISABLE` every
 * view is read-only under the wp-config notice (EO-SSO-008).
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Banner } from '@editorialorbit/ui';
import { useSettings } from '../settings/context';
import { readContext, readView, viewUrl } from './sso-utils';
import { ConnectionsOverview } from './ConnectionsOverview';
import { SetupWizard } from './SetupWizard';
import { ConnectionPage } from './ConnectionPage';
import { ProvisioningPage } from './provisioning/ProvisioningPage';
import './sso.scss';

/**
 * The wp-config notice (TC-SSO-008e).
 */
export function ConstantNotice() {
	return (
		<Banner
			kind="warning"
			title={ __(
				'Single sign-on is turned off in wp-config.php.',
				'editorialorbit'
			) }
		>
			{ __(
				'EORB_SSO_DISABLE is set, so nobody sees the single sign-on button and passwords work for everyone. Remove it from wp-config.php to manage these settings.',
				'editorialorbit'
			) }
		</Banner>
	);
}

/**
 * The section.
 */
export default function SsoSection() {
	const { api, boot } = useSettings();
	const context = useMemo( () => readContext( window.eorbSsoSettings ), [] );
	const [ view, setView ] = useState( () =>
		readView( window.location.search )
	);

	const navigate = useCallback( ( next ) => {
		window.history.pushState( { tab: 'sso' }, '', viewUrl( next ) );
		setView( readView( new URL( viewUrl( next ), 'http://x' ).search ) );
		window.scrollTo?.( 0, 0 );
	}, [] );

	useEffect( () => {
		const onPop = () => setView( readView( window.location.search ) );
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [] );

	const shared = {
		api,
		boot,
		context,
		navigate,
		readOnly: context.disabledByConstant,
	};

	return (
		<div className="eo-sso">
			{ context.disabledByConstant && <ConstantNotice /> }
			{ view.name === 'setup' && (
				<SetupWizard
					{ ...shared }
					step={ view.step }
					connectionId={ view.connection }
				/>
			) }
			{ view.name === 'connection' && (
				<ConnectionPage
					{ ...shared }
					connectionId={ view.connection }
				/>
			) }
			{ view.name === 'provisioning' && (
				<ProvisioningPage
					{ ...shared }
					connectionId={ view.connection }
					section={ view.section }
				/>
			) }
			{ view.name === 'list' && <ConnectionsOverview { ...shared } /> }
		</div>
	);
}
