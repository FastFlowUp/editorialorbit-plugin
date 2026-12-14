/**
 * The EditorialOrbit sidebar in the block editor for detached posts (EO-BRF-002 AC1,
 * TC-BRF-002k, M1-T49): the task's brief, read-only, the same view as the Write tab's Brief
 * panel (`task/brief/BriefView`), with the length against the target word count and a link
 * back to the task. Enqueued by `Modules/Briefs/Editor/DetachedBriefSidebar` only on detached
 * posts the person can read the brief of, with `window.editorialOrbitEditorSidebar`
 * (`{taskId, taskUrl}`).
 *
 * M1-T35 adds the Steps panel to the same sidebar (R197): enqueued by
 * `Modules/Workflows/Editor/DetachedEditorSidebar` on posts moved to WordPress with
 * `window.editorialOrbitEditorWorkflow` (`{postId}`), it reads `GET /editor/{post_id}` and
 * locks Publish and Schedule until the approval check passes (SidebarWorkflow.js). Each panel
 * shows only when its script data is there, so either module can be off.
 *
 * M3-T24 adds the ✦ AI panel (ai.js) when the AI module sends
 * `window.editorialOrbitEditorAi` (`{postId, taskId}`).
 */
import apiFetch from '@wordpress/api-fetch';
import { PanelBody } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { PluginSidebar, PluginSidebarMoreMenuItem } from '@wordpress/editor';
import { speak } from '@wordpress/a11y';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { IconAI, OrbitRoot } from '@editorialorbit/ui';
import { wpDateAdapter, wpMessages } from '@editorialorbit/ui/wp';
import { BriefView } from '../task/brief/BriefView';
import { noBrief } from '../task/brief/model';
import '../task/brief/brief.scss';
import { GateLock, GatePrePublish, SidebarWorkflow } from './SidebarWorkflow';
import { useEditorWorkflow } from './workflow';
import { SidebarAi } from './ai';
import './editor-sidebar.scss';

const SIDEBAR = 'eorb-sidebar';

/**
 * Words in the post's HTML (for the length meter).
 *
 * @param {string} html Post content.
 * @return {number} Words.
 */
