/**
 * Places on the task page that other bundles fill (M3):
 *
 *   window.editorialOrbit.taskPage.registerStepLine( { key, order?, render } )
 *     A line under a step in the Steps panel, such as "Brand voice: 3 things to look at" on
 *     the approval step (EO-AI-014). `render( { task, step, run, api } )` returns the line or
 *     null.
 *
 *   window.editorialOrbit.taskPage.registerDetailsSection( { key, order?, render } )
 *     A section at the end of the Details tab, such as **AI use** (EO-AI-015, SCR-AI-05).
 *     `render( { task, api, onChanged } )` returns the section or null.
 *
 * Calls made before this code runs can be pushed onto `window.editorialOrbit.taskPage.slotQueue`
 * as `[ 'step' | 'details', definition ]`.
 */
import { useSyncExternalStore } from '@wordpress/element';

function createSlot() {
	let items = [];
	const listeners = new Set();
	return {
		register( item ) {
			if (
				! item ||
				typeof item.key !== 'string' ||
				typeof item.render !== 'function'
			) {
				return false;
			}
			items = [
				...items.filter( ( entry ) => entry.key !== item.key ),
				{ order: 50, ...item },
			].sort( ( a, b ) => a.order - b.order );
			listeners.forEach( ( listener ) => listener() );
			return true;
		},
		subscribe( listener ) {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},
		get: () => items,
	};
}

export const stepLines = createSlot();
export const detailsSections = createSlot();

if ( typeof window !== 'undefined' ) {
	const root = ( window.editorialOrbit = window.editorialOrbit || {} );
	const page = ( root.taskPage = root.taskPage || {} );
	page.registerStepLine = stepLines.register;
	page.registerDetailsSection = detailsSections.register;
	const queued = Array.isArray( page.slotQueue ) ? page.slotQueue : [];
	queued.forEach( ( [ kind, item ] ) =>
		( kind === 'details' ? detailsSections : stepLines ).register( item )
	);
	page.slotQueue = [];
}

/**
 * The step lines for a step.
 *
 * @param {Object} props Passed to each `render`.
 */
export function StepLines( props ) {
	const items = useSyncExternalStore( stepLines.subscribe, stepLines.get );
	return items.map( ( item ) => {
		const Render = item.render;
		return <Render key={ item.key } { ...props } />;
	} );
}

/**
 * The extra Details sections.
 *
 * @param {Object} props Passed to each `render`.
 */
export function DetailsSections( props ) {
	const items = useSyncExternalStore(
		detailsSections.subscribe,
		detailsSections.get
	);
	return items.map( ( item ) => {
		const Render = item.render;
		return <Render key={ item.key } { ...props } />;
	} );
}
