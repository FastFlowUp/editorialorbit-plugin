/**
 * This site (the `site_mode` step, EO-HUB-007, ADR-024): the first question of setup. "This
 * is the main site" keeps the editorial screens and continues; "Connect this site to a main
 * site" saves `connected` and opens Settings › Main site, where the connection code goes.
 * Both save through `POST /onboarding/steps/site_mode` with `mode`.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { IconSites, RadioGroup } from '@editorialorbit/ui';
import { StepHeading } from './StepHeading';

export const MAIN = 'main';
export const CONNECTED = 'connected';

/**
 * The two choices.
 *
 * @return {Array<{value: string, label: string, description: string}>} Options.
 */
export function siteModeOptions() {
	return [
		{
			value: MAIN,
			label: __( 'This is the main site', 'editorialorbit' ),
			description: __(
				'Plan, write and approve here, then publish to this site and to others.',
				'editorialorbit'
			),
		},
		{
			value: CONNECTED,
			label: __( 'Connect this site to a main site', 'editorialorbit' ),
			description: __(
				'This site receives posts from your main site. It shows only the connection settings.',
				'editorialorbit'
			),
		},
	];
}

/**
 * Save the choice. A connected site leaves the wizard for Settings › Main site, so the
 * returned promise never settles there: the page is changing.
 *
 * @param {Function} api      REST fetcher.
 * @param {string}   mode     `main` or `connected`.
 * @param {Function} navigate Opens a URL (window.location.assign).
 * @return {Promise<Object|undefined>} The onboarding state for `main`.
 */
export async function saveSiteMode( api, mode, navigate ) {
	const state = await api( '/onboarding/steps/site_mode', {
		method: 'POST',
		data: { status: 'done', mode },
	} );
	if ( mode === CONNECTED && state?.redirect ) {
		navigate( state.redirect );
		return new Promise( () => {} );
	}
	return state;
}

/**
 * @param {Object}   props
 * @param {Object}   props.api        REST fetcher.
 * @param {Object}   props.headingRef Heading ref.
 * @param {Object}   props.saveRef    Gets this step's save.
 * @param {Function} [props.navigate] Opens a URL (tests).
 */
export function SiteModeStep( { api, headingRef, saveRef, navigate } ) {
	const [ mode, setMode ] = useState( MAIN );

	saveRef.current = () =>
		saveSiteMode(
			api,
			mode,
			navigate || ( ( url ) => window.location.assign( url ) )
		);

	return (
		<div className="eo-welcome__site-mode">
			<StepHeading
				icon={ IconSites }
				tint="teal"
				headingRef={ headingRef }
				title={ __(
					'How will you use EditorialOrbit on this site?',
					'editorialorbit'
				) }
				lead={ __(
					'Every site runs EditorialOrbit. One main site plans and approves; other sites can connect to it and receive posts.',
					'editorialorbit'
				) }
			/>
			<RadioGroup
				label={ __( 'This site', 'editorialorbit' ) }
				variant="card"
				value={ mode }
				onChange={ setMode }
				options={ siteModeOptions() }
			/>
		</div>
	);
}
