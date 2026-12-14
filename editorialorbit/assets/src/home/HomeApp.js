/**
 * Home (SCR-CORE-05, M1-T77): the start page that answers "what do I do now?".
 *
 * Order of the blocks (ux-guidelines §2): setup checklist (people who can open Settings),
 * Waiting for your approval (approvers, when anything waits), My tasks with one Show
 * dropdown (Mine · My team · Following, `&show=`). Recently viewed sits in the right
 * column. No primary button on the page except the empty state's "New task".
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	IconClock,
	IconFile,
	IconSteps,
	Stat,
	StatGroup,
} from '@editorialorbit/ui';
import { ApprovalBlock } from './ApprovalBlock';
import { homeCalls } from './api';
import { useHomeDates } from './parts';
import { RecentCard } from './RecentCard';
import { SetupCard } from './SetupCard';
import { TaskBlock } from './TaskBlock';
import {
	SHOW_TABS,
	firstName,
	greeting,
	groupByDue,
	homeParts,
	leadLine,
	showFromSearch,
	urlForShow,
} from './utils';

/**
 * @param {Object}   props
 * @param {Object}   props.boot Boot data (`user`, `adminUrl`, `menu` …).
 * @param {Function} props.api  Fetcher from createApi().
 */
export function HomeApp( { boot, api } ) {
	const calls = useMemo( () => homeCalls( api ), [ api ] );
	const dates = useHomeDates();
	const userId = Number( boot.user?.id ) || 0;
	// `boot.can` (rest-api.md §1.5); older boot data only has the menu to go by.
	const isAdmin = boot.can
		? Boolean( boot.can.manage_settings )
		: ( boot.menu || [] ).some( ( item ) => item.slug === 'eorb-settings' );
	// Users without `eorb_approve` never see the approval block (SCR-CORE-05).
	const canApprove = boot.can ? Boolean( boot.can.approve ) : true;
	const adminBase = String( boot.adminUrl || '' ).replace( /\/?$/, '/' );

	const [ show, setShowState ] = useState( () =>
		showFromSearch( window.location.search )
	);
	const [ list, setList ] = useState( {
		status: 'loading',
		tasks: [],
	} );
	const [ home, setHome ] = useState( null );
	const [ approvals, setApprovals ] = useState( [] );
	const [ setupOpen, setSetupOpen ] = useState( false );

	const loadList = useCallback( async () => {
		setList( ( previous ) => ( { ...previous, status: 'loading' } ) );
		try {
			const data = await calls.home( SHOW_TABS[ show ] );
			setHome( data );
			setList( { status: 'ready', tasks: data.tasks || [] } );
		} catch ( error ) {
			setList( { status: 'error', tasks: [], error } );
		}
	}, [ calls, show ] );

	const loadApprovals = useCallback( async () => {
		if ( ! canApprove ) {
			setApprovals( [] );
			return;
		}
		try {
			const data = await calls.home( 'approvals' );
			setApprovals( data.tasks || [] );
			setHome( ( previous ) =>
				previous ? { ...previous, counts: data.counts } : data
			);
		} catch {
			setApprovals( [] );
		}
	}, [ calls, canApprove ] );

	useEffect( () => {
		loadList();
	}, [ loadList ] );

	useEffect( () => {
		loadApprovals();
	}, [ loadApprovals ] );

	// Back and forward restore the Show choice.
	useEffect( () => {
		const onPop = () =>
			setShowState( showFromSearch( window.location.search ) );
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [] );

	const setShow = useCallback( ( next ) => {
		setShowState( next );
		window.history.pushState(
			null,
			'',
			urlForShow( window.location.href, next )
		);
	}, [] );

	const reloadAll = useCallback( () => {
		loadApprovals();
		loadList();
	}, [ loadApprovals, loadList ] );

	// Tasks already in "Waiting for your approval" aren't listed twice (nothing twice, R48).
	const waitingIds = new Set( approvals.map( ( task ) => task.id ) );
	const shown =
		show === 'mine' && list.status === 'ready'
			? {
					...list,
					tasks: list.tasks.filter(
						( task ) => ! waitingIds.has( task.id )
					),
			  }
			: list;

	const dueToday =
		show === 'mine' && list.status === 'ready'
			? groupByDue( shown.tasks, dates ).find(
					( group ) => group.key === 'today'
			  )?.tasks.length || 0
			: 0;
	const lead = leadLine( {
		approvals: approvals.length,
		dueToday,
		myWork: home?.counts?.my_work || 0,
		setupOpen,
	} );

	const parts = homeParts( list.status, home );
	const name = boot.user?.firstName || firstName( boot.user?.name );

	return (
		<div className="eo-home">
			<header className="eo-home__greeting">
				<p className="eo-home__date">{ dates.longToday() }</p>
				<h1 className="eo-home__title">
					{ greeting( dates.hour(), name ) }
				</h1>
			</header>
			<p className="eo-home__lead">
				{ list.status === 'loading' && ! home ? ' ' : lead }
			</p>
			{ show === 'mine' && list.status === 'ready' && home && (
				// Today at a glance (R869): tinted numbers, each with its tile.
				<StatGroup className="eo-home__pulse">
					{ canApprove && (
						<Stat
							label={ __(
								'Waiting for your approval',
								'editorialorbit'
							) }
							value={ approvals.length }
							icon={ IconSteps }
							tint="lilac"
						/>
					) }
					<Stat
						label={ __( 'Due today', 'editorialorbit' ) }
						value={ dueToday }
						icon={ IconClock }
						tint="peach"
					/>
					<Stat
						label={ __( 'Your open tasks', 'editorialorbit' ) }
						value={ home?.counts?.my_work || 0 }
						icon={ IconFile }
						tint="sky"
					/>
				</StatGroup>
			) }

			<div className="eo-home__columns">
				<div className="eo-home__main">
					{ isAdmin && parts.setup && (
						<SetupCard
							boot={ boot }
							calls={ calls }
							setup={
								home ? home.setup_checklist || null : undefined
							}
							onOpen={ setSetupOpen }
						/>
					) }
					<ApprovalBlock
						tasks={ approvals }
						calls={ calls }
						adminUrl={ boot.adminUrl }
						onChanged={ reloadAll }
					/>
					<TaskBlock
						show={ show }
						onShow={ setShow }
						state={ shown }
						onRetry={ loadList }
						userId={ userId }
						newTaskUrl={ `${ adminBase }post-new.php` }
					/>
				</div>
				<aside className="eo-home__side">
					{ parts.recent && (
						<RecentCard
							items={ home?.recent || [] }
							adminUrl={ boot.adminUrl }
							loading={ ! home && list.status === 'loading' }
						/>
					) }
				</aside>
			</div>
		</div>
	);
}
