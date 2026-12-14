/**
 * Panels that open beside the draft from the Write tab's strip (SCR-WF-05 "Editor strip",
 * EO-WF-024 AC2, R48): Brief (task/brief/, M1-T47), Suggestions (EO-WF-026, M1-T82), SEO
 * (EO-WF-029) and AI (EO-AI-002, M3). Steps and Comments stay in the task page's right
 * panel.
 *
 * Other code adds or replaces a panel with
 * `window.editorialOrbit.write.registerPanel( { key, label, order, render } )` (or the
 * import below): `render( { task, content, onClose, api, boot, words, fields,
 * onFieldsChange } )` (`fields` = `{seo, excerpt, removed}`, saved with the text) returns the
 * panel's body; `editor` is the editor's API (Editor.js `onReady`, with the text tools of
 * editor/text-tools.js), null until the editor exists. Optional: `available( { task } )` hides the button when false (a module
 * that's off), and `indicator`, a component given `{ task, api, doc }`, adds its state to the
 * button. The ✦ AI button shows only once a panel with the key `ai` is registered, so Free
 * never shows it.
 */
import { Suspense, lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Badge, SkeletonText } from '@editorialorbit/ui';
import { registerBriefPanel } from '../brief/register';
import { registerChecklistPanel } from '../checklist/register';
import { SuggestionsPanel } from './Suggestions';

// SEO fields (EO-WF-029, M1-T88), loaded the first time the panel opens.
const SeoPanel = lazy( () =>
	import( /* webpackChunkName: "task-seo" */ './SeoPanel' )
);

const registry = new Map();

/**
 * Add or replace a panel.
 *
 * @param {Object}   panel
 * @param {string}   panel.key         `brief`, `seo`, `ai` or an add-on's own key.
 * @param {string}   panel.label       Button and panel name.
 * @param {number}   [panel.order]     Position in the strip (Brief 10, AI 20, SEO 30).
 * @param {Function} panel.render      `( {task, content, onClose, api, boot, words} ) => ReactNode`.
 * @param {Function} [panel.available] `( {task} ) => boolean`; false hides the button.
 * @param {Function} [panel.indicator] Component shown in the button, given `{task, api}`.
 */
export function registerPanel( panel ) {
	if (
		! panel ||
		typeof panel.key !== 'string' ||
		! panel.key ||
		typeof panel.render !== 'function'
	) {
		return;
	}
	registry.set( panel.key, {
		order: 50,
		...panel,
		label: String( panel.label || panel.key ),
	} );
}

/**
 * The registered panels, in strip order; with a task, only those `available` for it.
 *
 * @param {Object} [task] The task.
 * @return {Array<{key: string, label: string, order: number, render: Function}>} Panels.
 */
export function writePanels( task ) {
	return [ ...registry.values() ]
		.filter(
			( panel ) =>
				task === undefined ||
				typeof panel.available !== 'function' ||
				panel.available( { task } )
		)
		.sort( ( a, b ) => a.order - b.order );
}

/** Forget every panel (tests). */
export function resetPanels() {
	registry.clear();
	registerDefaults();
}

function SuggestionCount( { openSuggestions } ) {
	return openSuggestions > 0 ? (
		<Badge className="eo-write__strip-count">{ openSuggestions }</Badge>
	) : null;
}

function registerDefaults() {
	registerBriefPanel();
	registerChecklistPanel();
	registerPanel( {
		key: 'suggestions',
		label: __( 'Suggestions', 'editorialorbit' ),
		order: 25,
		indicator: SuggestionCount,
		render: ( { suggestions, editable } ) => (
			<SuggestionsPanel
				suggestions={ suggestions }
				editable={ editable }
			/>
		),
	} );
	registerPanel( {
		key: 'seo',
		label: __( 'SEO', 'editorialorbit' ),
		order: 30,
		render: ( props ) => (
			<Suspense
				fallback={
					<SkeletonText
						lines={ 6 }
						label={ __( 'Loading SEO', 'editorialorbit' ) }
					/>
				}
			>
				<SeoPanel { ...props } />
			</Suspense>
		),
	} );
}

registerDefaults();

if ( typeof window !== 'undefined' ) {
	window.editorialOrbit = window.editorialOrbit || {};
	window.editorialOrbit.write = {
		...( window.editorialOrbit.write || {} ),
		registerPanel,
	};
}
