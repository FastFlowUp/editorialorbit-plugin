/**
 * Settings › Brand rules: one tab per registered part (Words to avoid, Disclosures), the
 * active one in `&section=`.
 */
import { Suspense, useMemo, useState } from '@wordpress/element';
import { SkeletonText, Tab, TabList, TabPanel, Tabs } from '@editorialorbit/ui';
import { apiFromBoot } from '../common/api';
import { brandRulesSections } from './sections';

/**
 * The `section` URL parameter.
 *
 * @return {string} Key or ''.
 */
function readSection() {
	try {
		return (
			new URL( window.location.href ).searchParams.get( 'section' ) || ''
		);
	} catch ( error ) {
		return '';
	}
}

/**
 * Put the section in the URL without a reload.
 *
 * @param {string} key Section key.
 */
function writeSection( key ) {
	try {
		const url = new URL( window.location.href );
		url.searchParams.set( 'section', key );
		window.history.replaceState( window.history.state, '', url );
	} catch ( error ) {
		// Old browsers: the tab still switches.
	}
}

export default function BrandRulesSection() {
	const api = useMemo( () => apiFromBoot(), [] );
	const sections = brandRulesSections();
	const first = sections[ 0 ]?.key || '';
	const [ active, setActive ] = useState( () => {
		const wanted = readSection();
		return sections.some( ( section ) => section.key === wanted )
			? wanted
			: first;
	} );

	if ( sections.length === 0 ) {
		return null;
	}
	if ( sections.length === 1 ) {
		const Only = sections[ 0 ].component;
		return <Only api={ api } />;
	}

	return (
		<Tabs
			selectedId={ active }
			onSelect={ ( key ) => {
				setActive( key );
				writeSection( key );
			} }
			className="eo-brand-rules"
		>
			<TabList>
				{ sections.map( ( section ) => (
					<Tab key={ section.key } id={ section.key }>
						{ section.label }
					</Tab>
				) ) }
			</TabList>
			{ sections.map( ( section ) => {
				const Component = section.component;
				return (
					<TabPanel key={ section.key } tabId={ section.key }>
						<Suspense fallback={ <SkeletonText lines={ 6 } /> }>
							<Component api={ api } />
						</Suspense>
					</TabPanel>
				);
			} ) }
		</Tabs>
	);
}
