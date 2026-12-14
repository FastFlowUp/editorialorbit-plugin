/**
 * AI use this month, inside the spending-limit card (SCR-SET-06; EO-AI-007, EO-AI-008): the
 * meter, totals by feature and by person, the last 100 calls (folded) and Export CSV.
 * No prompt or answer text exists to show.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Fold,
	ProgressBar,
	Select,
	SkeletonText,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../common/api';
import { featureNames, monthOptions, usd } from './model';

const POLL_MS = 1500;

/**
 * @param {Object}   props
 * @param {Function} props.api     REST client.
 * @param {number}   props.version Changes to reload.
 * @param {Function} props.capText Meter sentence.
 */
export function UsageCard( { api, version, capText } ) {
	const toast = useToast();
	const months = monthOptions();
	const [ month, setMonth ] = useState( months[ 0 ].value );
	const [ usage, setUsage ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ exporting, setExporting ] = useState( false );
	const alive = useRef( true );
	useEffect( () => () => ( alive.current = false ), [] );

	const load = useCallback( async () => {
		setError( '' );
		try {
			const data = await api( `/ai/usage?month=${ month }` );
			if ( alive.current ) {
				setUsage( data );
			}
		} catch ( failure ) {
			if ( alive.current ) {
				setError( errorMessage( failure ) );
			}
		}
	}, [ api, month ] );
	useEffect( () => {
		load();
	}, [ load, version ] );

	const exportCsv = async () => {
		setExporting( true );
		try {
			const { export_id: id } = await api( '/ai/usage/export', {
				method: 'POST',
				data: { month },
			} );
			let done = null;
			for ( let tries = 0; tries < 40; tries++ ) {
				await new Promise( ( resolve ) =>
					setTimeout( resolve, POLL_MS )
				);
				done = await api( `/exports/${ id }` );
				if ( done.status !== 'queued' ) {
					break;
				}
			}
			if ( done?.status === 'done' && done.download_url ) {
				toast.show( {
					variant: 'success',
					message: __( 'Export ready', 'editorialorbit' ),
					duration: 'sticky',
					action: {
						label: __( 'Download', 'editorialorbit' ),
						onAction: () =>
							window.location.assign( done.download_url ),
					},
				} );
			} else {
				toast.show( {
					variant: 'info',
					message: __(
						'The export is still being made. It will be in Reports › Exports.',
						'editorialorbit'
					),
				} );
			}
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			if ( alive.current ) {
				setExporting( false );
			}
		}
	};

	const names = featureNames();
	const money = ( row ) => usd( row.original.cost_usd );
	const tokens = ( row ) =>
		(
			Number( row.original.input_tokens ) +
			Number( row.original.output_tokens )
		).toLocaleString();

	return (
		<div className="eo-ai-usage">
			<div className="eo-ai-usage__head">
				<h3 className="eo-ai-usage__title">
					{ __( 'Use', 'editorialorbit' ) }
				</h3>
				<Select
					size="sm"
					variant="compact"
					inlineLabel={ __( 'Month', 'editorialorbit' ) }
					value={ month }
					onChange={ setMonth }
					options={ months }
				/>
				<Button
					variant="tertiary"
					size="sm"
					onClick={ exportCsv }
					loading={ exporting }
				>
					{ __( 'Export CSV', 'editorialorbit' ) }
				</Button>
			</div>
			{ error && (
				<Banner
					kind="error"
					actions={
						<Button variant="secondary" size="sm" onClick={ load }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ error }
				</Banner>
			) }
			{ ! usage && ! error && <SkeletonText lines={ 3 } /> }
			{ usage && (
				<>
					{ usage.cap?.type !== 'none' &&
						Number( usage.cap?.value ) > 0 && (
							<ProgressBar
								value={ Math.min( 100, usage.cap.pct ) }
								max={ 100 }
								tone={
									usage.cap.pct >= 100 ? 'error' : 'default'
								}
								label={ __(
									'Monthly limit used',
									'editorialorbit'
								) }
								valueText={ capText( usage.cap ) }
								showLabel
							/>
						) }
					{ usage.by_feature.length === 0 ? (
						<p className="eo-ai-usage__empty">
							{ __(
								'No AI calls this month.',
								'editorialorbit'
							) }
						</p>
					) : (
						<div className="eo-ai-usage__tables">
							<DataTable
								caption={ __( 'By feature', 'editorialorbit' ) }
								getRowId={ ( row ) => row.feature }
								data={ usage.by_feature }
								columns={ [
									{
										id: 'feature',
										header: __(
											'Feature',
											'editorialorbit'
										),
										cell: ( { row } ) =>
											names[ row.original.feature ] ||
											row.original.feature,
									},
									{
										id: 'calls',
										header: __( 'Calls', 'editorialorbit' ),
										align: 'end',
										cell: ( { row } ) => row.original.calls,
									},
									{
										id: 'tokens',
										header: __(
											'Tokens',
											'editorialorbit'
										),
										align: 'end',
										cell: ( { row } ) => tokens( row ),
									},
									{
										id: 'cost',
										header: __( 'Cost', 'editorialorbit' ),
										align: 'end',
										cell: ( { row } ) => money( row ),
									},
								] }
							/>
							<DataTable
								caption={ __( 'By person', 'editorialorbit' ) }
								getRowId={ ( row ) => String( row.user_id ) }
								data={ usage.by_user }
								columns={ [
									{
										id: 'name',
										header: __(
											'Person',
											'editorialorbit'
										),
										cell: ( { row } ) => row.original.name,
									},
									{
										id: 'calls',
										header: __( 'Calls', 'editorialorbit' ),
										align: 'end',
										cell: ( { row } ) => row.original.calls,
									},
									{
										id: 'cost',
										header: __( 'Cost', 'editorialorbit' ),
										align: 'end',
										cell: ( { row } ) => money( row ),
									},
								] }
							/>
						</div>
					) }
					{ usage.recent.length > 0 && (
						<Fold
							title={ __( 'Latest calls', 'editorialorbit' ) }
							summary={ sprintf(
								/* translators: %d: number of calls listed. */
								__(
									'The last %d, newest first',
									'editorialorbit'
								),
								usage.recent.length
							) }
							headingLevel={ 3 }
						>
							<DataTable
								caption={ __(
									'Latest calls',
									'editorialorbit'
								) }
								getRowId={ ( row ) => String( row.id ) }
								data={ usage.recent }
								columns={ [
									{
										id: 'when',
										header: __(
											'When (UTC)',
											'editorialorbit'
										),
										mono: true,
										cell: ( { row } ) =>
											row.original.created_at,
									},
									{
										id: 'who',
										header: __(
											'Person',
											'editorialorbit'
										),
										cell: ( { row } ) => row.original.user,
									},
									{
										id: 'feature',
										header: __(
											'Feature',
											'editorialorbit'
										),
										cell: ( { row } ) =>
											names[ row.original.feature ] ||
											row.original.feature,
									},
									{
										id: 'model',
										header: __( 'Model', 'editorialorbit' ),
										hideBelow: 720,
										cell: ( { row } ) => row.original.model,
									},
									{
										id: 'status',
										header: __(
											'Result',
											'editorialorbit'
										),
										cell: ( { row } ) =>
											statusWord( row.original.status ),
									},
									{
										id: 'cost',
										header: __( 'Cost', 'editorialorbit' ),
										align: 'end',
										cell: ( { row } ) => money( row ),
									},
								] }
							/>
						</Fold>
					) }
				</>
			) }
		</div>
	);
}

/**
 * A call's result in words.
 *
 * @param {string} status Stored status.
 * @return {string} Word.
 */
function statusWord( status ) {
	switch ( status ) {
		case 'ok':
			return __( 'Done', 'editorialorbit' );
		case 'refused_cap':
			return __( 'Over the limit', 'editorialorbit' );
		case 'refused_rate':
			return __( 'Too many at once', 'editorialorbit' );
		default:
			return __( 'Didn’t work', 'editorialorbit' );
	}
}
