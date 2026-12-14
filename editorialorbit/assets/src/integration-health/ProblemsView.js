/**
 * Sites & feeds › Connection problems (SCR-HUB-04, M2-T42, EO-HUB-015): every publishing and
 * connection problem, newest first, 50 a page, repeats of one problem on one post grouped with
 * a count. Open or Fixed, filtered by site. "Mark resolved" takes an optional note; a problem
 * that happens again reopens. Codes and technical messages are folded under "Details for
 * support".
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	EmptyState,
	Fold,
	FormField,
	IconAlert,
	IconError,
	SegmentedControl,
	Select,
	SkeletonRows,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage, intHeader } from '../common/api';
import { ago } from '../sites/model';
import { isInfo, problemTitle, problemsQuery } from './model';

/**
 * @param {Object}   props
 * @param {Function} props.api         REST client.
 * @param {Function} props.onOpenCount Open problems changed (the tab badge).
 */
export default function ProblemsView( { api, onOpenCount } ) {
	const toast = useToast();
	const [ filters, setFilters ] = useState( {
		status: 'open',
		site: '',
		page: 1,
	} );
	const [ rows, setRows ] = useState( null );
	const [ pages, setPages ] = useState( 1 );
	const [ sites, setSites ] = useState( [] );
	const [ error, setError ] = useState( '' );
	const [ resolving, setResolving ] = useState( null );
	const [ note, setNote ] = useState( '' );

	const load = useCallback( async () => {
		setRows( null );
		try {
			const result = await api.list( '/integration-errors', {
				query: problemsQuery( filters ),
			} );
			setRows( result.data );
			setPages( result.totalPages );
			onOpenCount?.( intHeader( result.headers, 'X-EO-Open', 0 ) );
			setError( '' );
		} catch ( failed ) {
			setRows( [] );
			setError(
				errorMessage(
					failed,
					__( 'Couldn’t load the problems.', 'editorialorbit' )
				)
			);
		}
	}, [ api, filters, onOpenCount ] );

	useEffect( () => {
		load();
	}, [ load ] );

	useEffect( () => {
		api( '/sites' )
			.then( ( list ) =>
				setSites( ( list || [] ).filter( ( site ) => ! site.is_local ) )
			)
			.catch( () => setSites( [] ) );
	}, [ api ] );

	const resolve = async () => {
		try {
			await api( `/integration-errors/${ resolving.id }/resolve`, {
				method: 'POST',
				data: note.trim() ? { note: note.trim() } : {},
			} );
			setResolving( null );
			setNote( '' );
			toast.show( {
				variant: 'success',
				message: __( 'Marked resolved', 'editorialorbit' ),
			} );
			load();
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	const columns = useMemo(
		() => [
			{
				id: 'problem',
				header: __( 'Problem', 'editorialorbit' ),
				minWidth: 260,
				wrap: true,
				cell: ( { row } ) => {
					const item = row.original;
					const Icon = isInfo( item ) ? IconAlert : IconError;
					return (
						<span
							className="eo-problems__problem"
							data-info={ isInfo( item ) || undefined }
						>
							<Icon
								className="eo-problems__icon"
								aria-hidden="true"
							/>
							<span>
								<span className="eo-problems__title">
									{ problemTitle( item.code ) }
								</span>
								<span className="eo-problems__message">
									{ item.message }
								</span>
								{ item.resolved_at && (
									<span className="eo-problems__fixed">
										{ item.resolved_by?.name
											? sprintf(
													/* translators: %s: person. */
													__(
														'Fixed by %s',
														'editorialorbit'
													),
													item.resolved_by.name
											  )
											: __(
													'Fixed itself',
													'editorialorbit'
											  ) }
										{ item.note ? ` · ${ item.note }` : '' }
									</span>
								) }
							</span>
						</span>
					);
				},
			},
			{
				id: 'site',
				header: __( 'Site', 'editorialorbit' ),
				minWidth: 120,
				hideBelow: 600,
				cell: ( { row } ) => row.original.site?.host || '—',
			},
			{
				id: 'task',
				header: __( 'Task', 'editorialorbit' ),
				minWidth: 140,
				wrap: true,
				hideBelow: 720,
				cell: ( { row } ) =>
					row.original.task ? (
						<a href={ row.original.task.url }>
							<span className="eo-problems__ref">
								{ row.original.task.ref }
							</span>{ ' ' }
							{ row.original.task.title }
						</a>
					) : (
						'—'
					),
			},
			{
				id: 'when',
				header: __( 'When', 'editorialorbit' ),
				minWidth: 96,
				cell: ( { row } ) => (
					<span className="eo-problems__when">
						{ ago( row.original.last_at ) }
						{ row.original.occurrences > 1 && (
							<span className="eo-problems__count">{ `×${ row.original.occurrences }` }</span>
						) }
					</span>
				),
			},
			{
				id: 'actions',
				header: __( 'Actions', 'editorialorbit' ),
				align: 'end',
				minWidth: 120,
				cell: ( { row } ) =>
					row.original.resolved_at ? null : (
						<Button
							size="sm"
							variant="secondary"
							onClick={ () => setResolving( row.original ) }
						>
							{ __( 'Mark resolved', 'editorialorbit' ) }
						</Button>
					),
			},
		],
		[]
	);

	return (
		<div className="eo-problems">
			<div className="eo-problems__filters">
				<SegmentedControl
					label={ __( 'Show', 'editorialorbit' ) }
					value={ filters.status }
					onChange={ ( status ) =>
						setFilters( { ...filters, status, page: 1 } )
					}
					options={ [
						{
							value: 'open',
							label: __( 'Open', 'editorialorbit' ),
						},
						{
							value: 'resolved',
							label: __( 'Fixed', 'editorialorbit' ),
						},
					] }
				/>
				<Select
					variant="compact"
					inlineLabel={ __( 'Site', 'editorialorbit' ) }
					value={ filters.site }
					onChange={ ( site ) =>
						setFilters( { ...filters, site, page: 1 } )
					}
					options={ [
						{
							value: '',
							label: __( 'All sites', 'editorialorbit' ),
						},
						...sites.map( ( site ) => ( {
							value: String( site.id ),
							label: site.name,
						} ) ),
					] }
				/>
				<span className="eo-sites__intro">
					{ __(
						'Problems clear themselves when the next update works.',
						'editorialorbit'
					) }
				</span>
			</div>

			{ error && <Banner kind="error">{ error }</Banner> }
			{ rows === null ? (
				<SkeletonRows
					rows={ 4 }
					label={ __( 'Loading problems', 'editorialorbit' ) }
				/>
			) : (
				<DataTable
					caption={ __( 'Connection problems', 'editorialorbit' ) }
					columns={ columns }
					data={ rows }
					getRowId={ ( row ) => String( row.id ) }
					empty={
						<EmptyState
							size="inline"
							kind="done"
							message={
								filters.status === 'open'
									? __(
											'No connection problems. Everything is working.',
											'editorialorbit'
									  )
									: __(
											'Nothing fixed yet.',
											'editorialorbit'
									  )
							}
						/>
					}
				/>
			) }

			{ pages > 1 && (
				<div className="eo-problems__pages">
					<Button
						size="sm"
						variant="tertiary"
						disabled={ filters.page <= 1 }
						onClick={ () =>
							setFilters( { ...filters, page: filters.page - 1 } )
						}
					>
						{ __( 'Newer', 'editorialorbit' ) }
					</Button>
					<Button
						size="sm"
						variant="tertiary"
						disabled={ filters.page >= pages }
						onClick={ () =>
							setFilters( { ...filters, page: filters.page + 1 } )
						}
					>
						{ __( 'Older', 'editorialorbit' ) }
					</Button>
				</div>
			) }

			{ rows && rows.length > 0 && (
				<Fold
					title={ __( 'Details for support', 'editorialorbit' ) }
					summary={ __(
						'Error codes and technical messages for each problem',
						'editorialorbit'
					) }
					variant="plain"
					headingLevel={ 3 }
				>
					<pre className="eo-sites__support">
						{ JSON.stringify(
							rows.map( ( row ) => ( {
								id: row.id,
								code: row.code,
								site: row.site?.host,
								detail: row.detail,
								first_at: row.first_at,
								last_at: row.last_at,
								occurrences: row.occurrences,
							} ) ),
							null,
							2
						) }
					</pre>
				</Fold>
			) }

			<Dialog
				open={ Boolean( resolving ) }
				onOpenChange={ ( open ) => ! open && setResolving( null ) }
				title={ __( 'Mark resolved', 'editorialorbit' ) }
				description={ resolving ? problemTitle( resolving.code ) : '' }
				size="sm"
				primaryAction={ {
					label: __( 'Mark resolved', 'editorialorbit' ),
					onAction: resolve,
				} }
			>
				<FormField
					label={ __( 'Note', 'editorialorbit' ) }
					optional
					help={ __(
						'What fixed it, for the next person.',
						'editorialorbit'
					) }
				>
					<Textarea
						value={ note }
						maxLength={ 1000 }
						rows={ 3 }
						onChange={ setNote }
					/>
				</FormField>
			</Dialog>
		</div>
	);
}
