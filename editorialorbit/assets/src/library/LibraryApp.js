/**
 * The Library screen (SCR-LIB-01 header and tabs; R48): `admin.php?page=eorb-library&tab=…`.
 *
 * Tabs: Files (the Media Library at upload.php, where the folder tree lives), Collections
 * (SCR-LIB-02), Duplicates (SCR-LIB-04) and Where it's used (SCR-LIB-05). The tab is kept in
 * the URL (`&tab=collections|duplicates|usage`, plus `&collection={id}` for one collection),
 * so Back, reload and shared links open the same view. Duplicates and Where it's used need
 * `eorb_manage_library`: hidden when the boot data says no, or after a 403.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	IconLibrary,
	PageHeader,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	useToast,
} from '@editorialorbit/ui';
import { createApi } from '../common/api';
import { CollectionsTab } from './collections/CollectionsTab';
import { DuplicatesTab } from './DuplicatesTab';
import { UsageTab } from './UsageTab';
import { TABS, libraryCaps, readCollection, readTab, tabUrl } from './model';

/**
 * @param {Object}   props
 * @param {Object}   props.boot  Boot data.
 * @param {Function} [props.api] REST client (tests pass one).
 */
export function LibraryApp( { boot, api: injected } ) {
	const toast = useToast();
	const api = useMemo(
		() => injected || createApi( boot ),
		[ injected, boot ]
	);
	const caps = libraryCaps( boot );
	const [ libraryDenied, setLibraryDenied ] = useState(
		caps.library === false
	);
	const [ collectionsLocked, setCollectionsLocked ] = useState(
		caps.collections === false
	);
	const allowed = useMemo(
		() =>
			TABS.filter( ( tab ) => tab === 'collections' || ! libraryDenied ),
		[ libraryDenied ]
	);
	const [ route, setRoute ] = useState( () => ( {
		tab: readTab( window.location.search, allowed ),
		collection: readCollection( window.location.search ),
	} ) );

	const go = useCallback( ( tab, collection = 0, push = true ) => {
		if ( push ) {
			window.history.pushState(
				{ tab, collection },
				'',
				tabUrl( window.location.href, tab, collection )
			);
		}
		setRoute( { tab, collection } );
	}, [] );

	// Back and forward.
	useEffect( () => {
		const onPop = () =>
			setRoute( {
				tab: readTab( window.location.search, allowed ),
				collection: readCollection( window.location.search ),
			} );
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [ allowed ] );

	// A hidden tab in the URL lands on Collections.
	useEffect( () => {
		if ( ! allowed.includes( route.tab ) ) {
			go( allowed[ 0 ], 0, false );
			window.history.replaceState(
				null,
				'',
				tabUrl( window.location.href, allowed[ 0 ] )
			);
		}
	}, [ allowed, route.tab, go ] );

	const onLibraryForbidden = useCallback(
		() => setLibraryDenied( true ),
		[]
	);
	const onCollectionsDenied = useCallback( () => {
		setCollectionsLocked( true );
		toast.show( {
			variant: 'error',
			message: __(
				'You can view collections but not change them.',
				'editorialorbit'
			),
		} );
	}, [ toast ] );
	const openCollection = useCallback(
		( id ) => go( 'collections', id ),
		[ go ]
	);

	const filesUrl = `${ boot?.adminUrl || '' }upload.php`;

	return (
		<div className="eo-library">
			<PageHeader
				title={ __( 'Library', 'editorialorbit' ) }
				icon={ IconLibrary }
			/>
			<Tabs
				variant="page"
				selectedId={ route.tab }
				selectOnMove={ false }
				onSelect={ ( id ) => {
					if ( id === 'files' ) {
						window.location.assign( filesUrl );
						return;
					}
					if ( id !== route.tab || route.collection ) {
						go( id );
					}
				} }
			>
				<TabList aria-label={ __( 'Library', 'editorialorbit' ) }>
					<Tab id="files" href={ filesUrl }>
						{ __( 'Files', 'editorialorbit' ) }
					</Tab>
					<Tab id="collections">
						{ __( 'Collections', 'editorialorbit' ) }
					</Tab>
					{ ! libraryDenied && (
						<Tab id="duplicates">
							{ __( 'Duplicates', 'editorialorbit' ) }
						</Tab>
					) }
					{ ! libraryDenied && (
						<Tab id="usage">
							{ __( 'Where it’s used', 'editorialorbit' ) }
						</Tab>
					) }
				</TabList>
				<TabPanel tabId="collections">
					{ route.tab === 'collections' && (
						<CollectionsTab
							api={ api }
							canEdit={ ! collectionsLocked }
							collectionId={ route.collection }
							onOpen={ openCollection }
							onDenied={ onCollectionsDenied }
						/>
					) }
				</TabPanel>
				{ ! libraryDenied && (
					<TabPanel tabId="duplicates">
						{ route.tab === 'duplicates' && (
							<DuplicatesTab
								api={ api }
								onForbidden={ onLibraryForbidden }
							/>
						) }
					</TabPanel>
				) }
				{ ! libraryDenied && (
					<TabPanel tabId="usage">
						{ route.tab === 'usage' && (
							<UsageTab
								api={ api }
								onForbidden={ onLibraryForbidden }
							/>
						) }
					</TabPanel>
				) }
			</Tabs>
		</div>
	);
}
