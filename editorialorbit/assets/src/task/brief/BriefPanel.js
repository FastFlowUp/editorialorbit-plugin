/**
 * The Brief panel beside the draft (M1-T47; SCR-BRF-02, SCR-BRF-04, EO-BRF-001,
 * EO-BRF-007), opened from **Brief** on the Write strip.
 *
 * - No brief: "This task has no brief yet." and **Add brief** for people who can edit the
 *   task; "No brief yet." for everyone else (TC-BRF-002e, TC-BRF-002f).
 * - A brief: "Updated since you started" when it changed after drafting started, with Show
 *   changes; opening the panel records the version as seen (`POST …/brief/seen`,
 *   TC-BRF-007c). Then the brief (BriefView), **Edit brief** (SCR-BRF-01), Delete brief for
 *   its author or `eorb_edit_all_tasks` (BRF rule 1), its History (EO-BRF-007 AC1) and
 *   Brief comments: task comments tagged `brief` (EO-BRF-007 AC3).
 *
 * - **Start drafting** (EO-BRF-004, M1-T49) for the assignee while the task is in Draft and
 *   writing hasn't started: records the brief version, creates the post if needed and tells
 *   the task page (`editorialorbit:task-updated`). Required sections still empty are listed
 *   first; a refusal (`409 eorb_brief_incomplete`) lists them too.
 * - Links: `rail=brief&brief=edit` opens the form once (SCR-BRF-01).
 * - Campaign brief (EO-BRF-008 AC3): `task.campaign_brief` (the nearest campaign brief,
 *   from `GET /tasks/{id}`) shows as a "Campaign brief" link above the task brief.
 *
 * Seam: the add choices of SCR-BRF-04 beyond the post type's template (upload, AI M3) go
 * in the empty state.
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	Fold,
	SkeletonText,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { shortDate } from '../../common/dates';
import { CommentsPanel } from '../../common/comments/CommentsPanel';
import { briefLink, withoutBriefEdit } from '../url';
import { briefCalls } from './api';
import { BriefEditor } from './BriefEditor';
import { BriefHistory } from './BriefHistory';
import { BriefView } from './BriefView';
import { missingText, needsSeen, showUpdatedNotice } from './model';
import { useBrief } from './store';
import './brief.scss';

/**
 * "Standard brief · by Maya Chen, 2 Nov".
 *
 * @param {Object} brief Brief.
 * @param {Object} dates Date adapter.
 * @return {string} Byline.
 */
function byline( brief, dates ) {
	const who = brief.author?.name;
	const when = shortDate( dates, brief.created_at );
	const by =
		who && when
			? sprintf(
					/* translators: 1: person, 2: date. */
					__( 'by %1$s, %2$s', 'editorialorbit' ),
					who,
					when
			  )
			: '';
	return [ brief.template?.name, by ].filter( Boolean ).join( ' · ' );
}

/**
 * @param {Object}      props
 * @param {Object}      props.task    The task (`id`).
 * @param {Function}    props.api     Fetcher from createApi().
 * @param {Object}      [props.boot]  Boot data (`can.view_activity`, REST root).
 * @param {number|null} [props.words] Words in the draft now.
 * @return {Element} The panel body.
 */
