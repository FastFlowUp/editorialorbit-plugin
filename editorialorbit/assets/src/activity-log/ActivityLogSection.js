/**
 * Settings › Activity log (SCR-CORE-03; EO-WF-017, M1-T46).
 *
 * Every change across tasks, campaigns, steps, templates, publishing and settings, newest
 * first, one table per day (caption = the day heading). Filters: When (preset range), Dates
 * (DatePicker range), Who, Event type, Steps, Campaign and a search over titles, names and
 * events; they live in the URL. "Load more" adds 50 entries. "Download CSV" queues a
 * background export of the current filters; a toast offers the file when it's ready.
 * Rows open to show before and after values and, folded, "Details for support".
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { dateI18n } from '@wordpress/date';
import {
	Avatar,
	Banner,
	Button,
	EmptyState,
	Fold,
	SkeletonRows,
	Tooltip,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { FilterBar } from '@editorialorbit/ui/filters';
import { DatePicker } from '@editorialorbit/ui/date';
// The shared REST client.
import { apiFromBoot, errorMessage } from '../common/api';
import {
	DEFAULT_RANGE,
	actorName,
	eventParts,
	groupByDay,
	isFiltered,
	queryFromState,
	stateFromSearch,
	urlWithState,
	valueText,
} from './utils';
import { registerActivityLog } from './tab';

const PER_PAGE = 50;

/**
 * The kept period may have changed in Settings › General since the page loaded: refresh
 * the intro when the server says so (R137).
 *
 * @param {number|undefined} days Kept period in days from `/activity-log/filters`.
 */
function refreshIntro( days ) {
	if ( typeof days !== 'number' ) {
		return;
	}
	const boot = ( window.eorbActivityLog = window.eorbActivityLog || {} );
	if ( boot.retentionDays !== days ) {
		boot.retentionDays = days;
		registerActivityLog( days );
	}
}
const POLL_MS = 2000;
const POLL_LIMIT = 150;

/**
 * `YYYY-MM-DD` in site time.
 *
 * @param {string|Date} iso Time.
 * @return {string} Day.
 */
const dayOf = ( iso ) => dateI18n( 'Y-m-d', iso );

/**
 * The date-range editor in the Dates filter: DatePicker from the lazy date chunk.
 *
 * @param {Object}   props
 * @param {Object}   props.value    `{from, to}`.
 * @param {Function} props.onChange Called with `{from, to}` or undefined.
 */
function DateRangeEditor( { value, onChange } ) {
	return (
		<DatePicker
			mode="range"
			inline
			value={
				value?.from || value?.to
					? { start: value.from || '', end: value.to || '' }
					: null
			}
			onChange={ ( next ) =>
				onChange(
					next && typeof next === 'object'
						? {
								from: next.start || undefined,
								to: next.end || undefined,
						  }
						: undefined
				)
			}
		/>
	);
}

/**
 * "Today", "Yesterday", or the weekday, with the full date beside it.
 *
 * @param {Object} props
 * @param {string} props.day   `YYYY-MM-DD`.
 * @param {string} props.today `YYYY-MM-DD`.
 * @param {string} props.id    Heading ID.
 */
function DayHeading( { day, today, id } ) {
	const noon = `${ day }T12:00:00`;
	const yesterday = dayOf(
		new Date(
			new Date( `${ today }T12:00:00` ).getTime() - 86400000
		).toISOString()
	);
	let name = dateI18n( 'l', noon );
	if ( day === today ) {
		name = __( 'Today', 'editorialorbit' );
	} else if ( day === yesterday ) {
		name = __( 'Yesterday', 'editorialorbit' );
	}
	return (
		<h2 className="eo-activity-log__day" id={ id }>
			{ name }{ ' ' }
			<span className="eo-activity-log__date">
				{ dateI18n( 'j F Y', noon ) }
			</span>
		</h2>
	);
}

/**
 * Before and after values, and the folded "Details for support".
 *
 * @param {Object} props
 * @param {Object} props.entry The entry.
 */
