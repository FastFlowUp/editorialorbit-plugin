/**
 * Library › Collections (SCR-LIB-02; EO-LIB-004, TC-LIB-004, 004d, 004f, 004g, 004i): the
 * collections with their file count, campaign and last change, a search, Add collection, and
 * one collection's page at `&collection={id}`. Without `eorb_manage_collections` the tab is
 * read-only (Download zip still works).
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	EmptyState,
	IconPlus,
	Input,
	useDateAdapter,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../../common/api';
import { shortDate } from '../../common/dates';
import { CollectionDetail } from './CollectionDetail';
import { CollectionDialog } from './CollectionDialog';

const PER_PAGE = 50;

/**
 * @param {Object}   props
 * @param {Function} props.api          REST client.
 * @param {boolean}  props.canEdit      May add, change and delete collections.
 * @param {number}   props.collectionId The open collection, or 0.
 * @param {Function} props.onOpen       Open a collection (0 for the list).
 * @param {Function} props.onDenied     A write came back 403.
 */
export function CollectionsTab( {
	api,
	canEdit,
	collectionId,
	onOpen,
	onDenied,
} ) {
	const dates = useDateAdapter();
	const [ text, setText ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ list, setList ] = useState( { rows: null, total: 0 } );
	const [ error, setError ] = useState( '' );
	const [ adding, setAdding ] = useState( false );
	const [ version, setVersion ] = useState( 0 );

	useEffect( () => {
		const timer = window.setTimeout( () => {
			setSearch( text.trim() );
			setPage( 1 );
		}, 300 );
		return () => window.clearTimeout( timer );
	}, [ text ] );

	const load = useCallback( async () => {
		setError( '' );
		try {
			const found = await api.list( '/collections', {
				query: { search, page, per_page: PER_PAGE },
			} );
			setList( { rows: found.data, total: found.total } );
		} catch ( failure ) {
			setList( { rows: [], total: 0 } );
			setError( errorMessage( failure ) );
		}
	}, [ api, search, page ] );

	useEffect( () => {
		if ( ! collectionId ) {
			load();
		}
	}, [ load, collectionId, version ] );

	const reload = useCallback( () => setVersion( ( v ) => v + 1 ), [] );

	const columns = useMemo(
		() => [
			{
				id: 'name',
				header: __( 'Collection', 'editorialorbit' ),
				minWidth: 240,
				wrap: true,
				cell: ( { row } ) => (
					<span className="eo-library__name-cell">
						<Button
							variant="link"
							onClick={ () => onOpen( row.original.id ) }
						>
							{ row.original.name }
						</Button>
						{ row.original.description && (
							<span className="eo-library__muted">
								{ row.original.description }
							</span>
						) }
					</span>
				),
			},
			{
				id: 'count',
				header: __( 'Files', 'editorialorbit' ),
				align: 'end',
				minWidth: 80,
				cell: ( { row } ) =>
					new Intl.NumberFormat().format( row.original.count || 0 ),
			},
			{
				id: 'campaign',
				header: __( 'Campaign', 'editorialorbit' ),
				minWidth: 180,
				hideBelow: 640,
				cell: ( { row } ) => row.original.campaign?.title || '—',
			},
			{
				id: 'owner',
				header: __( 'Owner', 'editorialorbit' ),
				minWidth: 140,
				hideBelow: 820,
				cell: ( { row } ) => row.original.owner?.name || '—',
			},
			{
				id: 'updated',
				header: __( 'Updated', 'editorialorbit' ),
				minWidth: 110,
				cell: ( { row } ) =>
					shortDate( dates, row.original.updated_at ) || '—',
			},
		],
		[ dates, onOpen ]
	);

	if ( collectionId ) {
		return (
			<CollectionDetail
				api={ api }
				id={ collectionId }
				canEdit={ canEdit }
				onBack={ () => onOpen( 0 ) }
				onChanged={ reload }
				onDenied={ onDenied }
			/>
		);
	}

	const firstRun = list.rows !== null && ! list.total && ! search && ! error;
	const pages = Math.max( 1, Math.ceil( list.total / PER_PAGE ) );

	const addButton = canEdit ? (
		<Button
			variant="primary"
			icon={ IconPlus }
			onClick={ () => setAdding( true ) }
		>
			{ __( 'Add collection', 'editorialorbit' ) }
		</Button>
	) : undefined;

	return (
		<div className="eo-library__collections">
			{ firstRun ? (
				<EmptyState
					size="page"
					illustration="empty-library"
					message={ __(
						'No collections yet. Group assets for a campaign or a partner.',
						'editorialorbit'
					) }
					action={ addButton }
				/>
			) : (
				<>
					<div className="eo-library__bar">
						<Input
							variant="search"
							value={ text }
							clearable
							aria-label={ __(
								'Search collections',
								'editorialorbit'
							) }
							placeholder={ __(
								'Search collections',
								'editorialorbit'
							) }
							onChange={ setText }
						/>
						{ addButton }
					</div>
					<DataTable
						className="eo-library__table"
						caption={ __( 'Collections', 'editorialorbit' ) }
						columns={ columns }
						data={ list.rows || [] }
						getRowId={ ( row ) => String( row.id ) }
						busy={ list.rows === null }
						virtualize={ false }
						error={
							error ? (
								<Banner
									kind="error"
									actions={
										<Button
											variant="secondary"
											onClick={ load }
										>
											{ __(
												'Try again',
												'editorialorbit'
											) }
										</Button>
									}
								>
									{ error }
								</Banner>
							) : undefined
						}
						empty={
							<EmptyState
								size="inline"
								kind="filtered"
								message={ __(
									'No collections match.',
									'editorialorbit'
								) }
								onClearFilters={ () => setText( '' ) }
							/>
						}
					/>
					{ pages > 1 && (
						<div className="eo-library__pager">
							<Button
								variant="secondary"
								size="sm"
								disabled={ page <= 1 }
								onClick={ () => setPage( page - 1 ) }
							>
								{ __( 'Previous', 'editorialorbit' ) }
							</Button>
							<span className="eo-library__muted">
								{ sprintf(
									/* translators: 1: page number, 2: number of pages. */
									__( 'Page %1$d of %2$d', 'editorialorbit' ),
									page,
									pages
								) }
							</span>
							<Button
								variant="secondary"
								size="sm"
								disabled={ page >= pages }
								onClick={ () => setPage( page + 1 ) }
							>
								{ __( 'Next', 'editorialorbit' ) }
							</Button>
						</div>
					) }
				</>
			) }
			<CollectionDialog
				open={ adding }
				onOpenChange={ setAdding }
				api={ api }
				collection={ null }
				onSaved={ ( saved ) => {
					reload();
					if ( saved?.id ) {
						onOpen( saved.id );
					}
				} }
			/>
		</div>
	);
}
