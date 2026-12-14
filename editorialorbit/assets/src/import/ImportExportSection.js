/**
 * Settings › Import & export (R911): two tabs in `&section=`. **Posts** (SCR-SET-20,
 * EO-PLAN-042) exports and imports posts; **Optimizely CMP** (SCR-IMP-01, SCR-IMP-02) follows
 * the Importer's bundle runs. A run link (`&job=`) opens the CMP tab. Each tab is its own chunk.
 */
import { Suspense, lazy, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SkeletonText, Tab, TabList, TabPanel, Tabs } from '@editorialorbit/ui';
import { apiFromBoot } from '../common/api';
import { sectionFromUrl } from './posts/utils';

const PostsTransfer = lazy( () =>
	import( /* webpackChunkName: "import-posts" */ './posts/PostsTransfer' )
);
const CmpImport = lazy( () =>
	import( /* webpackChunkName: "import-section" */ './ImportSection' )
);

/**
 * Put the tab in the URL without a reload; leaving CMP drops its `&job=`.
 *
 * @param {string} key Tab.
 */
function writeSection( key ) {
	try {
		const url = new URL( window.location.href );
		url.searchParams.set( 'section', key );
		if ( key !== 'cmp' ) {
			url.searchParams.delete( 'job' );
		}
		window.history.replaceState( window.history.state, '', url );
	} catch ( error ) {
		// Old browsers: the tab still switches.
	}
}

export default function ImportExportSection() {
	const api = useMemo( () => apiFromBoot(), [] );
	const [ active, setActive ] = useState( () =>
		sectionFromUrl( window.location.href )
	);

	return (
		<Tabs
			selectedId={ active }
			onSelect={ ( key ) => {
				setActive( key );
				writeSection( key );
			} }
			className="eo-import-export"
		>
			<TabList aria-label={ __( 'Import and export', 'editorialorbit' ) }>
				<Tab id="posts">{ __( 'Posts', 'editorialorbit' ) }</Tab>
				<Tab id="cmp">{ __( 'Optimizely CMP', 'editorialorbit' ) }</Tab>
			</TabList>
			<TabPanel tabId="posts">
				<Suspense fallback={ <SkeletonText lines={ 6 } /> }>
					<PostsTransfer api={ api } />
				</Suspense>
			</TabPanel>
			<TabPanel tabId="cmp">
				<Suspense fallback={ <SkeletonText lines={ 6 } /> }>
					<CmpImport />
				</Suspense>
			</TabPanel>
		</Tabs>
	);
}
