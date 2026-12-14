/**
 * Bundle budgets (architecture §5, EO-DS-014), gzip, checked on the files the
 * plugin ships (one build, ADR-024). Run after `npm run build` at the repo root: `npm run size`.
 * Each screen entry is checked on its own (≤ 60 KB); Orbit UI is external there.
 */
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const FREE_BUILD = path.resolve( __dirname, '../../editorialorbit/build' );
const LIBRARY = /^orbit-(ui|shield|tokens)/;
// Lazy vendor chunks with a budget of their own below, and the pdf.js worker (R219), which
// runs off the main thread and has no budget.
const VENDOR = /^(editor-vendor|campaign-brief-pdf)\.js$|^campaign-brief-pdf\.worker\./;

const screenEntries = ( dir ) =>
	fs.existsSync( dir )
		? fs
				.readdirSync( dir )
				.filter(
					( file ) =>
						file.endsWith( '.js' ) &&
						! LIBRARY.test( file ) &&
						! VENDOR.test( file )
				)
				.map( ( file ) => ( {
					name: `${ path.basename( path.dirname( dir ) ) }/build/${ file }`,
					path: path.join( dir, file ),
					limit: '60 KB',
					gzip: true,
				} ) )
		: [];

module.exports = [
	{ name: 'orbit-ui.js', path: path.join( FREE_BUILD, 'orbit-ui.js' ), limit: '125 KB', gzip: true },
	{ name: 'orbit-ui.css', path: path.join( FREE_BUILD, 'orbit-ui.css' ), limit: '24 KB', gzip: true },
	{ name: 'orbit-shield.css', path: path.join( FREE_BUILD, 'orbit-shield.css' ), limit: '1 KB', gzip: true },
	{ name: 'orbit-ui-chart.js (chart chunk)', path: path.join( FREE_BUILD, 'orbit-ui-chart.js' ), limit: '25 KB', gzip: true },
	// dnd kit core, sortable and utilities with the keyboard move helpers: ~17 KB (M1-T128).
	{ name: 'orbit-ui-dnd.js (drag-and-drop chunk)', path: path.join( FREE_BUILD, 'orbit-ui-dnd.js' ), limit: '20 KB', gzip: true },
	// R100: Calendar and Board in their own lazy chunks (~6 KB and ~5 KB), on top of dnd.
	{ name: 'orbit-ui-calendar.js (calendar chunk)', path: path.join( FREE_BUILD, 'orbit-ui-calendar.js' ), limit: '8 KB', gzip: true },
	{ name: 'orbit-ui-board.js (board chunk)', path: path.join( FREE_BUILD, 'orbit-ui-board.js' ), limit: '7 KB', gzip: true },
	// M1-T129 (R102): Timeline on top of dnd, and EditorToolbar (the Ariakit toolbar is in the core).
	{ name: 'orbit-ui-timeline.js (timeline chunk)', path: path.join( FREE_BUILD, 'orbit-ui-timeline.js' ), limit: '10 KB', gzip: true },
	{ name: 'orbit-ui-editor.js (editor chunk)', path: path.join( FREE_BUILD, 'orbit-ui-editor.js' ), limit: '6 KB', gzip: true },
	// R81: DataTable (~3 KB) with TanStack Table (~14 KB gzip as used) and TanStack Virtual
	// 3.14 (~11.5 KB): ~27 KB today, plus ~3 KB headroom.
	{ name: 'orbit-ui-table.js (table chunk)', path: path.join( FREE_BUILD, 'orbit-ui-table.js' ), limit: '30 KB', gzip: true },
	// R81 follow-up: DatePicker (calendar grid, date maths) and CommandPalette (with its
	// own Ariakit Dialog and Combobox code) moved out of the core.
	{ name: 'orbit-ui-date.js (date chunk)', path: path.join( FREE_BUILD, 'orbit-ui-date.js' ), limit: '5 KB', gzip: true },
	{ name: 'orbit-ui-palette.js (palette chunk)', path: path.join( FREE_BUILD, 'orbit-ui-palette.js' ), limit: '38 KB', gzip: true },
	// M1-T127: FilterBar (~3.4 KB) and CommentThread (~3.9 KB) left the core to keep it under
	// 125 KB (R102); both take the core from `editorialorbit-ui`.
	{ name: 'orbit-ui-filters.js (filters chunk)', path: path.join( FREE_BUILD, 'orbit-ui-filters.js' ), limit: '5 KB', gzip: true },
	{ name: 'orbit-ui-comments.js (comments chunk)', path: path.join( FREE_BUILD, 'orbit-ui-comments.js' ), limit: '6 KB', gzip: true },
	// M1-T79: the EditorialOrbit editor's Tiptap and ProseMirror (core, view, model, transform,
	// tables, linkify): ~114 KB, loaded only on the task page's Write tab with editor.js
	// (our code, a screen chunk ≤ 60 KB like the rest).
	{ name: 'editor-vendor.js (Tiptap, ProseMirror)', path: path.join( FREE_BUILD, 'editor-vendor.js' ), limit: '120 KB', gzip: true },
	// M1-T107 (R219): pdf.js for the campaign brief's PDF viewer, ~97 KB (the minified build;
	// legacy is ~114 KB), loaded only when someone opens a PDF brief. Its ~400 KB gzip worker
	// (campaign-brief-pdf.worker.*.js) is not budgeted.
	{ name: 'campaign-brief-pdf.js (pdf.js)', path: path.join( FREE_BUILD, 'campaign-brief-pdf.js' ), limit: '100 KB', gzip: true },
	// M3-T37 (R475): the yoastseo SEO and readability worker, ~200 KB, off the main thread and
	// loaded only on the Write tab; each language's Researcher is a chunk of its own
	// (English ~16 KB). In build/seo-analysis/, so not a screen entry.
	{ name: 'seo-analysis/worker.js (yoastseo)', path: path.join( FREE_BUILD, 'seo-analysis/worker.js' ), limit: '215 KB', gzip: true },
	{ name: 'seo-analysis English Researcher', path: path.join( FREE_BUILD, 'seo-analysis/seo-analysis-lang-en-Researcher-js.*.js' ), limit: '20 KB', gzip: true },
	...screenEntries( FREE_BUILD ),
];
