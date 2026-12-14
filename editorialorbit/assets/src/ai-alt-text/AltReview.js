/**
 * Media › Alt text suggestions (SCR-AI-02; EO-AI-005, EO-AI-009): the pending suggestions from
 * the bulk action, each with the image, its current alt text and the suggestion to edit;
 * **Accept**, **Reject**, **Retry** for one that didn't work, and **Accept all shown**.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	EmptyState,
	Input,
	PageHeader,
	ProgressBar,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../common/api';

const POLL_MS = 5000;

/**
 * The person's bulk request from the list's headers (`X-EO-Job-Done`, `X-EO-Job-Total`).
 *
 * @param {Headers|undefined} headers Response headers.
 * @return {{done: number, total: number}} Progress.
 */
export function jobFromHeaders( headers ) {
	const read = ( name ) =>
		Math.max( 0, parseInt( headers?.get?.( name ) || '0', 10 ) || 0 );
	return { done: read( 'X-EO-Job-Done' ), total: read( 'X-EO-Job-Total' ) };
}

/**
 * @param {Object}   props
 * @param {Function} props.api REST client (`api.list` for the headers).
 */
export function AltReview( { api } ) {
	const toast = useToast();
	const [ rows, setRows ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ edits, setEdits ] = useState( {} );
	const [ busy, setBusy ] = useState( '' );
	const [ job, setJob ] = useState( { done: 0, total: 0 } );

	const load = useCallback( async () => {
		setError( '' );
		try {
			const list = await api.list( '/ai/alt-text/pending?per_page=100' );
			setRows( list.data );
			setJob( jobFromHeaders( list.headers ) );
		} catch ( failure ) {
			setError( errorMessage( failure ) );
		}
	}, [ api ] );
	useEffect( () => {
		load();
	}, [ load ] );

	// While the bulk request runs, new suggestions arrive: look again every 5 seconds.
	const running = job.total > 0 && job.done < job.total;
	useEffect( () => {
		if ( ! running ) {
			return undefined;
		}
		const timer = window.setInterval( load, POLL_MS );
		return () => window.clearInterval( timer );
	}, [ running, load ] );

	const decide = async ( row, decision ) => {
		setBusy( `${ row.attachment_id }:${ decision }` );
		try {
			const data = { decision };
			if ( decision === 'accept' ) {
				data.alt_text = edits[ row.attachment_id ] ?? row.suggestion;
			}
			await api( `/ai/alt-text/pending/${ row.attachment_id }`, {
				method: 'POST',
				data,
			} );
			if ( decision === 'accept' ) {
				toast.show( {
					variant: 'success',
					message: __( 'Alt text saved', 'editorialorbit' ),
				} );
			}
			await load();
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setBusy( '' );
		}
	};

	const acceptAll = async () => {
		for ( const row of ( rows || [] ).filter(
			( item ) => item.status === 'pending'
		) ) {
			// One at a time, so each is logged and a failure stops nothing else.
			// eslint-disable-next-line no-await-in-loop
			await decide( row, 'accept' );
		}
	};

	const pending = ( rows || [] ).filter(
		( row ) => row.status === 'pending'
	);
	const columns = [
		{
			id: 'image',
			header: __( 'Image', 'editorialorbit' ),
			minWidth: 96,
			cell: ( { row } ) =>
				row.original.thumb ? (
					<img
						className="eo-alt-review__thumb"
						src={ row.original.thumb }
						alt=""
						width="64"
						height="64"
					/>
				) : null,
		},
		{
			id: 'current',
			header: __( 'Now', 'editorialorbit' ),
			wrap: true,
			cell: ( { row } ) =>
				row.original.current_alt || (
					<span className="eo-alt-review__none">
						{ __( 'No alt text', 'editorialorbit' ) }
					</span>
				),
		},
		{
			id: 'suggestion',
			header: __( 'Suggestion', 'editorialorbit' ),
			minWidth: 280,
			cell: ( { row } ) =>
				row.original.status === 'failed' ? (
					<span className="eo-alt-review__failed">
						{ __( 'Couldn’t suggest', 'editorialorbit' ) }
					</span>
				) : (
					<Input
						aria-label={ sprintf(
							/* translators: %s: image title. */
							__( 'Alt text for %s', 'editorialorbit' ),
							row.original.title
						) }
						value={
							edits[ row.original.attachment_id ] ??
							row.original.suggestion
						}
						maxLength={ 125 }
						onChange={ ( text ) =>
							setEdits( ( current ) => ( {
								...current,
								[ row.original.attachment_id ]: text,
							} ) )
						}
					/>
				),
		},
		{
			id: 'actions',
			header: () => (
				<span className="eo-visually-hidden">
					{ __( 'Actions', 'editorialorbit' ) }
				</span>
			),
			align: 'end',
			minWidth: 180,
			cell: ( { row } ) => {
				const id = row.original.attachment_id;
				if ( row.original.status === 'failed' ) {
					return (
						<Button
							size="sm"
							variant="secondary"
							loading={ busy === `${ id }:retry` }
							onClick={ () => decide( row.original, 'retry' ) }
						>
							{ __( 'Retry', 'editorialorbit' ) }
						</Button>
					);
				}
				return (
					<span className="eo-alt-review__actions">
						<Button
							size="sm"
							variant="secondary"
							loading={ busy === `${ id }:accept` }
							onClick={ () => decide( row.original, 'accept' ) }
						>
							{ __( 'Accept', 'editorialorbit' ) }
						</Button>
						<Button
							size="sm"
							variant="tertiary"
							loading={ busy === `${ id }:reject` }
							onClick={ () => decide( row.original, 'reject' ) }
						>
							{ __( 'Reject', 'editorialorbit' ) }
						</Button>
					</span>
				);
			},
		},
	];

	return (
		<div className="eo-alt-review">
			<PageHeader
				title={ __( 'Alt text suggestions', 'editorialorbit' ) }
				description={ __(
					'Suggested descriptions for images that have none. Nothing is saved until you accept.',
					'editorialorbit'
				) }
				actions={
					pending.length > 1 ? (
						<Button variant="primary" onClick={ acceptAll }>
							{ sprintf(
								/* translators: %d: number of suggestions. */
								_n(
									'Accept %d shown',
									'Accept all %d shown',
									pending.length,
									'editorialorbit'
								),
								pending.length
							) }
						</Button>
					) : undefined
				}
			/>
			{ running && (
				<div className="eo-alt-review__job">
					<ProgressBar
						label={ sprintf(
							/* translators: 1: images done, 2: images asked for. */
							__(
								'Writing descriptions: %1$s of %2$s',
								'editorialorbit'
							),
							job.done.toLocaleString(),
							job.total.toLocaleString()
						) }
						value={ job.done }
						max={ job.total }
						showLabel
					/>
				</div>
			) }
			<DataTable
				caption={ __( 'Alt text suggestions', 'editorialorbit' ) }
				columns={ columns }
				data={ rows || [] }
				getRowId={ ( row ) => String( row.attachment_id ) }
				busy={ rows === null && ! error }
				error={
					error ? <Banner kind="error">{ error }</Banner> : undefined
				}
				empty={
					<EmptyState
						size="inline"
						message={ __(
							'No suggestions to review. Select images in Media and choose Suggest alt text.',
							'editorialorbit'
						) }
					/>
				}
			/>
		</div>
	);
}