function EntryDetails( { entry } ) {
	const before = valueText( entry.before );
	const after = valueText( entry.after );
	const meta = valueText( entry.meta );
	return (
		<div className="eo-activity-log__details">
			{ ( before || after ) && (
				<dl className="eo-activity-log__values">
					{ before && (
						<div>
							<dt>{ __( 'Before', 'editorialorbit' ) }</dt>
							<dd>{ before }</dd>
						</div>
					) }
					{ after && (
						<div>
							<dt>{ __( 'After', 'editorialorbit' ) }</dt>
							<dd>{ after }</dd>
						</div>
					) }
				</dl>
			) }
			{ ! before && ! after && (
				<p className="eo-activity-log__none">
					{ __(
						'No values were recorded for this change.',
						'editorialorbit'
					) }
				</p>
			) }
			<Fold
				variant="plain"
				title={ __( 'Details for support', 'editorialorbit' ) }
				headingLevel={ 3 }
			>
				<dl className="eo-activity-log__support">
					<div>
						<dt>{ __( 'Source', 'editorialorbit' ) }</dt>
						<dd>{ entry.source_label || entry.source }</dd>
					</div>
					<div>
						<dt>{ __( 'Event code', 'editorialorbit' ) }</dt>
						<dd>
							<code>{ entry.action }</code>
						</dd>
					</div>
					<div>
						<dt>{ __( 'Entry', 'editorialorbit' ) }</dt>
						<dd>
							<code>{ entry.id }</code>
						</dd>
					</div>
					{ meta && (
						<div>
							<dt>{ __( 'More', 'editorialorbit' ) }</dt>
							<dd>
								<code>{ meta }</code>
							</dd>
						</div>
					) }
				</dl>
			</Fold>
		</div>
	);
}

/**
 * The event sentence with its task or campaign link and the details toggle.
 *
 * @param {Object}   props
 * @param {Object}   props.entry    The entry.
 * @param {boolean}  props.open     Details shown.
 * @param {Function} props.onToggle Show or hide details.
 */
function EventCell( { entry, open, onToggle } ) {
	const { label, object, reason } = eventParts( entry );
	const detailsId = `eo-activity-log-details-${ entry.id }`;
	return (
		<div className="eo-activity-log__event">
			<div className="eo-activity-log__sentence">
				<span>{ label }</span>
				{ object && (
					<>
						{ ' ' }
						{ object.url ? (
							<a href={ object.url }>
								{ object.title ||
									__( 'Untitled', 'editorialorbit' ) }
							</a>
						) : (
							<span className="eo-activity-log__object">
								{ object.title ||
									__( 'Untitled', 'editorialorbit' ) }
							</span>
						) }{ ' ' }
						<span className="eo-activity-log__ref">
							{ object.ref }
						</span>
					</>
				) }
				{ reason && (
					<span className="eo-activity-log__reason">
						{ ' ' }
						{ sprintf(
							/* translators: %s: the reason someone gave. */
							__( 'Reason: “%s”', 'editorialorbit' ),
							reason
						) }
					</span>
				) }
				<span className="eo-activity-log__type-inline">
					{ entry.type_label }
				</span>
				<Button
					variant="tertiary"
					size="sm"
					className="eo-activity-log__toggle"
					aria-expanded={ open }
					aria-controls={ detailsId }
					onClick={ onToggle }
				>
					{ open
						? __( 'Hide details', 'editorialorbit' )
						: __( 'Details', 'editorialorbit' ) }
				</Button>
			</div>
			{ open && (
				<div id={ detailsId }>
					<EntryDetails entry={ entry } />
				</div>
			) }
		</div>
	);
}

/**
 * The Activity log section.
 */