export function BriefPanel( { task, api, boot, words = null } ) {
	const taskId = task.id;
	const calls = useMemo( () => briefCalls( api ), [ api ] );
	const { state, load, setBrief, setEmpty } = useBrief( taskId, calls );
	const toast = useToast();
	const dates = useDateAdapter();
	const [ editing, setEditing ] = useState( false );
	const [ editKey, setEditKey ] = useState( 0 );
	const [ confirmDelete, setConfirmDelete ] = useState( false );
	const [ historyOpen, setHistoryOpen ] = useState( false );
	const [ commentCount, setCommentCount ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ starting, setStarting ] = useState( false );
	const [ startError, setStartError ] = useState( null );
	const seenFor = useRef( 0 );
	const linked = useRef( false );

	const brief = state.status === 'ready' ? state.brief : null;

	// Opening the brief records it as seen; the notice stays until the panel closes.
	useEffect( () => {
		if (
			! brief ||
			! needsSeen( brief ) ||
			seenFor.current === brief.version
		) {
			return;
		}
		seenFor.current = brief.version;
		if ( showUpdatedNotice( brief ) ) {
			setNotice( {
				name: brief.updated_by?.name || '',
				at: brief.updated_at,
			} );
		}
		calls.seen( taskId ).then(
			( result ) =>
				setBrief( {
					...brief,
					seen_version: result?.seen_version ?? brief.version,
					updated_since_start: false,
				} ),
			() => {}
		);
	}, [ brief, calls, taskId, setBrief ] );

	const openEditor = () => {
		setEditKey( ( key ) => key + 1 );
		setEditing( true );
	};

	// `brief=edit` (SCR-BRF-01 links) opens the form once, then leaves the URL.
	const ready = state.status === 'ready' || state.status === 'empty';
	const editable = brief ? brief.can_edit : state.empty?.canEdit;
	useEffect( () => {
		if ( ! ready || linked.current || typeof window === 'undefined' ) {
			return;
		}
		linked.current = true;
		if ( ! briefLink( window.location.search ).edit ) {
			return;
		}
		window.history.replaceState(
			window.history.state,
			'',
			withoutBriefEdit( window.location.href )
		);
		if ( editable ) {
			setEditKey( ( key ) => key + 1 );
			setEditing( true );
		}
	}, [ ready, editable ] );

	const startDrafting = async () => {
		setStarting( true );
		setStartError( null );
		try {
			const result = await calls.startDrafting( taskId );
			setBrief( {
				...brief,
				drafting_started: true,
				can_start_drafting: false,
			} );
			// The task page reloads the task (TASK_UPDATED_EVENT of common/stores/plan.js).
			if ( result?.task ) {
				window.dispatchEvent(
					new window.CustomEvent( 'editorialorbit:task-updated', {
						detail: { task: result.task },
					} )
				);
			}
			toast.show( {
				variant: 'success',
				message: __( 'Drafting started', 'editorialorbit' ),
			} );
		} catch ( caught ) {
			const missing = caught?.data?.missing;
			setStartError( {
				message: errorMessage(
					caught,
					__( 'Writing couldn’t start. Try again.', 'editorialorbit' )
				),
				missing: missingText( missing ),
			} );
		} finally {
			setStarting( false );
		}
	};

	const remove = async () => {
		try {
			await calls.remove( taskId );
		} catch ( caught ) {
			throw new Error(
				errorMessage(
					caught,
					__( 'The brief couldn’t be deleted.', 'editorialorbit' )
				)
			);
		}
		setEmpty( { template: brief.template, canEdit: brief.can_edit } );
		setNotice( null );
		toast.show( {
			variant: 'success',
			message: __( 'Brief deleted', 'editorialorbit' ),
		} );
	};

	if ( state.status === 'idle' || state.status === 'loading' ) {
		return (
			<div className="eo-brief" aria-busy="true">
				<SkeletonText
					lines={ 6 }
					label={ __( 'Loading the brief', 'editorialorbit' ) }
				/>
			</div>
		);
	}

	if ( state.status === 'error' ) {
		return (
			<div className="eo-brief">
				<Banner
					kind="error"
					actions={
						<Button variant="secondary" size="sm" onClick={ load }>
							{ __( 'Retry', 'editorialorbit' ) }
						</Button>
					}
				>
					{ __( 'Couldn’t load the brief.', 'editorialorbit' ) }
				</Banner>
			</div>
		);
	}

	const template = brief ? brief.template : state.empty?.template;
	const canEdit = brief ? brief.can_edit : state.empty?.canEdit;

	const editor = canEdit && template && (
		<BriefEditor
			key={ editKey }
			open={ editing }
			onOpenChange={ setEditing }
			taskId={ taskId }
			template={ template }
			brief={ brief }
			calls={ calls }
			onSaved={ ( saved ) => {
				seenFor.current = saved.version; // Your own save needs no notice.
				setBrief( saved );
			} }
		/>
	);

	const campaignBrief = task.campaign_brief?.url ? (
		<p className="eo-brief__campaign">
			<a href={ task.campaign_brief.url }>
				{ __( 'Campaign brief', 'editorialorbit' ) }
			</a>
			<span className="eo-brief__campaign-name">
				{ ' · ' }
				{ task.campaign_brief.title }
			</span>
		</p>
	) : null;

	if ( ! brief ) {
		return (
			<div className="eo-brief eo-brief--empty">
				{ campaignBrief }
				<p className="eo-brief__intro">
					{ canEdit
						? __( 'This task has no brief yet.', 'editorialorbit' )
						: __( 'No brief yet.', 'editorialorbit' ) }
				</p>
				{ canEdit && template && (
					<Button variant="primary" onClick={ openEditor }>
						{ __( 'Add brief', 'editorialorbit' ) }
					</Button>
				) }
				{ editor }
			</div>
		);
	}

	const canSeeHistory = boot?.can?.view_activity !== false;

	return (
		<div className="eo-brief">
			{ campaignBrief }
			{ notice && (
				<Banner
					kind="info"
					className="eo-brief__notice"
					title={ __(
						'Updated since you started.',
						'editorialorbit'
					) }
					actions={
						canSeeHistory ? (
							<Button
								variant="link"
								size="sm"
								onClick={ () => setHistoryOpen( true ) }
							>
								{ __( 'Show changes', 'editorialorbit' ) }
							</Button>
						) : undefined
					}
				>
					{ notice.name
						? sprintf(
								/* translators: 1: person, 2: date. */
								__(
									'%1$s changed it on %2$s.',
									'editorialorbit'
								),
								notice.name,
								shortDate( dates, notice.at )
						  )
						: '' }
				</Banner>
			) }
			<BriefView brief={ brief } words={ words } />
			{ startError && (
				<Banner
					kind="error"
					className="eo-brief__notice"
					title={ startError.message }
				>
					{ startError.missing
						? sprintf(
								/* translators: %s: list of brief sections, e.g. "Legal notes, Audience". */
								__( 'Still to fill in: %s', 'editorialorbit' ),
								startError.missing
						  )
						: '' }
				</Banner>
			) }
			{ brief.can_start_drafting && ! startError && (
				<p className="eo-brief__start-hint">
					{ missingText( brief.missing_required )
						? sprintf(
								/* translators: %s: list of brief sections, e.g. "Legal notes, Audience". */
								__(
									'Fill in before writing starts: %s',
									'editorialorbit'
								),
								missingText( brief.missing_required )
						  )
						: __(
								'Ready when you are. Starting records this version of the brief.',
								'editorialorbit'
						  ) }
				</p>
			) }
			<div className="eo-brief__actions">
				{ brief.can_start_drafting && (
					<Button
						variant="primary"
						size="sm"
						loading={ starting }
						onClick={ startDrafting }
					>
						{ __( 'Start drafting', 'editorialorbit' ) }
					</Button>
				) }
				{ brief.can_edit ? (
					<Button
						variant="secondary"
						size="sm"
						onClick={ openEditor }
					>
						{ __( 'Edit brief', 'editorialorbit' ) }
					</Button>
				) : (
					<span className="eo-brief__readonly">
						{ __( 'View only', 'editorialorbit' ) }
					</span>
				) }
				{ brief.can_delete && (
					<Button
						variant="danger-secondary"
						size="sm"
						onClick={ () => setConfirmDelete( true ) }
					>
						{ __( 'Delete brief', 'editorialorbit' ) }
					</Button>
				) }
			</div>
			<p className="eo-brief__byline">{ byline( brief, dates ) }</p>
			<div className="eo-brief__folds">
				{ canSeeHistory && (
					<Fold
						title={ __( 'History', 'editorialorbit' ) }
						headingLevel={ 3 }
						variant="plain"
						lazy
						open={ historyOpen }
						onOpenChange={ setHistoryOpen }
					>
						<BriefHistory brief={ brief } calls={ calls } />
					</Fold>
				) }
				<Fold
					title={
						commentCount === null
							? __( 'Brief comments', 'editorialorbit' )
							: sprintf(
									/* translators: %d: number of comments. */
									__(
										'Brief comments (%d)',
										'editorialorbit'
									),
									commentCount
							  )
					}
					headingLevel={ 3 }
					variant="plain"
				>
					<CommentsPanel
						taskId={ taskId }
						boot={ boot }
						tag="brief"
						onCountChange={ setCommentCount }
					/>
				</Fold>
			</div>
			{ editor }
			<Dialog
				open={ confirmDelete }
				onOpenChange={ setConfirmDelete }
				title={ __( 'Delete this brief?', 'editorialorbit' ) }
				description={ __(
					'The writer loses the brief. Its contents stay in the history.',
					'editorialorbit'
				) }
				primaryAction={ {
					label: __( 'Delete brief', 'editorialorbit' ),
					tone: 'danger',
					onAction: remove,
				} }
			/>
		</div>
	);
}

export default BriefPanel;
