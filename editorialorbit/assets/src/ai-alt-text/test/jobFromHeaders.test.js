/*
 * Alt text suggestions shows the person's bulk request while it runs (SCR-AI-02, EO-AI-005).
 *
 * @covers TC-AI-005d (unit part) "Writing descriptions: n of 30" reads the job headers
 */
import { jobFromHeaders } from '../AltReview';

jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@editorialorbit/ui/table', () => ( {} ), { virtual: true } );
jest.mock( '../../common/api', () => ( { errorMessage: () => '' } ) );

describe( 'jobFromHeaders', () => {
	it( 'reads done and total', () => {
		const headers = new Map( [
			[ 'X-EO-Job-Done', '18' ],
			[ 'X-EO-Job-Total', '30' ],
		] );
		expect( jobFromHeaders( headers ) ).toEqual( { done: 18, total: 30 } );
	} );

	it( 'is empty without a job', () => {
		expect( jobFromHeaders( undefined ) ).toEqual( { done: 0, total: 0 } );
		expect( jobFromHeaders( new Map() ) ).toEqual( { done: 0, total: 0 } );
	} );
} );
