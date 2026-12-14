/**
 * Reports › Saved (SCR-ANA-09, EO-ANA-018): reports saved by you or shared with you. Opening
 * one restores its tab, range, comparison and filters; shared ones are read-only and can be
 * copied.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, EmptyState, useToast } from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../../common/api';
import { ChartCard, LoadError } from '../parts';
import { reportTabs } from '../model';

/**
 * @param {Object}   props
 * @param {Function} props.api      REST client.
 * @param {Function} props.setState Change the shared state.
 * @param {Function} props.openTab  Open a tab.
 */
export default function SavedTab( { api, setState, openTab } ) {
	const toast = useToast();
	const [ rows, setRows ] = useState( null );
	const [ error, setError ] = useState( '' );
	const tabNames = useMemo(
		() =>
			Object.fromEntries(
				reportTabs().map( ( tab ) => [ tab.id, tab.label ] )
			),
		[]
	);

	const load = useCallback( () => {
		setRows( null );
		api( '/reports/saved' )
			.then( setRows )
			.catch( ( failed ) => setError( errorMessage( failed ) ) );
	}, [ api ] );
	useEffect( load, [ load ] );

	const open = ( report ) => {
		const saved = report.state || {};
		const { range, from, to, compare, change, ...filters } = saved;
		setState( {
			range: range || ( from ? 'custom' : 'last_28_days' ),
			from,
			to,
			compare: compare || 'previous',
			change: change || 'pct',
			filters,
		} );
		openTab( report.screen );
	};

	const act = async ( report, method, path, done ) => {
		try {
			await api( path, { method } );
			toast.show( { variant: 'success', message: done } );
			load();
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	if ( error ) {
		return <LoadError error={ error } retry={ load } />;
	}
	if ( rows && ! rows.length ) {
		return (
			<EmptyState
				size="page"
				illustration="empty-state"
				title={ __( 'No saved views yet', 'editorialorbit' ) }
				message={ __(
					'Use “Save view” on any Reports tab to keep its range and filters.',
					'editorialorbit'
				) }
			/>
		);
	}

	return (
		<div className="eo-reports__tab">
			<ChartCard title={ __( 'Saved views', 'editorialorbit' ) }>
				<DataTable
					caption={ __( 'Saved views', 'editorialorbit' ) }
					busy={ ! rows }
					data={ rows || [] }
					getRowId={ ( row ) => String( row.id ) }
					columns={ [
						{
							id: 'name',
							header: __( 'Name', 'editorialorbit' ),
							minWidth: 200,
							wrap: true,
							cell: ( { row } ) => (
								<Button
									variant="link"
									onClick={ () => open( row.original ) }
								>
									{ row.original.name }
								</Button>
							),
						},
						{
							id: 'screen',
							header: __( 'Tab', 'editorialorbit' ),
							accessorFn: ( row ) =>
								tabNames[ row.screen ] || row.screen,
						},
						{
							id: 'owner',
							header: __( 'Saved by', 'editorialorbit' ),
							hideBelow: 600,
							accessorFn: ( row ) =>
								row.is_owner
									? __( 'You', 'editorialorbit' )
									: row.owner?.name,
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
										variant="ghost"
										onClick={ () =>
											act(
												row.original,
												'POST',
												`/reports/saved/${ row.original.id }/duplicate`,
												__( 'Copied', 'editorialorbit' )
											)
										}
									>
										{ __( 'Copy', 'editorialorbit' ) }
									</Button>
									{ row.original.is_owner && (
										<Button
											size="sm"
											variant="ghost"
											onClick={ () =>
												act(
													row.original,
													'DELETE',
													`/reports/saved/${ row.original.id }`,
													__(
														'Deleted',
														'editorialorbit'
													)
												)
											}
										>
											{ __( 'Delete', 'editorialorbit' ) }
										</Button>
									) }
								</span>
							),
						},
					] }
				/>
			</ChartCard>
		</div>
	);
}
