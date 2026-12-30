/*
 * @covers TC-WF-033 (unit part) the analysis runs in a Web Worker.
 */
import { createAnalyzer, workerUrl } from '../analyzer';
import { coreLodash } from '../core-lodash';

function fakeWorker() {
	const worker = {
		posted: [],
		terminated: false,
		postMessage( message ) {
			this.posted.push( message );
		},
		terminate() {
			this.terminated = true;
		},
	};
	return worker;
}

describe( 'analyzer', () => {
	it( 'starts one worker and matches answers to calls', async () => {
		const worker = fakeWorker();
		const spawn = jest.fn( () => worker );
		const analyzer = createAnalyzer( { spawn } );
		const one = analyzer.analyse( { text: 'a', attributes: {} } );
		const two = analyzer.analyse( { text: 'b', attributes: {} } );
		expect( spawn ).toHaveBeenCalledTimes( 1 );
		expect( spawn.mock.calls[ 0 ][ 0 ] ).toMatch(
			/seo-analysis\/worker\.js/
		);
		worker.onmessage( {
			data: { id: worker.posted[ 1 ].id, result: 'B' },
		} );
		worker.onmessage( {
			data: { id: worker.posted[ 0 ].id, error: 'bad' },
		} );
		await expect( two ).resolves.toBe( 'B' );
		await expect( one ).rejects.toThrow( 'bad' );
	} );

	it( 'fails pending calls and restarts after a worker error', async () => {
		const workers = [ fakeWorker(), fakeWorker() ];
		const spawn = jest.fn( () => workers[ spawn.mock.calls.length - 1 ] );
		const analyzer = createAnalyzer( { spawn } );
		const call = analyzer.analyse( { text: 'a', attributes: {} } );
		workers[ 0 ].onerror( { message: 'boom', preventDefault() {} } );
		await expect( call ).rejects.toThrow( 'boom' );
		expect( workers[ 0 ].terminated ).toBe( true );
		analyzer.analyse( { text: 'b', attributes: {} } ).catch( () => {} );
		expect( spawn ).toHaveBeenCalledTimes( 2 );
		analyzer.stop();
	} );

	it( 'builds the worker address, with where WordPress keeps lodash', () => {
		expect( workerUrl() ).toMatch( /seo-analysis\/worker\.js/ );

		const src =
			'https://lumen.test/wp-includes/js/dist/vendor/lodash.min.js?ver=4.17.21';
		const node = document.createElement( 'div' );
		node.id = 'eo-app';
		node.dataset.eoBoot = JSON.stringify( { task: { lodash: src } } );
		document.body.append( node );
		const url = `https://lumen.test/build/${ workerUrl() }`;
		node.remove();
		expect( coreLodash( url ) ).toBe( src );
	} );

	it( 'loads nothing but a lodash file into the worker', () => {
		const at = ( src ) =>
			coreLodash(
				`https://lumen.test/worker.js?lodash=${ encodeURIComponent(
					src
				) }`
			);
		expect( at( '/wp-includes/js/dist/vendor/lodash.js' ) ).toBe(
			'https://lumen.test/wp-includes/js/dist/vendor/lodash.js'
		);
		expect( at( 'https://evil.test/x.js' ) ).toBe( '' );
		expect( at( 'data:text/javascript,1/lodash.js' ) ).toBe( '' );
		expect( coreLodash( 'https://lumen.test/worker.js' ) ).toBe( '' );
	} );
} );
