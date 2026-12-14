/*
 * AI search readiness in the SEO panel (M4-T37) with stand-ins for Orbit UI.
 *
 * @covers TC-AI-012 (unit part) the section shows the 0–100 score with Good / OK / Needs
 *         work, failing checks with their advice, passing ones folded; it reloads after edits.
 * @covers TC-AI-012f (unit part) Show highlights the passages of a check and moves there.
 */
jest.mock(
	'@editorialorbit/ui',
	() => ( {
		IconAlert: () => null,
		IconError: () => null,
		IconSuccess: () => null,
		Button: ( { children, onClick, ...rest } ) => (
			<button aria-label={ rest[ 'aria-label' ] } onClick={ onClick }>
				{ children }
			</button>
		),
		Fold: ( { title, children } ) => (
			<section aria-label={ title }>{ children }</section>
		),
		StatusPill: ( { label } ) => <span>{ label }</span>,
		Banner: ( { children } ) => <div>{ children }</div>,
	} ),
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import {
	GEO_RELOAD_MS,
	GeoChecks,
	geoBandWords,
	panelRating,
} from '../GeoChecks';

const result = {
	score: 55,
	band: 'ok',
	checks: [
		{
			id: 'easy_to_scan',
			label: 'Easy to scan',
			rating: 'fail',
			advice: 'Break sections over 350 words up with subheadings.',
			highlights: [ 'A very long section starts here' ],
		},
		{
			id: 'sources_cited',
			label: 'Sources cited',
			rating: 'improve',
			advice: 'Link to at least 2 outside sources.',
			highlights: [],
		},
		{
			id: 'fresh',
			label: 'Fresh',
			rating: 'pass',
			advice: 'Not published yet.',
			highlights: [],
		},
	],
};

describe( 'GeoChecks', () => {
	beforeEach( () => jest.useFakeTimers() );
	afterEach( () => jest.useRealTimers() );

	it( 'shows the score, the checks to fix and the good ones folded', async () => {
		const api = jest.fn().mockResolvedValue( result );
		await act( async () => {
			render( <GeoChecks task={ { id: 7 } } api={ api } doc={ {} } /> );
		} );
		expect( api ).toHaveBeenCalledWith( '/tasks/7/geo-score' );
		expect( screen.getByText( 'AI search readiness' ) ).toBeTruthy();
		expect( screen.getByText( '55 · OK' ) ).toBeTruthy();
		expect(
			screen.getByText(
				'Break sections over 350 words up with subheadings.'
			)
		).toBeTruthy();
		expect(
			screen.getByRole( 'region', { name: 'Good results (1)' } )
		).toBeTruthy();
		expect( screen.getAllByText( 'Problem:' ).length ).toBe( 1 );
		expect( screen.getAllByText( 'Improve:' ).length ).toBe( 1 );
	} );

	it( 'highlights a check’s passages and moves there', async () => {
		const api = jest.fn().mockResolvedValue( result );
		const editor = { setHighlights: jest.fn(), revealText: jest.fn() };
		await act( async () => {
			render(
				<GeoChecks
					task={ { id: 7 } }
					api={ api }
					doc={ {} }
					editor={ editor }
				/>
			);
		} );
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Show in the text: Easy to scan',
			} )
		);
		expect( editor.setHighlights ).toHaveBeenCalledWith( 'geo', [
			{ text: 'A very long section starts here', title: 'Easy to scan' },
		] );
		expect( editor.revealText ).toHaveBeenCalledWith(
			'A very long section starts here'
		);
	} );

	it( 'reads the score again a few seconds after the text changes', async () => {
		const api = jest.fn().mockResolvedValue( result );
		let view;
		await act( async () => {
			view = render(
				<GeoChecks task={ { id: 7 } } api={ api } doc={ { a: 1 } } />
			);
		} );
		expect( api ).toHaveBeenCalledTimes( 1 );
		view.rerender(
			<GeoChecks task={ { id: 7 } } api={ api } doc={ { a: 2 } } />
		);
		await act( async () => {
			jest.advanceTimersByTime( GEO_RELOAD_MS );
		} );
		expect( api ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'maps the server words', () => {
		expect( panelRating( 'fail' ) ).toBe( 'problem' );
		expect( panelRating( 'improve' ) ).toBe( 'improve' );
		expect( panelRating( 'pass' ) ).toBe( 'good' );
		expect( geoBandWords( 'needs_work' ).label ).toBe( 'Needs work' );
		expect( geoBandWords( null ).health ).toBe( '' );
	} );
} );
