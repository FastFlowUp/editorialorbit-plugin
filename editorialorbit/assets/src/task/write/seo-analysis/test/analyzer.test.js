/*
 * @covers TC-WF-033 (unit part) the analysis runs in a Web Worker.
 */
import { createAnalyzer, workerUrl } from '../analyzer';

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

	it( 'builds the worker address', () => {
		expect( workerUrl() ).toMatch( /seo-analysis\/worker\.js/ );
	} );
} );
