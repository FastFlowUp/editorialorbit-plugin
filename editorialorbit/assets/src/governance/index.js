/**
 * Governance in the browser (R54c; M3-T42, M3-T44): loaded by
 * Governance/ApprovalRecord/ApprovalRecordServiceProvider.php on the task page and on Settings.
 *
 * - Task page: ⋯ More › **Approval record** (SCR-WF-21), the Write tab's "Needs: …" line, and
 *   the missing-disclosure warning after Submit for review or Approve (read from the
 *   answer's `warnings.disclosures` through an apiFetch middleware, so the step dialogs need
 *   no change).
 * - Settings › Activity log: `window.editorialOrbit.governance.openApprovalExport()` opens
 *   **Export approval records**.
 *
 * `window.eorbGovernance`: `{can: {view_activity, manage_settings}, aiNoteVisible}`.
 */
import apiFetch from '@wordpress/api-fetch';
import { mount } from '@editorialorbit/ui/wp';
import { __ } from '@wordpress/i18n';
import { readBoot, shortcutsOn } from '../common/boot';
import { createApi } from '../common/api';
import { host } from './host';
import { missingDisclosures, runRequest } from './model';
import { GovernanceHost } from './GovernanceHost';
import { NeedsLine } from './NeedsLine';
import './governance.scss';

const data = window.eorbGovernance || {};
const can = data.can || {};
const root = ( window.editorialOrbit = window.editorialOrbit || {} );
const boot = readBoot();
const api = createApi( boot );

/**
 * Register with a page-wide registry now, or queue for when it exists.
 *
 * @param {string} key    `taskPage`.
 * @param {string} method Its register method.
 * @param {Object} item   Item.
 */
function register( key, method, item ) {
	if ( typeof root[ key ]?.[ method ] === 'function' ) {
		root[ key ][ method ]( item );
		return;
	}
	root[ key ] = root[ key ] || {};
	root[ key ].queue = [ ...( root[ key ].queue || [] ), item ];
}

/**
 * Open a dialog once a menu has handed focus back.
 *
 * @param {string} kind  Dialog.
 * @param {Object} props Props.
 */
function openLater( kind, props ) {
	window.setTimeout( () => host.open( kind, props || {} ), 0 );
}

root.governance = {
	openApprovalRecord: ( task ) => openLater( 'record', { task } ),
	openApprovalExport: () => openLater( 'export', {} ),
};

if ( can.view_activity ) {
	register( 'taskPage', 'registerMoreItem', {
		id: 'approval-record',
		label: __( 'Approval record…', 'editorialorbit' ),
		available: ( task ) => Boolean( task?.id ),
		onSelect: ( task ) => openLater( 'record', { task } ),
	} );
}

const needsLine = {
	key: 'disclosures',
	order: 10,
	render: ( props ) => <NeedsLine { ...props } />,
};
if ( typeof root.write?.registerLine === 'function' ) {
	root.write.registerLine( needsLine );
} else {
	root.write = root.write || {};
	root.write.lineQueue = [ ...( root.write.lineQueue || [] ), needsLine ];
}

// The missing-disclosure warning after submit or approve.
apiFetch.use( ( options, next ) => {
	const run = runRequest( options );
	const result = next( options );
	if ( ! run || options.parse === false ) {
		return result;
	}
	return result.then( ( answer ) => {
		const missing = missingDisclosures( answer );
		if ( missing.length ) {
			openLater( 'warning', { missing } );
		}
		return answer;
	} );
} );

const node = document.createElement( 'div' );
node.className = 'eo-governance-host';
document.body.appendChild( node );
mount( node, <GovernanceHost api={ api } boot={ boot } />, {
	shortcutsEnabled: shortcutsOn( boot ),
} );
