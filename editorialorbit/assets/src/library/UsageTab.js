/**
 * Library › Where it's used (SCR-LIB-05; EO-LIB-008, TC-LIB-008, 008b, 008c, 008e, 008f): every
 * file with its uses, last use, folder, rights and expiry. Each column sorts on the server
 * (`aria-sort` on the sorted header), "Unused for 12 months" and a folder narrow it, and
 * Export CSV builds the filtered list in the background.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Checkbox,
	EmptyState,
	Select,
	StatusPill,
	useDateAdapter,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../common/api';
import { shortDate } from '../common/dates';
import { expiryBadge } from '../common/expiry';
import { ExportButton } from './ExportButton';
import {
	DEFAULT_SORT,
	USAGE_PER_PAGE,
	folderOptions,
	isForbidden,
	rightsLabel,
	usageQuery,
} from './model';
import { useExport } from './useExport';
import { FileTypeTile } from './FileTypeTile';

/** Rows arrive sorted by the server; the table keeps that order. */
const keepOrder = () => 0;

/**
 * @param {Object}   props
 * @param {Function} props.api         REST client.
 * @param {Function} props.onForbidden The person can't manage the library: hide the tab.
 */
export function UsageTab( { api, onForbidden } ) {
	const dates = useDateAdapter();
	const csv = useExport( api );
	const [ sorting, setSorting ] = useState( DEFAULT_SORT );
	const [ unused, setUnused ] = useState( false );
	const [ folder, setFolder ] = useState( 0 );
	const [ page, setPage ] = useState( 1 );
	const [ folders, setFolders ] = useState( [] );
	const [ list, setList ] = useState( { rows: null, total: 0 } );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		let live = true;
		api( '/folders' )
			.then( ( rows ) => live && setFolders( rows || [] ) )
			.catch( () => live && setFolders( [] ) );
		return () => {
			live = false;
		};
	}, [ api ] );

	const query = useMemo(
		() => usageQuery( { sorting, unused, folder, page } ),
		[ sorting, unused, folder, page ]
	);

	const load = useCallback( async () => {
		setError( '' );
		setList( ( current ) => ( { ...current, rows: null } ) );
		try {
			const found = await api.list( '/usage-report', { query } );
			setList( { rows: found.data, total: found.total } );
		} catch ( failure ) {
			if ( isForbidden( failure ) ) {
				onForbidden();
				return;
			}
			setList( { rows: [], total: 0 } );
			setError( errorMessage( failure ) );
		}
	}, [ api, query, onForbidden ] );

	useEffect( () => {
		load();
	}, [ load ] );

	// A new filter or sort starts a new CSV.
	const { reset } = csv;
	useEffect( () => {
		reset();
	}, [ sorting, unused, folder, reset ] );

	const today = dates?.today
		? dates.today()
		: new Date().toISOString().slice( 0, 10 );

	const columns = useMemo(
		() => [
			{
				id: 'title',
				accessorKey: 'title',
				header: __( 'File', 'editorialorbit' ),
				sortingFn: keepOrder,
				minWidth: 240,
				cell: ( { row } ) => (
					<span className="eo-library__file-cell">
						{ row.original.thumb ? (
							<span
								className="eo-library__file-thumb"
								aria-hidden="true"
							>
								<img
									src={ row.original.thumb }
									alt=""
									loading="lazy"
								/>
							</span>
						) : (
							<FileTypeTile
								mime={ row.original.mime }
								name={ row.original.title }
							/>
						) }
						<span className="eo-library__file-name">
							{ row.original.title ||
								sprintf(
									/* translators: %d: attachment ID. */
									__( 'File #%d', 'editorialorbit' ),
									row.original.attachment_id
								) }
						</span>
					</span>
				),
			},
			{
				id: 'use_count',
				accessorKey: 'use_count',
				header: __( 'Uses', 'editorialorbit' ),
				sortingFn: keepOrder,
				align: 'end',
				minWidth: 72,
				cell: ( { row } ) =>
					new Intl.NumberFormat().format(
						row.original.use_count || 0
					),
			},
			{
				id: 'last_used_at',
				accessorKey: 'last_used_at',
				header: __( 'Last used', 'editorialorbit' ),
				sortingFn: keepOrder,
				minWidth: 100,
				cell: ( { row } ) =>
					shortDate( dates, row.original.last_used_at ) || '—',
			},
			{
				id: 'folder',
				accessorKey: 'folder',
				header: __( 'Folder', 'editorialorbit' ),
				sortingFn: keepOrder,
				minWidth: 140,
				hideBelow: 720,
				cell: ( { row } ) => row.original.folder || '—',
			},
			{
				id: 'rights',
				accessorKey: 'rights_type',
				header: __( 'Rights', 'editorialorbit' ),
				sortingFn: keepOrder,
				minWidth: 120,
				hideBelow: 860,
				cell: ( { row } ) => rightsLabel( row.original.rights_type ),
			},
			{
				id: 'expires_on',
				accessorKey: 'expires_on',
				header: __( 'Expiry', 'editorialorbit' ),
				sortingFn: keepOrder,
				minWidth: 130,
				cell: ( { row } ) => {
					const date = row.original.expires_on;
					if ( ! date ) {
						return '—';
					}
					const badge = expiryBadge( date, today );
					const day = shortDate( dates, date );
					if ( badge?.state === 'expired' ) {
						return (
							<StatusPill
								flag="expired"
								label={ day }
								tooltip={ badge.text }
							/>
						);
					}
					if ( badge?.state === 'expiring' ) {
						return (
							<StatusPill
								flag="at-risk"
								label={ day }
								tooltip={ badge.text }
							/>
						);
					}
					return day;
				},
			},
		],
		[ dates, today ]
	);

	const filtered = unused || folder > 0;
	const pages = Math.max( 1, Math.ceil( list.total / USAGE_PER_PAGE ) );

	return (
		<div className="eo-library__usage">
			<div className="eo-library__bar">
				<div className="eo-library__filters">
					<Checkbox
						label={ __( 'Unused for 12 months', 'editorialorbit' ) }
						checked={ unused }
						onChange={ ( on ) => {
							setUnused( on );
							setPage( 1 );
						} }
					/>
					<Select
						inlineLabel={ __( 'Folder', 'editorialorbit' ) }
						aria-label={ __( 'Folder', 'editorialorbit' ) }
						variant="compact"
						value={ String( folder ) }
						options={ folderOptions( folders ) }
						onChange={ ( next ) => {
							setFolder( parseInt( next, 10 ) || 0 );
							setPage( 1 );
						} }
					/>
				</div>
				<ExportButton
					job={ csv }
					label={ __( 'Export CSV', 'editorialorbit' ) }
					preparing={ __( 'Preparing CSV…', 'editorialorbit' ) }
					ready={ __( 'Export ready · Download', 'editorialorbit' ) }
					disabled={ ! list.total }
					onStart={ () =>
						csv.start(
							'/usage-report/export',
							usageQuery( { sorting, unused, folder }, true )
						)
					}
				/>
			</div>
			<DataTable
				className="eo-library__table"
				caption={ __( 'Where files are used', 'editorialorbit' ) }
				columns={ columns }
				data={ list.rows || [] }
				getRowId={ ( row ) => String( row.attachment_id ) }
				sorting={ sorting }
				onSortingChange={ ( next ) => {
					setSorting( next.length ? next : DEFAULT_SORT );
					setPage( 1 );
				} }
				busy={ list.rows === null }
				virtualize={ false }
				error={
					error ? (
						<Banner
							kind="error"
							actions={
								<Button variant="secondary" onClick={ load }>
									{ __( 'Try again', 'editorialorbit' ) }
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
						kind={ filtered ? 'filtered' : 'first' }
						message={ __( 'No assets match.', 'editorialorbit' ) }
						onClearFilters={
							filtered
								? () => {
										setUnused( false );
										setFolder( 0 );
										setPage( 1 );
								  }
								: undefined
						}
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
		</div>
	);
}
