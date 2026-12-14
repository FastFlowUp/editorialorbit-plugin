/**
 * Templates in the browser (M1-T110; EO-PLAN-029, SCR-PLAN-14, SCR-PLAN-15). Loaded by
 * PlanPro/Templates/TemplatesAssets.php on every EditorialOrbit screen that shows "+ New",
 * for people who can use templates. It fills the free plugin's seams:
 *
 * - "+ New › Start from template…" opens the picker (`newButton.registerItem`, id `template`,
 *   which replaces the link to Settings).
 * - Settings › Templates shows Campaign and Task templates above Brief templates
 *   (`settings.registerTemplates`).
 * - The task page More menu gets "Save as template…" (`taskPage.registerMoreItem`).
 * - `window.editorialOrbit.templates.openSave( source )` / `openStart( { templateId? } )`, used
 *   by the campaign page's ⋯ More.
 *
 * `window.eorbTemplates`: `{can:{manage_campaigns, create_tasks, manage_settings}, settingsUrl,
 * today}`.
 */
import { Suspense, lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { IconCopy, SkeletonText } from '@editorialorbit/ui';
import { mount } from '@editorialorbit/ui/wp';
import { readBoot, shortcutsOn } from '../common/boot';
import { createApi } from '../common/api';
import { host } from './host';
import { TemplatesHost } from './TemplatesHost';
import './templates.scss';

const TemplatesCard = lazy( () =>
	import( /* webpackChunkName: "templates-settings" */ './TemplatesCard' )
);

const data = window.eorbTemplates || {};
const can = data.can || {};
const root = ( window.editorialOrbit = window.editorialOrbit || {} );

/**
 * Register with a page-wide registry now, or queue for when it exists.
 *
 * @param {string} key    `newButton` or `taskPage`.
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
 * Open a dialog once the menu that asked for it has closed and handed focus back, so the
 * dialog (in this bundle's own root) doesn't take that as a click outside and close.
 *
 * @param {string} kind  `save` or `start`.
 * @param {Object} props Dialog props.
 */
function openLater( kind, props ) {
	window.setTimeout( () => host.open( kind, props || {} ), 0 );
}

root.templates = {
	openSave: ( source ) => openLater( 'save', source ),
	openStart: ( options ) => openLater( 'start', options ),
	onEvent: host.onEvent,
};

if ( can.create_tasks || can.manage_campaigns ) {
	register( 'newButton', 'registerItem', {
		id: 'template',
		label: __( 'Start from template…', 'editorialorbit' ),
		icon: IconCopy,
		onSelect: () => openLater( 'start', {} ),
	} );
}

if ( can.manage_campaigns ) {
	register( 'taskPage', 'registerMoreItem', {
		id: 'save-template',
		label: __( 'Save as template…', 'editorialorbit' ),
		available: ( task ) => Boolean( task?.id ),
		onSelect: ( task ) =>
			openLater( 'save', {
				type: 'task',
				id: task.id,
				title: task.title || task.display_title || '',
			} ),
	} );
}

if ( typeof root.settings?.registerTemplates === 'function' ) {
	root.settings.registerTemplates( ( { api } ) => (
		<Suspense
			fallback={
				<SkeletonText
					lines={ 3 }
					label={ __( 'Loading templates', 'editorialorbit' ) }
				/>
			}
		>
			<TemplatesCard api={ api } can={ can } />
		</Suspense>
	) );
}

const node = document.createElement( 'div' );
node.className = 'eo-templates-host';
document.body.appendChild( node );
const boot = readBoot();
mount( node, <TemplatesHost api={ createApi( boot ) } data={ data } />, {
	shortcutsEnabled: shortcutsOn( boot ),
} );
