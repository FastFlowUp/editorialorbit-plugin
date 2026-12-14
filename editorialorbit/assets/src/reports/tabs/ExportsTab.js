/**
 * Reports › Exports (SCR-ANA-11, EO-ANA-021): build a CSV (what, columns, range), run saved
 * definitions again, and download recent exports while they're kept (7 days). On demand only.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Checkbox,
	Dialog,
	FormField,
	Input,
	Select,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../../common/api';
import { ChartCard, LoadError } from '../parts';
import { FiltersDrawer } from '../FiltersDrawer';
import { exportFilters, filterCount, rangePresets } from '../model';

/**
 * @param {Object}   props
 * @param {Function} props.api      REST client.
 * @param {Object}   props.state    Shared range and filters (the filters apply to new exports).
 * @param {Function} props.setState Change them.
 */
export default function ExportsTab( { api, state, setState } ) {
	const toast = useToast();
	const [ filtering, setFiltering ] = useState( false );
	const count = filterCount( state?.filters );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ building, setBuilding ] = useState( false );
	const [ form, setForm ] = useState( {
		entity: 'tasks',
		columns: [],
		range: 'last_28_days',
		name: '',
		save: false,
	} );

	const load = useCallback( () => {
		api( '/reports/exports' )
			.then( ( result ) => {
				setData( result );
				setError( '' );
			} )
			.catch( ( failed ) => setError( errorMessage( failed ) ) );
	}, [ api ] );
	useEffect( load, [ load ] );

	// Keep refreshing while an export is being written.
	useEffect( () => {
		if (
			! data?.exports?.some( ( item ) =>
				[ 'queued', 'running' ].includes( item.status )
			)
		) {
			return undefined;
		}
		const timer = setTimeout( load, 2500 );
		return () => clearTimeout( timer );
	}, [ data, load ] );

	const entity = useMemo(
		() => data?.entities?.find( ( item ) => item.key === form.entity ),
		[ data, form.entity ]
	);

	const run = async ( body ) => {
		try {
			await api( '/reports/exports', { method: 'POST', data: body } );
			toast.show( {
				variant: 'success',
				message: __(
					'Export started. It appears below when it’s ready.',
					'editorialorbit'
				),
			} );
			load();
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	const statusBadge = ( status ) =>
		( {
			done: <Badge tone="ok">{ __( 'Ready', 'editorialorbit' ) }</Badge>,
			failed: (
				<Badge tone="error">{ __( 'Failed', 'editorialorbit' ) }</Badge>
			),
			expired: <Badge>{ __( 'Expired', 'editorialorbit' ) }</Badge>,
		} )[ status ] || (
			<Badge tone="accent">{ __( 'Preparing', 'editorialorbit' ) }</Badge>
		);

	if ( error ) {
		return <LoadError error={ error } retry={ load } />;
	}

	return (
		<div className="eo-reports__tab">
			<div className="eo-reports__range">
				<Button
					variant="primary"
					onClick={ () => setBuilding( true ) }
					disabled={ ! data }
				>
					{ __( 'New export', 'editorialorbit' ) }
				</Button>
				{ state && setState && (
					<Button
						variant="secondary"
						size="sm"
						onClick={ () => setFiltering( true ) }
					>
						{ count
							? sprintf(
									/* translators: %d: number of filters set. */
									__( 'Filters · %d', 'editorialorbit' ),
									count
							  )
							: __( 'Filters', 'editorialorbit' ) }
					</Button>
				) }
				<span className="eo-reports__muted">
					{ __(
						'Exports run when you ask; files are kept for 7 days.',
						'editorialorbit'
					) }
				</span>
			</div>
			{ data?.definitions?.length > 0 && (
				<ChartCard title={ __( 'Saved exports', 'editorialorbit' ) }>
					<DataTable
						caption={ __(
							'Saved export definitions',
							'editorialorbit'
						) }
						data={ data.definitions }
						getRowId={ ( row ) => String( row.report_id ) }
						columns={ [
							{
								id: 'name',
								header: __( 'Name', 'editorialorbit' ),
								minWidth: 200,
								accessorFn: ( row ) => row.name,
							},
							{
								id: 'entity',
								header: __( 'What', 'editorialorbit' ),
								accessorFn: ( row ) =>
									data.entities.find(
										( e ) => e.key === row.state?.entity
									)?.label || row.state?.entity,
							},
							{
								id: 'actions',
								header: (
									<span className="eo-visually-hidden">
										{ __( 'Actions', 'editorialorbit' ) }
									</span>
								),
								align: 'end',
								cell: ( { row } ) => (
									<span className="eo-reports__actions">
										<Button
											size="sm"
											variant="secondary"
											onClick={ () =>
												run( {
													report_id:
														row.original.report_id,
												} )
											}
										>
											{ __(
												'Run again',
												'editorialorbit'
											) }
										</Button>
										{ row.original.is_owner && (
											<Button
												size="sm"
												variant="ghost"
												onClick={ () =>
													api(
														`/reports/exports/definitions/${ row.original.report_id }`,
														{ method: 'DELETE' }
													)
														.then( load )
														.catch( ( failed ) =>
															toast.show( {
																variant:
																	'error',
																message:
																	errorMessage(
																		failed
																	),
															} )
														)
												}
											>
												{ __(
													'Delete',
													'editorialorbit'
												) }
											</Button>
										) }
									</span>
								),
							},
						] }
					/>
				</ChartCard>
			) }
			<ChartCard title={ __( 'Export history', 'editorialorbit' ) }>
				<DataTable
					caption={ __( 'Your recent exports', 'editorialorbit' ) }
					busy={ ! data }
					data={ data?.exports || [] }
					getRowId={ ( row ) => String( row.export_id ) }
					empty={ __( 'No exports yet.', 'editorialorbit' ) }
					columns={ [
						{
							id: 'name',
							header: __( 'Name', 'editorialorbit' ),
							minWidth: 180,
							wrap: true,
							accessorFn: ( row ) => row.name,
						},
						{
							id: 'entity',
							header: __( 'What', 'editorialorbit' ),
							hideBelow: 600,
							accessorFn: ( row ) =>
								data?.entities?.find(
									( e ) => e.key === row.entity
								)?.label || row.entity,
						},
						{
							id: 'when',
							header: __( 'When', 'editorialorbit' ),
							accessorFn: ( row ) =>
								row.created_at
									? new Date(
											row.created_at
									  ).toLocaleString()
									: '',
						},
						{
							id: 'rows',
							header: __( 'Rows', 'editorialorbit' ),
							align: 'end',
							accessorFn: ( row ) => row.row_count,
						},
						{
							id: 'status',
							header: __( 'Status', 'editorialorbit' ),
							cell: ( { row } ) =>
								statusBadge( row.original.status ),
						},
						{
							id: 'download',
							header: (
								<span className="eo-visually-hidden">
									{ __( 'Download', 'editorialorbit' ) }
								</span>
							),
							align: 'end',
							cell: ( { row } ) =>
								row.original.download_url ? (
									<Button
										size="sm"
										variant="secondary"
										render={
											// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
											<a
												href={
													row.original.download_url
												}
											/>
										}
									>
										{ __( 'Download', 'editorialorbit' ) }
									</Button>
								) : null,
						},
					] }
				/>
			</ChartCard>
			{ building && entity && (
				<Dialog
					open
					size="md"
					onOpenChange={ ( open ) => ! open && setBuilding( false ) }
					title={ __( 'New export', 'editorialorbit' ) }
					primaryAction={ {
						label: __( 'Export CSV', 'editorialorbit' ),
						onAction: async () => {
							await run( {
								entity: form.entity,
								columns: form.columns,
								range: form.range,
								name: form.name,
								save_definition: form.save,
								filters: state ? exportFilters( state ) : {},
							} );
							setBuilding( false );
						},
					} }
				>
					<FormField
						label={ __( 'What to export', 'editorialorbit' ) }
					>
						<Select
							value={ form.entity }
							onChange={ ( value ) =>
								setForm( {
									...form,
									entity: value,
									columns: [],
								} )
							}
							options={ data.entities.map( ( item ) => ( {
								value: item.key,
								label: item.label,
							} ) ) }
						/>
					</FormField>
					<FormField label={ __( 'Range', 'editorialorbit' ) }>
						<Select
							value={ form.range }
							onChange={ ( value ) =>
								setForm( { ...form, range: value } )
							}
							options={ rangePresets().map( ( preset ) => ( {
								value: preset.value,
								label: preset.label,
							} ) ) }
						/>
					</FormField>
					<fieldset className="eo-reports__columns">
						<legend>
							{ sprintf(
								/* translators: %d: number of chosen columns. */ __(
									'Columns (%d chosen; none = all)',
									'editorialorbit'
								),
								form.columns.length
							) }
						</legend>
						{ entity.columns.map( ( column ) => (
							<Checkbox
								key={ column.key }
								label={ column.label }
								checked={ form.columns.includes( column.key ) }
								onChange={ ( on ) =>
									setForm( {
										...form,
										columns: on
											? [ ...form.columns, column.key ]
											: form.columns.filter(
													( key ) =>
														key !== column.key
											  ),
									} )
								}
							/>
						) ) }
					</fieldset>
					<p className="eo-reports__muted">
						{ count
							? sprintf(
									/* translators: %d: number of filters set. */
									__(
										'Only what matches the %d filters set under Filters.',
										'editorialorbit'
									),
									count
							  )
							: __(
									'Everything in the range. Set Filters first to narrow it.',
									'editorialorbit'
							  ) }
					</p>
					<FormField
						label={ __( 'Name', 'editorialorbit' ) }
						optional
					>
						<Input
							value={ form.name }
							maxLength={ 80 }
							onChange={ ( value ) =>
								setForm( { ...form, name: value } )
							}
						/>
					</FormField>
					<Checkbox
						checked={ form.save }
						onChange={ ( on ) => setForm( { ...form, save: on } ) }
						label={ __(
							'Save this export so you can run it again in one click',
							'editorialorbit'
						) }
					/>
				</Dialog>
			) }
			{ state && setState && (
				<FiltersDrawer
					api={ api }
					open={ filtering }
					filters={ state.filters || {} }
					onClose={ () => setFiltering( false ) }
					onApply={ ( filters ) => {
						setFiltering( false );
						setState( { ...state, filters } );
					} }
				/>
			) }
		</div>
	);
}