export default function ActivityLogSection() {
	const api = useMemo( () => apiFromBoot(), [] );
	const toast = useToast();
	const today = useMemo( () => dateI18n( 'Y-m-d', new Date() ), [] );

	const initial = useMemo(
		() => stateFromSearch( window.location.search ),
		[]
	);
	const [ filters, setFilters ] = useState( initial.filters );
	const [ search, setSearch ] = useState( initial.search );
	const [ options, setOptions ] = useState( null );
	const [ entries, setEntries ] = useState( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ page, setPage ] = useState( 1 );
	const [ status, setStatus ] = useState( 'loading' );
	const [ error, setError ] = useState( '' );
	const [ moreError, setMoreError ] = useState( '' );
	const [ open, setOpen ] = useState( () => new Set() );
	const [ exporting, setExporting ] = useState( false );
	const request = useRef( 0 );
	const alive = useRef( true );

	useEffect( () => () => ( alive.current = false ), [] );

	const query = useMemo(
		() => queryFromState( filters, search, today ),
		[ filters, search, today ]
	);

	// Keep the URL in step with the filters (bookmarks, Back).
	useEffect( () => {
		const next = urlWithState( window.location.href, filters, search );
		if ( next !== window.location.href ) {
			window.history.replaceState( window.history.state, '', next );
		}
	}, [ filters, search ] );

	// What the filters offer: people, event types, steps, campaigns.
	useEffect( () => {
		api( '/activity-log/filters' )
			.then( ( data ) => {
				refreshIntro( data?.retention_days );
				return alive.current && setOptions( data );
			} )
			.catch( () => alive.current && setOptions( {} ) );
	}, [ api ] );

	const load = useCallback(
		async ( nextPage ) => {
			const id = ++request.current;
			if ( nextPage === 1 ) {
				setStatus( 'loading' );
				setError( '' );
			} else {
				setStatus( 'more' );
				setMoreError( '' );
			}
			try {
				const result = await api.list( '/activity-log', {
					query: { ...query, page: nextPage, per_page: PER_PAGE },
				} );
				if ( ! alive.current || id !== request.current ) {
					return;
				}
				setEntries( ( current ) =>
					nextPage === 1
						? result.data
						: [ ...current, ...result.data ]
				);
				setTotal( result.total );
				setPage( nextPage );
				setStatus( 'ready' );
			} catch ( failure ) {
				if ( ! alive.current || id !== request.current ) {
					return;
				}
				if ( nextPage === 1 ) {
					setError(
						errorMessage(
							failure,
							__(
								'Couldn’t load the activity log. Check your connection and try again.',
								'editorialorbit'
							)
						)
					);
					setStatus( 'error' );
				} else {
					setMoreError( errorMessage( failure ) );
					setStatus( 'ready' );
				}
			}
		},
		[ api, query ]
	);

	useEffect( () => {
		setOpen( new Set() );
		load( 1 );
	}, [ load ] );

	const clear = useCallback( () => {
		setFilters( { when: DEFAULT_RANGE } );
		setSearch( '' );
	}, [] );

	const toggle = useCallback( ( id ) => {
		setOpen( ( current ) => {
			const next = new Set( current );
			if ( next.has( id ) ) {
				next.delete( id );
			} else {
				next.add( id );
			}
			return next;
		} );
	}, [] );

	const download = useCallback( async () => {
		setExporting( true );
		try {
			const { export_id: exportId } = await api( '/activity-log/export', {
				method: 'POST',
				data: query,
			} );
			let exported = null;
			for (
				let tries = 0;
				tries < POLL_LIMIT && alive.current;
				tries++
			) {
				await new Promise( ( resolve ) =>
					setTimeout( resolve, POLL_MS )
				);
				exported = await api( `/exports/${ exportId }` );
				if ( exported.status !== 'queued' ) {
					break;
				}
			}
			if ( ! alive.current ) {
				return;
			}
			if ( exported?.status === 'done' && exported.download_url ) {
				const url = exported.download_url;
				toast.show( {
					variant: 'success',
					message: __( 'CSV ready', 'editorialorbit' ),
					duration: 'sticky',
					action: {
						label: __( 'Download', 'editorialorbit' ),
						onAction: () => {
							window.location.assign( url );
						},
					},
				} );
			} else {
				toast.show( {
					variant: 'error',
					message:
						exported?.error ||
						__(
							'The CSV isn’t ready yet. Try again in a minute.',
							'editorialorbit'
						),
				} );
			}
		} catch ( failure ) {
			if ( alive.current ) {
				toast.show( {
					variant: 'error',
					message: errorMessage(
						failure,
						__( 'Couldn’t start the CSV.', 'editorialorbit' )
					),
				} );
			}
		} finally {
			if ( alive.current ) {
				setExporting( false );
			}
		}
	}, [ api, query, toast ] );

	const defs = useMemo( () => {
		const list = [
			{
				id: 'when',
				label: __( 'When', 'editorialorbit' ),
				type: 'single',
				group: __( 'Dates', 'editorialorbit' ),
				options: [
					{
						value: 'today',
						label: __( 'Today', 'editorialorbit' ),
					},
					{
						value: '7d',
						label: __( 'Last 7 days', 'editorialorbit' ),
					},
					{
						value: '30d',
						label: __( 'Last 30 days', 'editorialorbit' ),
					},
					{
						value: '90d',
						label: __( 'Last 90 days', 'editorialorbit' ),
					},
					{
						value: '365d',
						label: __( 'Last 12 months', 'editorialorbit' ),
					},
				],
			},
			{
				id: 'dates',
				label: __( 'Dates', 'editorialorbit' ),
				type: 'date-range',
				group: __( 'Dates', 'editorialorbit' ),
				renderEditor: DateRangeEditor,
			},
			{
				id: 'people',
				label: __( 'Who', 'editorialorbit' ),
				type: 'person',
				group: __( 'People', 'editorialorbit' ),
				options: ( options?.people || [] ).map( ( person ) => ( {
					value: String( person.id ),
					label: person.name,
					avatarId: person.id,
				} ) ),
			},
			{
				id: 'type',
				label: __( 'Event type', 'editorialorbit' ),
				type: 'multiple',
				options: ( options?.types || [] ).map( ( type ) => ( {
					value: type.key,
					label: type.label,
				} ) ),
			},
			{
				id: 'agent',
				label: __( 'By agent', 'editorialorbit' ),
				type: 'boolean',
				group: __( 'People', 'editorialorbit' ),
			},
		];
		if ( options?.workflows?.length ) {
			list.push( {
				id: 'workflow',
				label: __( 'Steps', 'editorialorbit' ),
				type: 'multiple',
				options: options.workflows.map( ( workflow ) => ( {
					value: String( workflow.id ),
					label: workflow.name,
				} ) ),
			} );
		}
		if ( options?.campaigns?.length ) {
			list.push( {
				id: 'campaign',
				label: __( 'Campaign', 'editorialorbit' ),
				type: 'multiple',
				group: __( 'Campaign', 'editorialorbit' ),
				options: options.campaigns.map( ( campaign ) => ( {
					value: String( campaign.id ),
					label: campaign.title,
				} ) ),
			} );
		}
		return list;
	}, [ options ] );

	const columns = useMemo(
		() => [
			{
				id: 'time',
				header: __( 'Time', 'editorialorbit' ),
				minWidth: 56,
				cell: ( { row } ) => (
					<Tooltip
						content={ dateI18n(
							'j F Y, H:i:s',
							row.original.created_at
						) }
					>
						<time
							className="eo-activity-log__time"
							dateTime={ row.original.created_at }
						>
							{ dateI18n( 'H:i', row.original.created_at ) }
						</time>
					</Tooltip>
				),
			},
			{
				id: 'who',
				header: __( 'Who', 'editorialorbit' ),
				minWidth: 40,
				cell: ( { row } ) => {
					const actor = row.original.actor || {};
					const name = actorName( actor );
					return (
						<span className="eo-activity-log__who">
							<Avatar
								name={ name }
								id={ actor.id ?? name }
								src={ actor.avatar || undefined }
								size="sm"
								decorative
							/>
							<span className="eo-activity-log__who-name">
								{ name }
							</span>
						</span>
					);
				},
			},
			{
				id: 'event',
				header: __( 'Event', 'editorialorbit' ),
				minWidth: 160,
				cell: ( { row } ) => (
					<EventCell
						entry={ row.original }
						open={ open.has( row.original.id ) }
						onToggle={ () => toggle( row.original.id ) }
					/>
				),
			},
			{
				id: 'type',
				header: __( 'Type', 'editorialorbit' ),
				minWidth: 80,
				cell: ( { row } ) => (
					<span className="eo-activity-log__type">
						{ row.original.type_label }
					</span>
				),
			},
		],
		[ open, toggle ]
	);

	const groups = useMemo( () => groupByDay( entries, dayOf ), [ entries ] );

	let body;
	if ( status === 'loading' ) {
		body = (
			<SkeletonRows
				rows={ 6 }
				rowHeight={ 52 }
				label={ __( 'Loading the activity log', 'editorialorbit' ) }
			/>
		);
	} else if ( status === 'error' ) {
		body = (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" onClick={ () => load( 1 ) }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ error }
			</Banner>
		);
	} else if ( ! entries.length ) {
		body = isFiltered( filters, search ) ? (
			<EmptyState
				size="inline"
				kind="filtered"
				message={ __(
					'No activity matches these filters.',
					'editorialorbit'
				) }
				onClearFilters={ clear }
			/>
		) : (
			<EmptyState
				size="inline"
				message={ __(
					'Changes to tasks, campaigns, steps and settings will appear here.',
					'editorialorbit'
				) }
				action={
					<Button
						variant="secondary"
						onClick={ () => setFilters( {} ) }
					>
						{ __( 'Show all time', 'editorialorbit' ) }
					</Button>
				}
			/>
		);
	} else {
		body = (
			<>
				{ groups.map( ( group ) => {
					const headingId = `eo-activity-log-day-${ group.day }`;
					return (
						<section
							key={ group.day }
							className="eo-activity-log__group"
							aria-labelledby={ headingId }
						>
							<DayHeading
								day={ group.day }
								today={ today }
								id={ headingId }
							/>
							<DataTable
								className="eo-activity-log__table"
								caption={ dateI18n(
									'l j F Y',
									`${ group.day }T12:00:00`
								) }
								columns={ columns }
								data={ group.entries }
								getRowId={ ( entry ) => String( entry.id ) }
								virtualize={ false }
							/>
						</section>
					);
				} ) }
				<div className="eo-activity-log__footer">
					<span aria-live="polite">
						{ sprintf(
							/* translators: 1: entries shown, 2: matching entries. */
							_n(
								'Showing %1$d of %2$d event',
								'Showing %1$d of %2$d events',
								total,
								'editorialorbit'
							),
							entries.length,
							total
						) }
					</span>
					{ entries.length < total && (
						<Button
							variant="secondary"
							loading={ status === 'more' }
							onClick={ () => load( page + 1 ) }
						>
							{ __( 'Load more', 'editorialorbit' ) }
						</Button>
					) }
				</div>
				{ moreError && <Banner kind="error">{ moreError }</Banner> }
			</>
		);
	}

	return (
		<div className="eo-activity-log">
			<div className="eo-activity-log__bar">
				<FilterBar
					className="eo-activity-log__filters"
					aria-label={ __(
						'Filter the activity log',
						'editorialorbit'
					) }
					filters={ defs }
					value={ filters }
					onChange={ setFilters }
					search={ search }
					onSearchChange={ setSearch }
					searchPlaceholder={ __(
						'Search events or titles',
						'editorialorbit'
					) }
					onClear={ clear }
					resultCount={ status === 'ready' ? total : undefined }
				/>
				<Button
					variant="secondary"
					className="eo-activity-log__download"
					loading={ exporting }
					disabled={ exporting || status === 'loading' }
					onClick={ download }
				>
					{ __( 'Download CSV', 'editorialorbit' ) }
				</Button>
				{ typeof window.editorialOrbit?.governance
					?.openApprovalExport === 'function' && (
					<Button
						variant="tertiary"
						className="eo-activity-log__approval-records"
						onClick={ () =>
							window.editorialOrbit.governance.openApprovalExport()
						}
					>
						{ __( 'Export approval records', 'editorialorbit' ) }
					</Button>
				) }
			</div>
			{ body }
		</div>
	);
}