export function wordsIn( html ) {
	const text = String( html || '' )
		.replace( /<!--[\s\S]*?-->/g, ' ' )
		.replace( /<[^>]+>/g, ' ' )
		.replace( /&nbsp;|&#160;/g, ' ' )
		.trim();
	return text ? text.split( /\s+/ ).length : 0;
}

/**
 * The brief, loaded once.
 *
 * @param {Object} props
 * @param {number} props.taskId  Task.
 * @param {string} props.taskUrl The task page, on the Write tab.
 * @return {Element} Panel body.
 */
export function SidebarBrief( { taskId, taskUrl } ) {
	const [ state, setState ] = useState( { status: 'loading' } );
	const content = useSelect(
		( select ) =>
			select( 'core/editor' )?.getEditedPostAttribute?.( 'content' ) ||
			'',
		[]
	);

	useEffect( () => {
		let live = true;
		apiFetch( { path: `/editorialorbit/v1/tasks/${ taskId }/brief` } ).then(
			( brief ) => live && setState( { status: 'ready', brief } ),
			( error ) =>
				live &&
				setState(
					noBrief( error ) ? { status: 'empty' } : { status: 'error' }
				)
		);
		return () => {
			live = false;
		};
	}, [ taskId ] );

	let body;
	if ( state.status === 'loading' ) {
		body = (
			<p className="eo-brief__muted">
				{ __( 'Loading the brief…', 'editorialorbit' ) }
			</p>
		);
	} else if ( state.status === 'error' ) {
		body = (
			<p className="eo-brief__muted">
				{ __( 'Couldn’t load the brief.', 'editorialorbit' ) }
			</p>
		);
	} else if ( state.status === 'empty' ) {
		body = (
			<p className="eo-brief__muted">
				{ __( 'No brief yet.', 'editorialorbit' ) }
			</p>
		);
	} else {
		body = <BriefView brief={ state.brief } words={ wordsIn( content ) } />;
	}

	return (
		<div className="eo-root eo-editor-sidebar">
			<div className="eo-brief">
				{ body }
				{ taskUrl && (
					<p className="eo-brief__byline">
						<a href={ taskUrl }>
							{ __( 'Open the task', 'editorialorbit' ) }
						</a>
					</p>
				) }
			</div>
		</div>
	);
}

/**
 * Orbit UI's root for content inside the block editor (OrbitRoot, R62d).
 *
 * @param {Element} children  Content.
 * @param {string}  className Extra class.
 * @return {Element} Root.
 */
export function orbit( children, className = 'eo-editor-sidebar' ) {
	return (
		<OrbitRoot
			className={ className }
			messages={ wpMessages() }
			announce={ ( message, politeness ) => speak( message, politeness ) }
			dateAdapter={ wpDateAdapter() }
		>
			{ children }
		</OrbitRoot>
	);
}

/**
 * The Steps panel and the Publish lock: one read of `GET /editor/{post_id}` shared by both.
 *
 * @param {Object} props
 * @param {number} props.postId Post.
 * @return {Element} Panel.
 */
function WorkflowPanel( { postId } ) {
	const state = useEditorWorkflow( postId );
	return (
		<>
			<GateLock state={ state } />
			<GatePrePublish state={ state } wrap={ orbit } />
			<PluginSidebar
				name={ SIDEBAR }
				title={ __( 'EditorialOrbit', 'editorialorbit' ) }
				icon="media-document"
			>
				<PanelBody
					title={ __( 'Steps', 'editorialorbit' ) }
					initialOpen
				>
					{ orbit(
						<SidebarWorkflow postId={ postId } state={ state } />
					) }
				</PanelBody>
				<BriefPanel />
				<AiSidebarPanel />
			</PluginSidebar>
		</>
	);
}

/**
 * The ✦ AI panel, when the AI module sent its data (M3-T24).
 *
 * @return {Element|null} Panel.
 */
function AiSidebarPanel() {
	const data = window.editorialOrbitEditorAi || {};
	const postId = Number( data.postId ) || 0;
	const taskId = Number( data.taskId ) || 0;
	if ( ! postId || ! taskId ) {
		return null;
	}
	return (
		<PanelBody
			title={
				<span className="eo-editor-sidebar__ai-title">
					<IconAI size={ 16 } aria-hidden="true" />
					{ __( 'AI', 'editorialorbit' ) }
				</span>
			}
			initialOpen={ false }
		>
			{ orbit(
				<SidebarAi postId={ postId } taskId={ taskId } />,
				'eo-editor-sidebar eo-editor-sidebar--ai'
			) }
		</PanelBody>
	);
}

/**
 * The Brief panel, when the Briefs module sent its data.
 *
 * @return {Element|null} Panel.
 */
function BriefPanel() {
	const data = window.editorialOrbitEditorSidebar || {};
	const taskId = Number( data.taskId ) || 0;
	if ( ! taskId ) {
		return null;
	}
	return (
		<PanelBody title={ __( 'Brief', 'editorialorbit' ) } initialOpen>
			<SidebarBrief
				taskId={ taskId }
				taskUrl={ String( data.taskUrl || '' ) }
			/>
		</PanelBody>
	);
}

function Sidebar() {
	const workflow = window.editorialOrbitEditorWorkflow || {};
	const postId = Number( workflow.postId ) || 0;
	const brief = Number( window.editorialOrbitEditorSidebar?.taskId ) || 0;
	const ai = Number( window.editorialOrbitEditorAi?.taskId ) || 0;
	if ( ! postId && ! brief && ! ai ) {
		return null;
	}
	return (
		<>
			<PluginSidebarMoreMenuItem target={ SIDEBAR }>
				{ __( 'EditorialOrbit', 'editorialorbit' ) }
			</PluginSidebarMoreMenuItem>
			{ postId ? (
				<WorkflowPanel postId={ postId } />
			) : (
				<PluginSidebar
					name={ SIDEBAR }
					title={ __( 'EditorialOrbit', 'editorialorbit' ) }
					icon="media-document"
				>
					<BriefPanel />
					<AiSidebarPanel />
				</PluginSidebar>
			) }
		</>
	);
}

if (
	typeof window !== 'undefined' &&
	( window.editorialOrbitEditorSidebar ||
		window.editorialOrbitEditorWorkflow ||
		window.editorialOrbitEditorAi )
) {
	registerPlugin( 'editorialorbit-sidebar', { render: Sidebar } );
}
