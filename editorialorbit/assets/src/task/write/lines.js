/**
 * Quiet lines above the Write tab's strip, added by other bundles, such as "Needs: Sponsored
 * note" (EO-SET-018, M3-T42):
 *
 *   window.editorialOrbit.write.registerLine( { key, order, render } )
 *
 * (or, before this code has loaded, push the line onto `window.editorialOrbit.write.lineQueue`)
 *
 * `render( { task, doc, api, editor } )` returns the line or null. The editor's API (Editor.js
 * `onReady`) is also kept at `window.editorialOrbit.write.editor()` while the Write tab is
 * open, so a warning elsewhere on the task page can insert text (for example **Add it** in the
 * missing-disclosure warning); it returns null when there's no editor.
 */
const lines = new Map();
let activeEditor = null;

/**
 * Add or replace a line.
 *
 * @param {Object}   line
 * @param {string}   line.key     Key.
 * @param {number}   [line.order] Order.
 * @param {Function} line.render  `( {task, doc, api, editor} ) => ReactNode`.
 */
export function registerLine( line ) {
	if (
		! line ||
		typeof line.key !== 'string' ||
		typeof line.render !== 'function'
	) {
		return;
	}
	lines.set( line.key, { order: 50, ...line } );
}

/**
 * The lines in order.
 *
 * @return {Array<Object>} Lines.
 */
export function writeLines() {
	return [ ...lines.values() ].sort( ( a, b ) => a.order - b.order );
}

/**
 * Remember (or forget, with null) the open editor.
 *
 * @param {Object|null} editor Editor API.
 */
export function setActiveEditor( editor ) {
	activeEditor = editor || null;
}

/** Forget every line (tests). */
export function resetLines() {
	lines.clear();
	activeEditor = null;
}

/**
 * The lines, rendered.
 *
 * @param {Object} props `{task, doc, api, editor}`.
 * @return {import('react').ReactElement|null} Lines.
 */
export function WriteLines( props ) {
	const rendered = writeLines()
		.map( ( line ) => ( { key: line.key, node: line.render( props ) } ) )
		.filter( ( line ) => line.node );
	if ( rendered.length === 0 ) {
		return null;
	}
	return (
		<div className="eo-write__lines">
			{ rendered.map( ( line ) => (
				<div
					key={ line.key }
					className="eo-write__line"
					data-line={ line.key }
				>
					{ line.node }
				</div>
			) ) }
		</div>
	);
}

if ( typeof window !== 'undefined' ) {
	window.editorialOrbit = window.editorialOrbit || {};
	// Lines registered before the Write tab's code loaded wait in `lineQueue`.
	( window.editorialOrbit.write?.lineQueue || [] ).forEach( registerLine );
	window.editorialOrbit.write = {
		...( window.editorialOrbit.write || {} ),
		lineQueue: [],
		registerLine,
		editor: () => activeEditor,
	};
}
