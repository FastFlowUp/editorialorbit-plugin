/**
 * The bell drawer (SCR-CORE-02, EO-CORE-009, R40c): a 416px Orbit UI Drawer with Unread,
 * Mentions and All tabs (R139), notifications grouped under their task (notifications.md §2), mark read on open,
 * "Mark all as read", and the inline Approve. There is no Notifications page.
 *
 * The list, the unread count and the read calls live in the shared notifications store
 * (`common/stores/notifications.js`); this component adds the drawer, the bell and polling.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { dateI18n, getSettings } from '@wordpress/date';
import {
	Avatar,
	Button,
	Drawer,
	EmptyState,
	IconAgent,
	IconAlert,
	IconAssign,
	IconBack,
	IconBell,
	IconButton,
	IconCalendar,
	IconCampaign,
	IconChartLine,
	IconCheck,
	IconChevronRight,
	IconClock,
	IconComments,
	IconDocument,
	IconImage,
	IconImport,
	IconMention,
	IconOff,
	IconRocket,
	IconSend,
	IconShield,
	IconSites,
	IconSteps,
	IconStorage,
	IconTile,
	IconWarning,
	List,
	ListGroup,
	ListItem,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	useToast,
} from '@editorialorbit/ui';
import { apiFromBoot, errorMessage } from '../common/api';
import { CampaignTag } from '../common/components/CampaignTag';
import { getNotificationsStore, useStore } from '../common/stores';
import { approveTask, fetchUnreadCount, undoApprove } from './api';
import { bellLink, bellLabel, setBellCount, setBellExpanded } from './bell';
import {
	ACTION_APPROVE,
	ACTION_OPEN_TASK,
	groupByDay,
	initialTab,
	splitActor,
	tabQuery,
	taskLine,
	inlineAction,
	timeLabel,
	urlAsksOpen,
	urlWithoutOpen,
} from './utils';

/** The bell refreshes its count once a minute (SCR-CORE-04 "Unread count"). */
const POLL_MS = 60000;
const TAB_KEY = 'eorb-notifications-tab';
/** Approval problems that mean "look at the task first" (rest-api.md, approve route). */
const OPEN_TASK_CODES = [
	'eorb_checklist_blocking',
	'eorb_not_approver',
	'eorb_self_approval',
	'eorb_transition_invalid',
];

function rememberedTab() {
	try {
		return window.localStorage.getItem( TAB_KEY );
	} catch {
		return null;
	}
}

function rememberTab( tab ) {
	try {
		window.localStorage.setItem( TAB_KEY, tab );
	} catch {
		// Private mode: not remembered.
	}
}

const siteDate = ( format, value ) => dateI18n( format, value );

/**
 * @param {'today'|'yesterday'|'earlier'} key Day group.
 * @return {string} Its label.
 */
function dayLabel( key ) {
	if ( key === 'today' ) {
		return __( 'Today', 'editorialorbit' );
	}
	if ( key === 'yesterday' ) {
		return __( 'Yesterday', 'editorialorbit' );
	}
	return __( 'Earlier', 'editorialorbit' );
}

/**
 * The row's time (R883): "Just now", "5 min ago" and "3 h ago" within the last hours of
 * today, then the site's time, weekday or date (`timeLabel`).
 *
 * @param {string} iso   `created_at`.
 * @param {Date}   [now] Now.
 * @return {string} Label.
 */
export function rowTime( iso, now = new Date() ) {
	if ( ! iso ) {
		return '';
	}
	const minutes = Math.floor(
		( now.getTime() - new Date( iso ).getTime() ) / 60000
	);
	const sameDay =
		siteDate( 'Y-m-d', iso ) === siteDate( 'Y-m-d', now.toISOString() );
	if ( minutes >= 0 && minutes < 1 ) {
		return __( 'Just now', 'editorialorbit' );
	}
	if ( minutes >= 0 && minutes < 60 ) {
		/* translators: %d: minutes since the notification. */
		return sprintf( __( '%d min ago', 'editorialorbit' ), minutes );
	}
	if ( sameDay && minutes >= 0 && minutes < 12 * 60 ) {
		const hours = Math.floor( minutes / 60 );
		return sprintf(
			/* translators: %d: hours since the notification. */
			_n( '%d h ago', '%d h ago', hours, 'editorialorbit' ),
			hours
		);
	}
	return timeLabel( iso, {
		date: siteDate,
		time: getSettings()?.formats?.time || 'H:i',
	} );
}

const withId = ( set, id ) => new Set( set ).add( id );
const withoutId = ( set, id ) => {
	const next = new Set( set );
	next.delete( id );
	return next;
};

