/**
 * Cards registered before the lazy Publish tab loads wait in a queue (R332).
 */
describe( 'publish card slots', () => {
	beforeEach( () => {
		jest.resetModules();
		delete window.editorialOrbit;
	} );

	it( 'takes cards queued before the tab loaded', () => {
		const Cards = () => null;
		window.editorialOrbit = {
			taskPage: {
				publishQueue: [
					{ name: 'sites', section: 'sites', component: Cards },
				],
			},
		};

		const { sectionCards } = require( '../slots' );

		expect( sectionCards( 'sites' ) ).toEqual( [ Cards ] );
		expect( window.editorialOrbit.taskPage.publishQueue ).toBeUndefined();
		expect(
			typeof window.editorialOrbit.taskPage.registerPublishCards
		).toBe( 'function' );
	} );

	it( 'registers directly once loaded', () => {
		const { sectionCards } = require( '../slots' );
		const Feeds = () => null;

		window.editorialOrbit.taskPage.registerPublishCards( {
			name: 'feeds',
			section: 'feeds',
			component: Feeds,
		} );

		expect( sectionCards( 'feeds' ) ).toEqual( [ Feeds ] );
	} );
} );
