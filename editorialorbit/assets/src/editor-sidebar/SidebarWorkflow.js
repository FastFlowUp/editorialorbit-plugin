/**
 * The Steps panel of the block editor's EditorialOrbit sidebar for a post edited in WordPress
 * instead (M1-T35, EO-WF-005, R197), and the Publish lock that goes with it.
 *
 * The panel is read-only, like the Classic Editor notice (R64e, EO-WF-032 AC4): where the task
 * is in its steps, who has it and when it's due, the approval check and the checklist. Step
 * actions stay on the task page ("Open the task"). Two things can be done here:
 * - "Publish without approval…" (administrators with `eorb_override_gate`, EO-WF-019): the
 *   one-time pass unlocks Publish here, then WordPress's own button publishes;
 * - "Edit in EditorialOrbit again…" (people with `eorb_detach_post`, EO-WF-031 AC4): saves
 *   unsaved changes, moves the post back and opens the task page's Write tab.
 *
 * GateLock locks Publish and Schedule while the approval check hasn't passed (publishGuard.js;
 * Save draft keeps working), says why in an editor notice and in the pre-publish panel, and
 * announces "Approved by … You can now publish." when it unlocks (TC-WF-005d).
 */
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { useDispatch, useSelect } from '@wordpress/data';
import { PluginPrePublishPanel } from '@wordpress/editor';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Banner, Button, StepsList } from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import ChecklistRows from '../task/checklist/ChecklistRows';
import { checklistItems } from '../task/checklist/model';
import { progressText, stepsFromRun } from '../task/model';
import { OverrideDialog, OverrideLink } from '../task/publish/OverrideDialog';
import { MoveBackDialog } from '../task/write/MoveToWordPress';
import { guardPublish } from './publishGuard';
import {
	isLocked,
	lockReason,
	taskWithRun,
	unlockedMessage,
	useChecklist,
} from './workflow';

export const NOTICE = 'editorialorbit-editing-in-wordpress';

/**
 * The saved status and whether this person can publish the post (the button WordPress shows
 * is Publish/Schedule, not Submit for Review).
 *
 * @return {{status: string, canPublish: boolean}} Post state.
 */
function usePostState() {
	return useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const post = editor?.getCurrentPost?.() || {};
		return {
			status: String( post.status || '' ),
			canPublish: Boolean( post?._links?.[ 'wp:action-publish' ] ),
		};
	}, [] );
}

/**
 * Locks Publish and Schedule while the approval check hasn't passed, keeps the editor notice
 * up to date and announces the unlock. Renders nothing.
 *
 * @param {Object} props
 * @param {Object} props.state useEditorWorkflow().
 * @return {null} Nothing.
 */