/**
 * Each kind of event has a pastel tile (R858, R869, R883): the tile itself for events
 * nobody did, and a small badge on the actor's avatar for people's events, so the drawer
 * reads by colour: mint for approved and published, pink for mentions, overdue and
 * escalations, peach for things that need a look, sky for assignments and scheduling,
 * teal for storage and imports, lilac for comments, reviews and the rest.
 */
export const EVENT_TILES = {
	assigned: [ IconAssign, 'sky' ],
	reassigned_away: [ IconAssign, 'sky' ],
	mentioned: [ IconMention, 'pink' ],
	comment_reply: [ IconComments, 'lilac' ],
	submitted_for_review: [ IconSend, 'lilac' ],
	withdrawn: [ IconBack, 'lilac' ],
	approved: [ IconCheck, 'mint' ],
	changes_requested: [ IconComments, 'peach' ],
	sent_back: [ IconBack, 'peach' ],
	skipped: [ IconSteps, 'lilac' ],
	approval_reset: [ IconSteps, 'peach' ],
	due_soon: [ IconClock, 'peach' ],
	overdue: [ IconAlert, 'pink' ],
	escalated: [ IconAlert, 'pink' ],
	scheduled: [ IconCalendar, 'sky' ],
	published: [ IconRocket, 'mint' ],
	publish_blocked: [ IconShield, 'peach' ],
	gate_overridden: [ IconShield, 'peach' ],
	publish_target_failed: [ IconWarning, 'peach' ],
	site_post_changed: [ IconSites, 'peach' ],
	campaign_health_changed: [ IconCampaign, 'peach' ],
	brief_started: [ IconDocument, 'sky' ],
	asset_expiring: [ IconImage, 'peach' ],
	storage_errors: [ IconStorage, 'peach' ],
	storage_paused: [ IconStorage, 'peach' ],
	bulk_offload_done: [ IconStorage, 'teal' ],
	import_finished: [ IconImport, 'teal' ],
	google_reconnect: [ IconChartLine, 'peach' ],
	sync_failing: [ IconChartLine, 'peach' ],
	license_changed: [ IconShield, 'lilac' ],
	agent_disconnected: [ IconAgent, 'peach' ],
	publishing_paused: [ IconOff, 'peach' ],
};

const tileFor = ( type ) => EVENT_TILES[ type ] || [ IconBell, 'lilac' ];

/**
 * Leading visual: the actor's avatar with a small tinted event badge, or the event's tile
 * for events nobody did.
 *
 * @param {Object} props
 * @param {Object} props.item Notification.
 */
function Leading( { item } ) {
	const [ Icon, tint ] = tileFor( item.event_type );
	const type = item.event_type || 'other';
	if ( ! item.actor ) {
		return (
			<IconTile
				icon={ Icon }
				tint={ tint }
				size="md"
				className={ `eo-notif__system eo-notif__system--${ type }` }
			/>
		);
	}
	return (
		<span className="eo-notif__person">
			<Avatar
				name={ item.actor.name }
				id={ item.actor.id }
				src={ item.actor.avatar }
				size="lg"
				decorative
			/>
			<span
				className={ `eo-notif__badge eo-notif__badge--${ tint } eo-notif__badge--${ type }` }
				aria-hidden="true"
			>
				<Icon size={ 10 } strokeWidth={ 2.5 } aria-hidden="true" />
			</span>
		</span>
	);
}

/**
 * Up and Down (and Home, End) move between the rows' links (R883).
 *
 * @param {KeyboardEvent} event Key down inside the drawer.
 */
function onRowsKeyDown( event ) {
	const keys = [ 'ArrowDown', 'ArrowUp', 'Home', 'End' ];
	if (
		! keys.includes( event.key ) ||
		event.altKey ||
		event.ctrlKey ||
		event.metaKey ||
		! event.target.closest?.( '.eo-notif' )
	) {
		return;
	}
	const links = [
		...event.currentTarget.querySelectorAll( '.eo-notif .eo-list__link' ),
	];
	if ( ! links.length ) {
		return;
	}
	const row = event.target.closest( '.eo-notif' );
	const index = links.findIndex( ( link ) => row.contains( link ) );
	let next = index;
	if ( event.key === 'ArrowDown' ) {
		next = Math.min( links.length - 1, index + 1 );
	} else if ( event.key === 'ArrowUp' ) {
		next = Math.max( 0, index - 1 );
	} else if ( event.key === 'Home' ) {
		next = 0;
	} else {
		next = links.length - 1;
	}
	event.preventDefault();
	links[ next ]?.focus();
}

