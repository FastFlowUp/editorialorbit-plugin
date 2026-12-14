/**
 * Sites & feeds › Feeds (SCR-HUB-01 Feeds section, M4-T31, EO-FEED-005, EO-HUB-008): one row per
 * custom feed with its formats, what goes in it, posts now, last change and who can read it;
 * Copy URL per format; row menu Edit, Preview, Delete. Add feed opens the feed form
 * (SCR-HUB-06). The site's own `/feed/json` is mentioned above the table.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Dialog,
	EmptyState,
	IconButton,
	IconMore,
	IconPlus,
	Menu,
	SkeletonRows,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../../common/api';
import { ago } from '../model';
import {
	deleteSentence,
	feedPath,
	formatChip,
	formatName,
	postsNow,
	sourceSummary,
	visibilityLabel,
} from './feeds-model';

/**
 * Copy a text and say so.
 *
 * @param {string}   text  Text.
 * @param {Function} toast Toast API.
 * @param {string}   done  Message.
 */
export async function copyText( text, toast, done ) {
	try {
		await window.navigator.clipboard.writeText( text );
		toast.show( { variant: 'success', message: done } );
	} catch {
		toast.show( {
			variant: 'error',
			message: __(
				'Couldn’t copy. Select the address and copy it.',
				'editorialorbit'
			),
		} );
	}
}

/**
 * @param {Object}   props
 * @param {Function} props.api    REST client.
 * @param {Function} props.goFeed `( feed, preview? ) => void`: open a feed view.
 */