export function GateLock( { state } ) {
	const { status, canPublish } = usePostState();
	const gate = state.data?.gate || null;
	const locked = isLocked( {
		gate,
		failed: state.failed,
		status,
		canPublish,
	} );
	const reason = locked ? lockReason( gate, state.failed ) : '';
	const taskUrl = state.data?.task_page_url || '';
	const ready = ! ( state.loading && ! state.data );
	const broken = state.failed && ! state.data;
	const { createNotice, removeNotice } = useDispatch( 'core/notices' );
	const wasLocked = useRef( false );
	// Set when the unlock was just announced, so the notice that changes with it doesn't
	// speak over it in the same moment (TC-WF-005d).
	const announced = useRef( false );
	const { refresh } = state;

	useEffect( () => {
		if ( ! reason ) {
			return undefined;
		}
		return guardPublish( {
			reason,
			onBlocked: () => speak( reason, 'assertive' ),
		} );
	}, [ reason ] );

	useEffect( () => {
		if ( wasLocked.current && ! locked && gate?.passed ) {
			speak( unlockedMessage( state.data?.run ), 'polite' );
			announced.current = true;
		}
		wasLocked.current = locked;
		// Announce only on the change itself.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ locked ] );

	useEffect( () => {
		if ( ! ready ) {
			return;
		}
		const actions = [];
		if ( broken ) {
			actions.push( {
				label: __( 'Retry', 'editorialorbit' ),
				onClick: refresh,
			} );
		}
		if ( taskUrl ) {
			actions.push( {
				label: __( 'Open the task', 'editorialorbit' ),
				url: taskUrl,
			} );
		}
		const text = reason
			? `${ __( 'Editing in WordPress.', 'editorialorbit' ) } ${ reason }`
			: __(
					'Editing in WordPress. EditorialOrbit doesn’t update this post while it’s edited here.',
					'editorialorbit'
			  );
		createNotice( reason ? 'warning' : 'info', text, {
			id: NOTICE,
			isDismissible: ! reason,
			actions,
			speak: ! announced.current,
		} );
		announced.current = false;
	}, [ reason, taskUrl, ready, broken, refresh, createNotice ] );

	useEffect( () => () => removeNotice( NOTICE ), [ removeNotice ] );

	return null;
}

/**
 * The approval check in the pre-publish panel (SCR-WF-03), for when WordPress opens it.
 *
 * @param {Object}   props
 * @param {Object}   props.state useEditorWorkflow().
 * @param {Function} props.wrap  Puts the content inside an Orbit UI root.
 * @return {Element} Panel.
 */
export function GatePrePublish( { state, wrap } ) {
	const { status, canPublish } = usePostState();
	const gate = state.data?.gate || null;
	const reason = isLocked( {
		gate,
		failed: state.failed,
		status,
		canPublish,
	} )
		? lockReason( gate, state.failed )
		: '';
	const checklist = state.data?.run?.gate?.checklist || [];
	if ( ! gate?.applies && ! reason ) {
		return null;
	}

	return (
		<PluginPrePublishPanel
			title={ __( 'Approval check', 'editorialorbit' ) }
			initialOpen
		>
			{ wrap(
				<div className="eo-editor-sidebar__prepublish">
					<p className="eo-editor-sidebar__gate">
						{ reason || __( 'Approved', 'editorialorbit' ) }
					</p>
					{ checklist.length > 0 && (
						<ChecklistRows items={ checklistItems( checklist ) } />
					) }
				</div>
			) }
		</PluginPrePublishPanel>
	);
}

/**
 * The Steps panel's content.
 *
 * @param {Object} props
 * @param {number} props.postId Post.
 * @param {Object} props.state  useEditorWorkflow().
 * @return {Element} Panel body.
 */
export function SidebarWorkflow( { postId, state } ) {
	const { status, canPublish } = usePostState();
	const content = useSelect(
		( select ) =>
			select( 'core/editor' )?.getEditedPostAttribute?.( 'content' ) ||
			'',
		[]
	);
	const dirty = useSelect(
		( select ) => Boolean( select( 'core/editor' )?.isEditedPostDirty?.() ),
		[]
	);
	const { savePost } = useDispatch( 'core/editor' );
	const [ dialog, setDialog ] = useState( '' );
	const task = taskWithRun( state.data );
	const run = task?.run || null;
	const gate = state.data?.gate || null;
	const checklist = useChecklist( {
		postId,
		initial: run?.gate?.checklist,
		content,
	} );

	if ( state.loading && ! state.data ) {
		return (
			<p className="eo-editor-sidebar__muted">
				{ __( 'Loading the steps…', 'editorialorbit' ) }
			</p>
		);
	}

	if ( state.failed && ! state.data ) {
		return (
			<Banner
				kind="error"
				actions={
					<Button
						variant="secondary"
						size="sm"
						onClick={ state.refresh }
					>
						{ __( 'Retry', 'editorialorbit' ) }
					</Button>
				}
			>
				{ __(
					'Couldn’t load the steps. Publishing stays locked.',
					'editorialorbit'
				) }
			</Banner>
		);
	}

	const locked = isLocked( {
		gate,
		failed: state.failed,
		status,
		canPublish,
	} );
	const reason = locked ? lockReason( gate, state.failed ) : '';
	const steps = stepsFromRun( run );
	const canOverride = Boolean(
		locked && run?.available_actions?.includes( 'override' )
	);
	const taskUrl = state.data?.task_page_url || '';

	return (
		<div className="eo-editor-sidebar__workflow">
			{ reason && (
				<Banner kind="warning" className="eo-editor-sidebar__lock">
					{ reason }
				</Banner>
			) }

			{ canOverride && (
				<p className="eo-editor-sidebar__links">
					<OverrideLink onClick={ () => setDialog( 'override' ) } />
				</p>
			) }

			{ ! task && (
				<p className="eo-editor-sidebar__muted">
					{ __(
						'You can’t see this post’s task.',
						'editorialorbit'
					) }
				</p>
			) }

			{ task && run && steps.length > 0 && (
				<>
					<p className="eo-editor-sidebar__progress">
						<span className="eo-editor-sidebar__workflow-name">
							{ run.workflow?.name || run.workflow_name }
						</span>
						<span>{ progressText( run ) }</span>
					</p>
					<StepsList steps={ steps } />
					<p className="eo-editor-sidebar__muted">
						{ __(
							'Step actions are on the task page.',
							'editorialorbit'
						) }
					</p>
				</>
			) }

			{ task && ( ! run || steps.length === 0 ) && (
				<p className="eo-editor-sidebar__muted">
					{ __(
						'No steps for this post. Updates are allowed.',
						'editorialorbit'
					) }
				</p>
			) }

			{ checklist.list.length > 0 && (
				<ChecklistRows
					variant="check"
					title={ __( 'Checks', 'editorialorbit' ) }
					busy={ checklist.busy }
					items={ checklistItems( checklist.list, {
						showWhen: true,
					} ) }
				/>
			) }

			{ ( taskUrl || state.data?.can?.reattach ) && (
				<p className="eo-editor-sidebar__links">
					{ taskUrl && (
						<a href={ taskUrl }>
							{ __( 'Open the task', 'editorialorbit' ) }
						</a>
					) }
					{ state.data?.can?.reattach && (
						<Button
							variant="link"
							size="sm"
							onClick={ () => setDialog( 'reattach' ) }
						>
							{ __(
								'Edit in EditorialOrbit again…',
								'editorialorbit'
							) }
						</Button>
					) }
				</p>
			) }

			{ canOverride && (
				<OverrideDialog
					task={ task }
					open={ dialog === 'override' }
					onOpenChange={ ( open ) => ! open && setDialog( '' ) }
					onConfirm={ async ( reasonText ) => {
						try {
							await apiFetch( {
								path: `/editorialorbit/v1/tasks/${ task.id }/gate/override`,
								method: 'POST',
								data: { reason: reasonText },
							} );
						} catch ( error ) {
							throw new Error( errorMessage( error ) );
						}
						setDialog( '' );
						await state.refresh();
					} }
				/>
			) }

			{ state.data?.can?.reattach && (
				<MoveBackDialog
					open={ dialog === 'reattach' }
					onOpenChange={ ( open ) => ! open && setDialog( '' ) }
					onConfirm={ async () => {
						let result;
						try {
							// The post's saved text is what moves back.
							if ( dirty ) {
								await savePost();
							}
							result = await apiFetch( {
								path: `/editorialorbit/v1/tasks/${ task.id }/reattach`,
								method: 'POST',
								data: { confirm: true },
							} );
						} catch ( error ) {
							throw new Error( errorMessage( error ) );
						}
						window.location.assign( result?.edit_url || taskUrl );
					} }
				/>
			) }
		</div>
	);
}
