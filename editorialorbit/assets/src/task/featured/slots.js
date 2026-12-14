/**
 * Seams in the featured image UI for later tasks (M1-T133):
 *
 * - `registerSource( {key, label, order?, available?, Component} )`: an extra tab in Choose
 *   featured image (SCR-WF-22): **From a link** (M1-T136) and **✦ AI suggestions** (M3,
 *   EO-WF-041). `Component` gets `{task, onPick( image, source ), active}` where `image`
 *   is a Library image (`{id, title, file, alt, caption, width, height, mime, bytes,
 *   thumb, url}`) that goes to the Selected panel.
 * - `registerEditor( open )`: **Edit image** (SCR-WF-23, M1-T136). `open( {image, task,
 *   onSaved( newImage )} )`; without one the button isn't shown.
 * - `registerFolderFilter( Component )`: the Library tab's folder filter (EO-LIB-001), which
 *   gets `{value, onChange}` and returns the folder for `wp/v2/media` as `eorb_folder`.
 * - `registerPreviews( Component )`: the M3 focal point and crop previews under the
 *   Details thumbnail (EO-WF-040), which gets `{task, image}`.
 * - `registerCropExtras( {Sizes, Focal, centre} )`: Edit image's M3 parts (EO-WF-046, M1-T136).
 *   `Sizes` (the Image sizes select) gets `{image, state, onPick( pick )}` where `pick` is
 *   `{key, ratio, crop, width, height}` (an image size: its ratio, the box around the focal
 *   point, its size) or `{ratio, width, height}` (a basic ratio key); `Focal` (the focal point
 *   marker, drawn on the canvas) gets `{image, state}`; `centre( image, state )` resolves to
 *   the focal point in space pixels (or null), which the basic ratios are placed around.
 *
 * Source tabs also get `{boot, api, setAction}`: `setAction( {label, onAction,
 * disabledReason?, keepOpen?} | null )` swaps the dialog's primary button while the tab
 * needs it (From a link's **Add to Library**); `keepOpen` keeps the dialog open after it.
 *
 * All of them are on `window.editorialOrbit.featuredImage` for later chunks.
 */

const sources = new Map();
const slots = {
	editor: null,
	folderFilter: null,
	previews: null,
	cropExtras: null,
};

/**
 * @param {Object}   source
 * @param {string}   source.key         `link`, `ai`, …
 * @param {string}   source.label       Tab label.
 * @param {Function} [source.icon]      Lucide icon before the label (AI: Sparkles).
 * @param {number}   [source.order]     Sort order (Library 0, Upload 10, link 20, AI 30).
 * @param {Function} [source.available] `( {task, canUpload} ) => boolean`.
 * @param {Function} source.Component   Tab body.
 */
export function registerSource( source ) {
	if ( source?.key && source.Component ) {
		sources.set( source.key, { order: 50, ...source } );
	}
}

/**
 * The registered tabs this person may use, in order.
 *
 * @param {Object} context `{task, canUpload}`.
 * @return {Object[]} Sources.
 */
export function extraSources( context ) {
	return [ ...sources.values() ]
		.filter( ( source ) =>
			source.available ? source.available( context ) : true
		)
		.sort( ( a, b ) => a.order - b.order );
}

/** @param {Function|null} open Opens Edit image. */
export function registerEditor( open ) {
	slots.editor = typeof open === 'function' ? open : null;
}

/** @return {Function|null} The Edit image opener. */
export function imageEditor() {
	return slots.editor;
}

/** @param {Function|null} Component Folder filter. */
export function registerFolderFilter( Component ) {
	slots.folderFilter = Component || null;
}

/** @return {Function|null} The folder filter. */
export function folderFilter() {
	return slots.folderFilter;
}

/** @param {Function|null} Component Focal point and crop previews. */
export function registerPreviews( Component ) {
	slots.previews = Component || null;
}

/** @return {Function|null} The previews. */
export function previewsSlot() {
	return slots.previews;
}

/** @param {Object|null} extras `{Sizes?, Focal?, centre?}` for Edit image. */
export function registerCropExtras( extras ) {
	slots.cropExtras = extras || null;
}

/** @return {Object} `{Sizes?, Focal?, centre?}`. */
export function cropExtras() {
	return slots.cropExtras || {};
}

/** Tests: clear every seam. */
export function resetSlots() {
	sources.clear();
	slots.editor = null;
	slots.folderFilter = null;
	slots.previews = null;
	slots.cropExtras = null;
}

if ( typeof window !== 'undefined' ) {
	window.editorialOrbit = window.editorialOrbit || {};
	window.editorialOrbit.featuredImage = {
		...( window.editorialOrbit.featuredImage || {} ),
		registerSource,
		registerEditor,
		registerFolderFilter,
		registerPreviews,
		registerCropExtras,
	};
}