export function FeedsBlock( { api, goFeed } ) {
	const toast = useToast();
	const [ feeds, setFeeds ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ deleting, setDeleting ] = useState( null );

	const load = useCallback( async () => {
		try {
			setFeeds( await api( '/feeds' ) );
			setError( '' );
		} catch ( failed ) {
			setFeeds( [] );
			setError(
				errorMessage(
					failed,
					__( 'Couldn’t load the feeds.', 'editorialorbit' )
				)
			);
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const remove = useCallback( async () => {
		const feed = deleting;
		try {
			await api( `/feeds/${ feed.id }`, { method: 'DELETE' } );
			toast.show( {
				variant: 'success',
				message: __( 'Feed deleted', 'editorialorbit' ),
			} );
			setDeleting( null );
			load();
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	}, [ api, deleting, load, toast ] );

	const columns = useMemo(
		() => [
			{
				id: 'feed',
				header: __( 'Feed', 'editorialorbit' ),
				minWidth: 200,
				cell: ( { row } ) => (
					<span className="eo-feeds__feed">
						<Button
							variant="link"
							className="eo-feeds__name"
							onClick={ () => goFeed( row.original.id ) }
						>
							{ row.original.name }
						</Button>
						<span className="eo-feeds__path">
							{ feedPath( row.original ) }
						</span>
					</span>
				),
			},
			{
				id: 'formats',
				header: __( 'Formats', 'editorialorbit' ),
				minWidth: 120,
				cell: ( { row } ) => (
					<span className="eo-feeds__chips">
						{ ( row.original.formats || [] ).map( ( format ) => (
							<Badge
								key={ format }
								variant="tag"
								size="sm"
								title={ formatName( format ) }
							>
								{ formatChip( format ) }
							</Badge>
						) ) }
					</span>
				),
			},
			{
				id: 'source',
				header: __( 'What goes in it', 'editorialorbit' ),
				minWidth: 160,
				wrap: true,
				hideBelow: 720,
				cell: ( { row } ) => (
					<span className="eo-feeds__source">
						{ sourceSummary( row.original ) }
						<span className="eo-feeds__count">
							{ postsNow( row.original.items_now ) }
						</span>
					</span>
				),
			},
			{
				id: 'updated',
				header: __( 'Last changed', 'editorialorbit' ),
				minWidth: 100,
				hideBelow: 640,
				cell: ( { row } ) => ago( row.original.updated_at ),
			},
			{
				id: 'visibility',
				header: __( 'Who can read it', 'editorialorbit' ),
				minWidth: 130,
				hideBelow: 560,
				cell: ( { row } ) => visibilityLabel( row.original ),
			},
			{
				id: 'actions',
				header: __( 'Actions', 'editorialorbit' ),
				align: 'end',
				minWidth: 120,
				cell: ( { row } ) => {
					const feed = row.original;
					const urls = Object.entries( feed.urls || {} );
					const copyItems = urls.map( ( [ format, url ] ) => ( {
						id: `copy-${ format }`,
						label: sprintf(
							/* translators: %s: feed format, e.g. RSS. */
							__( 'Copy %s address', 'editorialorbit' ),
							formatChip( format )
						),
						description:
							feed.visibility === 'private'
								? __(
										'Add the private key to it',
										'editorialorbit'
								  )
								: undefined,
						onSelect: () =>
							copyText(
								url,
								toast,
								sprintf(
									/* translators: %s: feed format, e.g. RSS. */
									__( 'Copied %s address', 'editorialorbit' ),
									formatChip( format )
								)
							),
					} ) );
					const items = [
						...copyItems,
						'separator',
						{
							id: 'edit',
							label: __( 'Edit', 'editorialorbit' ),
							onSelect: () => goFeed( feed.id ),
						},
						{
							id: 'preview',
							label: __( 'Preview', 'editorialorbit' ),
							onSelect: () => goFeed( feed.id, true ),
						},
						'separator',
						{
							id: 'delete',
							label: __( 'Delete', 'editorialorbit' ),
							tone: 'danger',
							onSelect: () => setDeleting( feed ),
						},
					];
					return (
						<span className="eo-sites__row-actions">
							{ urls.length > 0 && (
								<Button
									size="sm"
									variant="secondary"
									onClick={ () =>
										copyText(
											urls[ 0 ][ 1 ],
											toast,
											sprintf(
												/* translators: %s: feed format, e.g. RSS. */
												__(
													'Copied %s address',
													'editorialorbit'
												),
												formatChip( urls[ 0 ][ 0 ] )
											)
										)
									}
								>
									{ __( 'Copy URL', 'editorialorbit' ) }
								</Button>
							) }
							<Menu
								items={ items }
								trigger={
									<IconButton
										icon={ IconMore }
										size="sm"
										label={ sprintf(
											/* translators: %s: feed name. */
											__(
												'Actions for %s',
												'editorialorbit'
											),
											feed.name
										) }
									/>
								}
							/>
						</span>
					);
				},
			},
		],
		[ goFeed, toast ]
	);

	const siteFeed = window.eorbSites?.siteFeedUrl || '';

	return (
		<section
			className="eo-sites__block eo-feeds"
			aria-labelledby="eo-feeds-heading"
		>
			<div className="eo-sites__head">
				<div>
					<h2 id="eo-feeds-heading" className="eo-sites__title">
						{ __( 'Feeds', 'editorialorbit' ) }
					</h2>
					<p className="eo-sites__intro">
						{ __(
							'A feed sends your posts to newsletters, partner sites and apps.',
							'editorialorbit'
						) }
						{ siteFeed && (
							<span className="eo-feeds__site-feed">
								{ ' ' }
								{ sprintf(
									/* translators: %s: the site's JSON feed address. */
									__(
										'Your site’s basic feed at %s is always on.',
										'editorialorbit'
									),
									siteFeed.replace( /^https?:\/\//, '' )
								) }
							</span>
						) }
					</p>
				</div>
				<Button
					variant="secondary"
					icon={ IconPlus }
					onClick={ () => goFeed( 'new' ) }
				>
					{ __( 'Add feed', 'editorialorbit' ) }
				</Button>
			</div>

			{ error && <Banner kind="error">{ error }</Banner> }

			{ feeds === null && (
				<SkeletonRows
					rows={ 2 }
					label={ __( 'Loading feeds', 'editorialorbit' ) }
				/>
			) }

			{ feeds !== null && feeds.length > 0 && (
				<DataTable
					caption={ __( 'Feeds', 'editorialorbit' ) }
					columns={ columns }
					data={ feeds }
					getRowId={ ( feed ) => String( feed.id ) }
				/>
			) }

			{ feeds !== null && feeds.length === 0 && ! error && (
				<EmptyState
					size="inline"
					className="eo-sites__empty"
					message={ __(
						'No feeds yet. A feed sends your posts to newsletters and apps.',
						'editorialorbit'
					) }
					action={
						<Button
							variant="secondary"
							onClick={ () => goFeed( 'new' ) }
						>
							{ __( 'Add feed', 'editorialorbit' ) }
						</Button>
					}
				/>
			) }

			<Dialog
				open={ Boolean( deleting ) }
				onOpenChange={ ( open ) => ! open && setDeleting( null ) }
				title={
					deleting
						? sprintf(
								/* translators: %s: feed name. */
								__( 'Delete %s?', 'editorialorbit' ),
								deleting.name
						  )
						: ''
				}
				description={ deleting ? deleteSentence( deleting ) : '' }
				size="sm"
				primaryAction={ {
					label: __( 'Delete feed', 'editorialorbit' ),
					tone: 'danger',
					onAction: remove,
				} }
			/>
		</section>
	);
}
