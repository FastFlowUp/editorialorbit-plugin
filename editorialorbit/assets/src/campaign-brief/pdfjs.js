/**
 * pdf.js for the campaign brief viewer, loaded on first use (its own chunk) with its worker.
 * Kept apart from PdfViewer.js so tests can replace it (jest can't read `import.meta`).
 *
 * We import `pdf.mjs`, not `pdf.min.mjs`: the minified file lost the `webpackIgnore`
 * comment on its `import( this.workerSrc )`, so webpack made an empty context chunk that
 * took the `campaign-brief-pdf` name and left pdf.js in a numbered chunk. Our minifier
 * brings `pdf.mjs` to the same size (~97 KB gzip); the legacy build is larger (~114 KB).
 * The worker is emitted as `campaign-brief-pdf.worker.[hash].js` (webpack.config.js).
 */

let loading = null;

/**
 * Load pdf.js once.
 *
 * @return {Promise<Object>} The pdf.js module.
 */
export function loadPdfJs() {
	if ( ! loading ) {
		loading = import(
			/* webpackChunkName: "campaign-brief-pdf" */ 'pdfjs-dist/build/pdf.mjs'
		).then( ( pdfjs ) => {
			pdfjs.GlobalWorkerOptions.workerSrc = new URL(
				'pdfjs-dist/build/pdf.worker.min.mjs',
				import.meta.url
			).toString();
			return pdfjs;
		} );
	}
	return loading;
}
