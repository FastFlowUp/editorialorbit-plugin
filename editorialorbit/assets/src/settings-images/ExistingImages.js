/**
 * **Existing images** (SCR-IMG-04; EO-IMG-014): count, progress, savings, failures, again.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	Checkbox,
	EmptyState,
	ProgressBar,
	Stat,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../common/api';
import {
	estimateSeconds,
	formatBytes,
	formatEta,
	progressText,
	savedPercent,
} from './utils';

const POLL_MS = 5000;
const ANNOUNCE_MS = 30000;

/**
 * @param {Object}   props
 * @param {Function} props.api REST client.
 */
export default function ExistingImages( { api } ) {
	const toast = useToast();
	const [ bulk, setBulk ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ again, setAgain ] = useState( false );
	const [ failures, setFailures ] = useState( null );
	const [ announce, setAnnounce ] = useState( '' );
	const lastAnnounce = useRef( 0 );
	const previous = useRef( null );

	const load = useCallback( async () => {
		try {
			const next = await api( '/images/bulk' );
			setBulk( next );
			setError( '' );
			if ( previous.current === 'running' && next.state === 'done' ) {
				toast.show( {
					variant: 'success',
					message: sprintf(
						/* translators: %s: bytes saved, e.g. "7.1 GB". */
						__(
							'All images optimised. Saved %s.',
							'editorialorbit'
						),
						formatBytes( next.saved_bytes )
					),
				} );
			}
			previous.current = next.state;
			const now = Date.now();
			if (
				next.state === 'running' &&
				now - lastAnnounce.current > ANNOUNCE_MS
			) {
				lastAnnounce.current = now;
				setAnnounce( progressText( next ) );
			}
		} catch ( failure ) {
			setError( errorMessage( failure ) );
		}
	}, [ api, toast ] );

	useEffect( () => {
		load();
	}, [ load ] );

	useEffect( () => {
		if ( bulk?.state !== 'running' ) {
			return undefined;
		}
		const timer = window.setInterval( load, POLL_MS );
		return () => window.clearInterval( timer );
	}, [ bulk?.state, load ] );

	const act = async ( action ) => {
		setBusy( true );
		try {
			const response = await api( '/images/bulk', {
				method: 'POST',
				data: { action, again },
			} );
			setBulk( response.bulk );
			previous.current = response.bulk.state;
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setBusy( false );
		}
	};

	const showFailures = async () => {
		if ( failures ) {
			setFailures( null );
			return;
		}
		try {
			setFailures( await api( '/images/bulk/failures' ) );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		}
	};

	const retry = async ( row ) => {
		toast.show( {
			variant: 'info',
			message: __( 'Trying again', 'editorialorbit' ),
		} );
		try {
			await api( `/images/${ row.attachment_id }/optimise`, {
				method: 'POST',
			} );
			setFailures( await api( '/images/bulk/failures' ) );
			load();
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		}
	};

	if ( error && ! bulk ) {
		return (
			<Card
				as="section"
				title={ __( 'Existing images', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-img__card"
			>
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
			</Card>
		);
	}

	const running = bulk?.state === 'running';
	const paused = bulk?.state === 'paused';
	const inRun = running || paused;
	const stopped = paused && bulk?.error === 'repeated_errors';
	const left = bulk?.not_optimised || 0;

	const againBox = bulk?.stale_count > 0 && ! inRun && (
		<Checkbox
			label={ sprintf(
				/* translators: %s: number of images. */
				__(
					'Optimise again images done with older settings (%s)',
					'editorialorbit'
				),
				bulk.stale_count.toLocaleString()
			) }
			checked={ again }
			onChange={ setAgain }
		/>
	);

	return (
		<Card
			as="section"
			title={ __( 'Existing images', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-img__card eo-img__existing"
			busy={ ! bulk }
		>
			<p className="eo-img__muted">
				{ __(
					'Runs in the background. You can leave this page.',
					'editorialorbit'
				) }
			</p>
			<div
				className="eo-visually-hidden"
				role="status"
				aria-live="polite"
			>
				{ announce }
			</div>
			{ bulk &&
				! inRun &&
				left + ( again ? bulk.stale_count : 0 ) > 0 && (
					<div className="eo-img__existing-start">
						<p>
							{ sprintf(
								/* translators: 1: number of images, 2: time, e.g. "about 3 hours". */
								_n(
									'%1$s image isn’t optimised yet · %2$s',
									'%1$s images aren’t optimised yet · %2$s',
									left,
									'editorialorbit'
								),
								left.toLocaleString(),
								formatEta(
									estimateSeconds(
										left + ( again ? bulk.stale_count : 0 )
									)
								)
							) }
						</p>
						<Button
							variant="secondary"
							onClick={ () => act( 'start' ) }
							loading={ busy }
						>
							{ __(
								'Optimise existing images',
								'editorialorbit'
							) }
						</Button>
					</div>
				) }
			{ bulk &&
				! inRun &&
				left === 0 &&
				! ( again && bulk.stale_count ) && (
					<EmptyState
						size="inline"
						kind="done"
						message={ __(
							'All your images are optimised.',
							'editorialorbit'
						) }
					/>
				) }
			{ againBox }
			{ stopped && (
				<Banner
					kind="error"
					actions={
						<Button
							variant="secondary"
							onClick={ () => act( 'resume' ) }
							loading={ busy }
						>
							{ __( 'Resume', 'editorialorbit' ) }
						</Button>
					}
				>
					{ __(
						'Optimising stopped after repeated errors. Resume to try again.',
						'editorialorbit'
					) }
				</Banner>
			) }
			{ inRun && (
				<div className="eo-img__progress">
					<ProgressBar
						label={ __(
							'Optimising existing images',
							'editorialorbit'
						) }
						value={ bulk.done + bulk.failed }
						max={ Math.max( 1, bulk.total ) }
						valueText={ progressText( bulk ) }
						showLabel
						tone={ paused ? 'paused' : 'default' }
					/>
					{ running && (
						<Button
							variant="secondary"
							size="sm"
							onClick={ () => act( 'pause' ) }
							loading={ busy }
						>
							{ __( 'Pause', 'editorialorbit' ) }
						</Button>
					) }
					{ paused && ! stopped && (
						<Button
							variant="secondary"
							size="sm"
							onClick={ () => act( 'resume' ) }
							loading={ busy }
						>
							{ __( 'Resume', 'editorialorbit' ) }
						</Button>
					) }
				</div>
			) }
			{ bulk && ( inRun || bulk.state === 'done' ) && (
				<div className="eo-img__stats">
					<Stat
						label={ __( 'Saved so far', 'editorialorbit' ) }
						value={ sprintf(
							/* translators: 1: bytes saved, 2: bytes before, 3: percent. */
							__( '%1$s of %2$s · %3$d%%', 'editorialorbit' ),
							formatBytes( bulk.saved_bytes ),
							formatBytes( bulk.before_bytes ),
							savedPercent(
								bulk.before_bytes,
								bulk.before_bytes - bulk.saved_bytes
							)
						) }
					/>
					<Stat
						label={ __( 'Skipped', 'editorialorbit' ) }
						value={ bulk.skipped.toLocaleString() }
					/>
					<Stat
						label={ __(
							'Couldn’t be optimised',
							'editorialorbit'
						) }
						value={ bulk.failed.toLocaleString() }
					/>
					{ bulk.failed > 0 && (
						<Button
							variant="tertiary"
							size="sm"
							onClick={ showFailures }
						>
							{ failures
								? __( 'Hide', 'editorialorbit' )
								: __( 'See why', 'editorialorbit' ) }
						</Button>
					) }
				</div>
			) }
			{ bulk?.storage && inRun && (
				<p className="eo-img__muted">
					{ sprintf(
						/* translators: %s: storage name, e.g. "Cloudflare R2". */
						__(
							'New versions are moved to %s as each image finishes.',
							'editorialorbit'
						),
						bulk.storage
					) }
				</p>
			) }
			{ failures && (
				<DataTable
					caption={ __(
						'Images that couldn’t be optimised',
						'editorialorbit'
					) }
					columns={ [
						{
							id: 'title',
							header: __( 'Image', 'editorialorbit' ),
							minWidth: 180,
							cell: ( { row } ) => row.original.title,
						},
						{
							id: 'why',
							header: __( 'Why', 'editorialorbit' ),
							minWidth: 200,
							cell: ( { row } ) => row.original.message,
						},
						{
							id: 'action',
							header: __( 'Action', 'editorialorbit' ),
							align: 'end',
							minWidth: 100,
							cell: ( { row } ) => (
								<Button
									variant="secondary"
									size="sm"
									onClick={ () => retry( row.original ) }
								>
									{ __( 'Try again', 'editorialorbit' ) }
								</Button>
							),
						},
					] }
					data={ failures }
					getRowId={ ( row ) => String( row.attachment_id ) }
					virtualize={ false }
				/>
			) }
			{ bulk?.latest?.length > 0 && (
				<DataTable
					caption={ __(
						'Latest optimised images',
						'editorialorbit'
					) }
					columns={ [
						{
							id: 'title',
							header: __( 'Image', 'editorialorbit' ),
							minWidth: 180,
							cell: ( { row } ) => row.original.title,
						},
						{
							id: 'before',
							header: __( 'Before', 'editorialorbit' ),
							minWidth: 90,
							cell: ( { row } ) =>
								formatBytes( row.original.before_bytes ),
						},
						{
							id: 'after',
							header: __( 'After', 'editorialorbit' ),
							minWidth: 90,
							cell: ( { row } ) =>
								formatBytes( row.original.after_bytes ),
						},
						{
							id: 'saved',
							header: __( 'Saved', 'editorialorbit' ),
							align: 'end',
							minWidth: 70,
							cell: ( { row } ) =>
								`−${ savedPercent(
									row.original.before_bytes,
									row.original.after_bytes
								) }%`,
						},
					] }
					data={ bulk.latest }
					getRowId={ ( row ) => String( row.attachment_id ) }
					virtualize={ false }
				/>
			) }
		</Card>
	);
}