/**
 * @param {Object}   props
 * @param {number}   props.initialUnread Count the server printed with the bell.
 * @param {boolean}  props.initialOpen   Open on load (`notifications=open`).
 * @param {Object}   [props.store]       Notifications store (tests pass their own).
 * @param {Function} [props.api]         REST client for the count and Approve (tests pass their own).
 */
export function NotificationsDrawer( {
	initialUnread = 0,
	initialOpen = false,
	store: givenStore,
	api: givenApi,
} ) {
	const toast = useToast();
	const [ store ] = useState(
		() => givenStore || getNotificationsStore( { unread: initialUnread } )
	);
	const [ api ] = useState( () => givenApi || apiFromBoot() );
	const items = useStore( store, ( state ) => state.items );
	const unread = useStore( store, ( state ) => state.unread );
	const status = useStore( store, ( state ) => state.status );
	const error = useStore( store, ( state ) => state.error );
	const page = useStore( store, ( state ) => state.page );
	const totalPages = useStore( store, ( state ) => state.totalPages );

	const [ open, setOpen ] = useState( initialOpen );
	const [ tab, setTab ] = useState( () => initialTab( rememberedTab() ) );
	// The page being asked for: 1 shows skeletons, later pages keep the list.
	const [ requested, setRequested ] = useState( 1 );
	const [ approving, setApproving ] = useState( () => new Set() );
	const [ approved, setApproved ] = useState( () => new Set() );
	const bellRef = useRef( bellLink() );
	const lastSpoken = useRef( initialUnread );

	// The bell mirrors the count and the open state.
	useEffect( () => setBellCount( unread ), [ unread ] );
	useEffect( () => setBellExpanded( open ), [ open ] );

	// Fresh list every time the drawer opens or the tab changes.
	useEffect( () => {
		if ( open ) {
			setRequested( 1 );
			store.load( { ...tabQuery( tab ), page: 1 } );
		}
	}, [ open, tab, store ] );

	// The bell opens the drawer; the link stays the no-JS fallback.
	useEffect( () => {
		const link = bellRef.current;
		if ( ! link ) {
			return undefined;
		}
		const onClick = ( event ) => {
			if (
				event.metaKey ||
				event.ctrlKey ||
				event.shiftKey ||
				event.button !== 0
			) {
				return;
			}
			event.preventDefault();
			setOpen( ( value ) => ! value );
		};
		const onKeyDown = ( event ) => {
			if ( event.key === ' ' ) {
				event.preventDefault();
				setOpen( true );
			}
		};
		link.addEventListener( 'click', onClick );
		link.addEventListener( 'keydown', onKeyDown );
		return () => {
			link.removeEventListener( 'click', onClick );
			link.removeEventListener( 'keydown', onKeyDown );
		};
	}, [] );

	// Alt + Shift + N toggles the drawer (SCR-CORE-02).
	useEffect( () => {
		const onKeyDown = ( event ) => {
			if (
				event.altKey &&
				event.shiftKey &&
				! event.ctrlKey &&
				! event.metaKey &&
				event.code === 'KeyN'
			) {
				event.preventDefault();
				setOpen( ( value ) => ! value );
			}
		};
		document.addEventListener( 'keydown', onKeyDown );
		return () => document.removeEventListener( 'keydown', onKeyDown );
	}, [] );

	// `notifications=open` (the no-JS link) opens it once; a reload doesn't reopen it.
	useEffect( () => {
		const cleaned = urlWithoutOpen( window.location.href );
		if ( cleaned && urlAsksOpen( window.location.search ) ) {
			window.history.replaceState( window.history.state, '', cleaned );
		}
	}, [] );

	// Live count: once a minute while the tab is visible, and when it comes back.
	useEffect( () => {
		const refresh = async () => {
			if ( document.visibilityState === 'hidden' ) {
				return;
			}
			try {
				const count = await fetchUnreadCount( api );
				store.setState( { unread: count } );
				if ( count > lastSpoken.current ) {
					speak( bellLabel( count ), 'polite' );
				}
				lastSpoken.current = count;
			} catch {
				// The bell keeps its last count (SCR-CORE-04 error state).
			}
		};
		const timer = window.setInterval( refresh, POLL_MS );
		document.addEventListener( 'visibilitychange', refresh );
		return () => {
			window.clearInterval( timer );
			document.removeEventListener( 'visibilitychange', refresh );
		};
	}, [ store, api ] );

	const readOne = ( item ) =>
		item.read_at
			? Promise.resolve()
			: store.markRead( item.id ).catch( () => {} );

	// Opening an item marks it read, then goes to its task or screen (EO-CORE-009).
	const openItem = ( item, event ) => {
		const modified =
			event && ( event.metaKey || event.ctrlKey || event.shiftKey );
		if ( modified || ! item.link ) {
			readOne( item );
			return;
		}
		event?.preventDefault();
		readOne( item ).finally( () => window.location.assign( item.link ) );
	};

	const onItemClick = ( item ) => ( event ) => {
		if ( event.target.closest?.( '.eo-list__link' ) ) {
			openItem( item, event );
		}
	};

	const onMarkAll = async () => {
		try {
			await store.markAllRead();
			toast.show( {
				variant: 'success',
				message: __( 'All marked as read', 'editorialorbit' ),
			} );
		} catch ( reason ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					reason,
					__(
						'Couldn’t mark them as read. Try again.',
						'editorialorbit'
					)
				),
			} );
		}
	};

	const onShowEarlier = async () => {
		const next = page + 1;
		setRequested( next );
		await store.load( { ...tabQuery( tab ), page: next } );
		if ( store.getState().status === 'error' ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( store.getState().error ),
			} );
		}
	};

	const onApprove = async ( item ) => {
		const taskId = Number( item.task_id );
		setApproving( ( set ) => withId( set, item.id ) );
		try {
			const result = await approveTask( taskId, api );
			setApproved( ( set ) => withId( set, item.id ) );
			readOne( item );
			const token = result?.undo_token;
			toast.show( {
				message: __( 'Approved', 'editorialorbit' ),
				...( token
					? {
							onUndo: async () => {
								await undoApprove( taskId, token, api );
								setApproved( ( set ) =>
									withoutId( set, item.id )
								);
							},
					  }
					: {} ),
			} );
		} catch ( reason ) {
			// The approval check failed or the step moved on: look at the task first.
			const httpStatus = reason?.data?.status;
			if (
				OPEN_TASK_CODES.includes( reason?.code ) ||
				httpStatus === 403 ||
				httpStatus === 409
			) {
				openItem( item );
				return;
			}
			toast.show( {
				variant: 'error',
				message: errorMessage(
					reason,
					__( 'Couldn’t approve. Try again.', 'editorialorbit' )
				),
			} );
		} finally {
			setApproving( ( set ) => withoutId( set, item.id ) );
		}
	};

	const renderActions = ( item ) => {
		const action = inlineAction( item );
		if ( action === ACTION_APPROVE && ! approved.has( item.id ) ) {
			return (
				<Button
					size="sm"
					variant="secondary"
					icon={ IconCheck }
					loading={ approving.has( item.id ) }
					onClick={ () => onApprove( item ) }
				>
					{ __( 'Approve', 'editorialorbit' ) }
				</Button>
			);
		}
		if ( action === ACTION_OPEN_TASK ) {
			return (
				<Button
					size="sm"
					variant="secondary"
					onClick={ () => openItem( item ) }
				>
					{ __( 'Open task', 'editorialorbit' ) }
				</Button>
			);
		}
		return null;
	};

	const renderItem = ( item ) => {
		const isUnread = ! item.read_at;
		const actions = renderActions( item );
		const [ actorName, rest ] = splitActor( item );
		const line = taskLine( item );
		const time = rowTime( item.created_at );
		return (
			<ListItem
				key={ item.id }
				className={ `eo-notif${ isUnread ? ' eo-notif--unread' : '' }` }
				href={ item.link || undefined }
				onClick={ onItemClick( item ) }
				leading={
					<>
						<span
							className={ `eo-notif__dot${
								isUnread ? ' eo-notif__dot--on' : ''
							}` }
							aria-hidden="true"
						/>
						<Leading item={ item } />
					</>
				}
				title={
					<>
						{ isUnread && (
							<span className="eo-visually-hidden">
								{ __( 'Unread:', 'editorialorbit' ) }{ ' ' }
							</span>
						) }
						{ actorName && (
							<strong className="eo-notif__actor">
								{ actorName }
							</strong>
						) }
						{ rest }
					</>
				}
				secondary={
					<>
						{ line && (
							<span className="eo-notif__task">{ line }</span>
						) }
						<span className="eo-notif__meta">
							<time dateTime={ item.created_at || undefined }>
								{ time }
							</time>
							{ item.campaign?.title && (
								<>
									<span
										className="eo-notif__sep"
										aria-hidden="true"
									>
										·
									</span>
									<CampaignTag
										campaign={ item.campaign }
										size="sm"
									/>
								</>
							) }
						</span>
						{ actions && (
							<span
								className="eo-notif__actions"
								role="group"
								aria-label={ item.title }
							>
								{ actions }
							</span>
						) }
					</>
				}
				actions={
					<>
						{ isUnread && (
							<IconButton
								icon={ IconCheck }
								size="sm"
								label={ __( 'Mark as read', 'editorialorbit' ) }
								onClick={ () => readOne( item ) }
							/>
						) }
						{ item.link && (
							<IconButton
								icon={ IconChevronRight }
								size="sm"
								label={ __( 'Open', 'editorialorbit' ) }
								onClick={ () => openItem( item ) }
							/>
						) }
					</>
				}
			/>
		);
	};

	const renderPanel = () => {
		const firstPage = requested === 1;
		if (
			( status === 'idle' || status === 'loading' ) &&
			( firstPage || ! items.length )
		) {
			return (
				<List
					variant="flush"
					busy
					label={ __( 'Notifications', 'editorialorbit' ) }
				/>
			);
		}
		if ( status === 'error' && ( firstPage || ! items.length ) ) {
			return (
				<EmptyState
					size="inline"
					message={ errorMessage(
						error,
						__(
							'Couldn’t load notifications. Check your connection and try again.',
							'editorialorbit'
						)
					) }
					action={
						<Button
							variant="secondary"
							onClick={ () => {
								setRequested( 1 );
								store.load( { ...tabQuery( tab ), page: 1 } );
							} }
						>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				/>
			);
		}
		if ( ! items.length ) {
			return (
				<EmptyState
					size="page"
					kind="done"
					illustration="all-caught-up"
					className="eo-notif-empty"
					message={
						tab === 'mentions'
							? __(
									'No mentions yet. When someone @mentions you or replies to your comment, it shows up here.',
									'editorialorbit'
							  )
							: __( 'You’re all caught up.', 'editorialorbit' )
					}
				/>
			);
		}
		return (
			<div className="eo-notif-groups">
				{ groupByDay( items, siteDate ).map( ( group ) => (
					<ListGroup
						key={ group.key }
						label={ dayLabel( group.key ) }
						headingLevel={ 3 }
						className="eo-notif-group"
					>
						<List variant="flush">
							{ group.items.map( renderItem ) }
						</List>
					</ListGroup>
				) ) }
				{ page < totalPages && (
					<div className="eo-notif-more">
						<Button
							variant="tertiary"
							loading={ status === 'loading' }
							onClick={ onShowEarlier }
						>
							{ __( 'Show earlier', 'editorialorbit' ) }
						</Button>
					</div>
				) }
			</div>
		);
	};

	return (
		<Tabs
			variant="panel"
			selectedId={ tab }
			onSelect={ ( id ) => {
				setTab( id );
				rememberTab( id );
			} }
		>
			<Drawer
				open={ open }
				onOpenChange={ setOpen }
				title={ __( 'Notifications', 'editorialorbit' ) }
				titleMeta={
					unread > 0 ? (
						<span className="eo-notif-count">
							{ sprintf(
								/* translators: %s: number of unread notifications. */
								__( '%s new', 'editorialorbit' ),
								unread > 99 ? '99+' : unread
							) }
						</span>
					) : null
				}
				size="sm"
				finalFocus={ bellRef }
				// Up and Down move between rows; Tab still reaches the actions.
				onKeyDown={ onRowsKeyDown }
				className="eo-notif-drawer"
				toolbar={
					<div className="eo-notif-toolbar">
						<TabList aria-label={ __( 'Show', 'editorialorbit' ) }>
							<Tab id="unread">
								{ __( 'Unread', 'editorialorbit' ) }
							</Tab>
							<Tab id="mentions">
								{ __( 'Mentions', 'editorialorbit' ) }
							</Tab>
							<Tab id="all">
								{ __( 'All', 'editorialorbit' ) }
							</Tab>
						</TabList>
						<Button
							variant="link"
							size="sm"
							disabled={ unread === 0 }
							onClick={ onMarkAll }
						>
							{ __( 'Mark all as read', 'editorialorbit' ) }
						</Button>
					</div>
				}
				footer={
					<a
						className="eo-notif-settings"
						href="profile.php#eo-notifications"
					>
						{ __( 'Notification settings', 'editorialorbit' ) }
					</a>
				}
			>
				<TabPanel tabId="unread">
					{ tab === 'unread' && renderPanel() }
				</TabPanel>
				<TabPanel tabId="mentions">
					{ tab === 'mentions' && renderPanel() }
				</TabPanel>
				<TabPanel tabId="all">
					{ tab === 'all' && renderPanel() }
				</TabPanel>
			</Drawer>
		</Tabs>
	);
}
