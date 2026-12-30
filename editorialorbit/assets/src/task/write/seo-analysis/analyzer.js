/**
 * Starts the analysis worker and talks to it (EO-WF-033, M3-T37).
 *
 *   const analyzer = createAnalyzer();
 *   const raw = await analyzer.analyse( paper ); // `{seo, readability, language, supported}`
 *   analyzer.stop();
 *
 * The worker is build/seo-analysis/worker.js next to this bundle. If the browser refuses a
 * worker from that address (plugin files on another host), it is started from a small
 * same-origin script that loads it with `importScripts`. Its address names WordPress's own
 * lodash, which the worker loads (core-lodash.js).
 */
import { readBoot } from '../../../common/boot';

/**
 * The worker's address.
 *
 * @return {string} URL.
 */
export function workerUrl() {
	/* eslint-disable camelcase -- webpack's own globals. */
	/* global __webpack_public_path__, __webpack_hash__ */
	const base =
		typeof __webpack_public_path__ === 'string'
			? __webpack_public_path__
			: '';
	const version =
		typeof __webpack_hash__ === 'string' ? __webpack_hash__ : '';
	/* eslint-enable camelcase */
	const query = new URLSearchParams();
	if ( version ) {
		query.set( 'ver', version.slice( 0, 12 ) );
	}
	const lodash = readBoot()?.task?.lodash;
	if ( lodash ) {
		query.set( 'lodash', lodash );
	}
	const args = query.toString();
	return `${ base }seo-analysis/worker.js${ args ? `?${ args }` : '' }`;
}

/**
 * Start a worker.
 *
 * @param {string} url Script URL.
 * @return {Worker} Worker.
 */
function startWorker( url ) {
	try {
		return new window.Worker( url );
	} catch ( error ) {
		const absolute = new URL( url, window.location.href ).href;
		const base = absolute.replace( /\?.*$/, '' ).replace( /[^/]*$/, '' );
		const blob = new window.Blob(
			[
				`self.eorbSeoAnalysisBase = ${ JSON.stringify(
					base
				) }; self.eorbSeoAnalysisUrl = ${ JSON.stringify(
					absolute
				) }; importScripts(${ JSON.stringify( absolute ) });`,
			],
			{ type: 'text/javascript' }
		);
		return new window.Worker( window.URL.createObjectURL( blob ) );
	}
}

/**
 * An analyzer with one worker, started on the first call.
 *
 * @param {Object}   [options]
 * @param {Function} [options.spawn]   `( url ) => Worker` (tests).
 * @param {number}   [options.timeout] Milliseconds before a call fails.
 * @return {{analyse: Function, stop: Function}} Analyzer.
 */
export function createAnalyzer( {
	spawn = startWorker,
	timeout = 30000,
} = {} ) {
	let worker = null;
	let next = 1;
	const pending = new Map();

	const failAll = ( message ) => {
		pending.forEach( ( { reject, timer } ) => {
			clearTimeout( timer );
			reject( new Error( message ) );
		} );
		pending.clear();
	};

	const ensure = () => {
		if ( worker ) {
			return worker;
		}
		worker = spawn( workerUrl() );
		worker.onmessage = ( event ) => {
			const { id, result, error } = event.data || {};
			const call = pending.get( id );
			if ( ! call ) {
				return;
			}
			pending.delete( id );
			clearTimeout( call.timer );
			if ( error ) {
				call.reject( new Error( error ) );
			} else {
				call.resolve( result );
			}
		};
		worker.onerror = ( event ) => {
			event?.preventDefault?.();
			failAll( event?.message || 'Analysis worker failed' );
			worker?.terminate?.();
			worker = null;
		};
		return worker;
	};

	return {
		analyse( paper ) {
			return new Promise( ( resolve, reject ) => {
				let current;
				try {
					current = ensure();
				} catch ( error ) {
					reject( error );
					return;
				}
				const id = next++;
				const timer = setTimeout( () => {
					pending.delete( id );
					reject( new Error( 'Analysis timed out' ) );
				}, timeout );
				pending.set( id, { resolve, reject, timer } );
				current.postMessage( {
					id,
					paper: { text: paper.text, attributes: paper.attributes },
				} );
			} );
		},
		stop() {
			failAll( 'Analysis stopped' );
			worker?.terminate?.();
			worker = null;
		},
	};
}
