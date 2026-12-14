/*
 * The scores and checks in the SEO panel, and the analysis hook (stand-ins for Orbit UI and
 * the worker).
 *
 * @covers TC-WF-033 (unit part) 1.5 s after the last change the scores and checks show;
 *         a changed result is handed to the Write tab to save with the text.
 * @covers TC-WF-033b (unit part) Show highlights the passages a check refers to.
 * @covers TC-WF-033e (unit part) an unsupported language says only some checks run.
 */
jest.mock(
	'@editorialorbit/ui',
	() => ( {
		IconAlert: () => null,
		IconError: () => null,
		IconSuccess: () => null,
		Banner: ( { title, children, actions } ) => (
			<div role="status">
				<strong>{ title }</strong>
				<p>{ children }</p>
				{ actions }
			</div>
		),
		Button: ( { children, onClick, ...rest } ) => (
			<button aria-label={ rest[ 'aria-label' ] } onClick={ onClick }>
				{ children }
			</button>
		),
		Fold: ( { title, children } ) => (
			<section aria-label={ title }>{ children }</section>
		),
		StatusPill: ( { label } ) => <span>{ label }</span>,
	} ),
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import {
	act,
	fireEvent,
	render,
	renderHook,
	screen,
} from '@testing-library/react';
import { SeoChecks, checksSummary } from '../SeoChecks';
import { DEBOUNCE_MS, setAnalyzer, useSeoAnalysis } from '../useSeoAnalysis';

const analysis = {
	version: 1,
	seo_score: 'ok',
	readability_score: 'good',
	seo_score_value: 55,
	readability_score_value: 90,
	keyphrase: 'lumen',
	supported: true,
	checks: [
		{
			id: 'introductionKeyword',
			group: 'seo',
			rating: 'problem',
			label: 'Keyphrase in introduction',
			text: 'Missing.',
			highlights: [ 'First paragraph' ],
		},
		{
			id: 'textLength',
			group: 'seo',
			rating: 'good',
			label: 'Text length',
			text: 'Good job!',
			highlights: [],
		},
		{
			id: 'passiveVoice',
			group: 'readability',
			rating: 'improve',
			label: 'Passive voice',
			text: '12%.',
			highlights: [],
		},
	],
};

describe( 'SeoChecks', () => {
	it( 'shows both scores and each check with its word, not colour only', () => {
		render( <SeoChecks state={ { status: 'ready', analysis } } /> );
		expect( screen.getByText( '55 · OK' ) ).toBeTruthy();
		expect( screen.getByText( '90 · Good' ) ).toBeTruthy();
		expect( screen.getByText( 'Problem:' ) ).toBeTruthy();
		expect( screen.getByText( 'Improve:' ) ).toBeTruthy();
		expect( screen.getByText( 'Good:' ) ).toBeTruthy();
		expect( screen.getByLabelText( 'Good results (1)' ) ).toBeTruthy();
		expect( checksSummary( analysis.checks ) ).toBe(
			'1 to fix · 1 to improve · 1 good'
		);
	} );

	it( 'highlights and reveals the passages of a check', () => {
		const editor = { setHighlights: jest.fn(), revealText: jest.fn() };
		render(
			<SeoChecks
				state={ { status: 'ready', analysis } }
				editor={ editor }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Show in the text: Keyphrase in introduction',
			} )
		);
		expect( editor.setHighlights ).toHaveBeenCalledWith( 'seo', [
			{ text: 'First paragraph', title: 'Keyphrase in introduction' },
		] );
		expect( editor.revealText ).toHaveBeenCalledWith( 'First paragraph' );
	} );

	it( 'says when a keyphrase is missing or the language is only partly supported', () => {
		render(
			<SeoChecks
				state={ {
					status: 'ready',
					analysis: {
						...analysis,
						keyphrase: '',
						seo_score: null,
						supported: false,
					},
				} }
			/>
		);
		expect(
			screen.getByText( 'Add a focus keyphrase to run the SEO checks.' )
		).toBeTruthy();
		expect(
			screen.getByText(
				/only the checks that work in every language run/
			)
		).toBeTruthy();
		expect( screen.getByText( 'Not checked' ) ).toBeTruthy();
	} );

	it( 'offers Retry when the analysis fails', () => {
		const retry = jest.fn();
		render(
			<SeoChecks state={ { status: 'error', analysis: null, retry } } />
		);
		expect( screen.getByText( 'Analysis unavailable' ) ).toBeTruthy();
		fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
		expect( retry ).toHaveBeenCalled();
	} );
} );

describe( 'useSeoAnalysis', () => {
	beforeEach( () => jest.useFakeTimers() );
	afterEach( () => {
		jest.useRealTimers();
		setAnalyzer( null );
	} );

	const doc = {
		type: 'doc',
		content: [
			{
				type: 'paragraph',
				content: [ { type: 'text', text: 'Hello Lumen' } ],
			},
		],
	};
	const raw = {
		seo: {
			score: 80,
			results: [ { id: 'a', score: 9, text: 'A: fine', marks: [] } ],
		},
		readability: {
			score: 90,
			results: [ { id: 'b', score: 9, text: 'B: fine', marks: [] } ],
		},
		language: 'en',
		supported: true,
	};

	it( 'waits 1.5 s after the last change, then reports a changed result once', async () => {
		const analyse = jest.fn().mockResolvedValue( raw );
		setAnalyzer( { analyse } );
		const onResult = jest.fn();
		const { result, rerender } = renderHook(
			( props ) => useSeoAnalysis( props ),
			{
				initialProps: {
					doc,
					title: 'T',
					seo: { focus_keyword: 'lumen' },
					locale: 'en_US',
					onResult,
				},
			}
		);

		act( () => jest.advanceTimersByTime( DEBOUNCE_MS - 100 ) );
		expect( analyse ).not.toHaveBeenCalled();
		// Another change restarts the wait.
		rerender( {
			doc,
			title: 'T2',
			seo: { focus_keyword: 'lumen' },
			locale: 'en_US',
			onResult,
		} );
		act( () => jest.advanceTimersByTime( DEBOUNCE_MS - 100 ) );
		expect( analyse ).not.toHaveBeenCalled();
		await act( async () => {
			jest.advanceTimersByTime( 200 );
		} );
		expect( analyse ).toHaveBeenCalledTimes( 1 );
		expect( result.current.status ).toBe( 'ready' );
		expect( result.current.analysis.seo_score ).toBe( 'good' );
		expect( onResult ).toHaveBeenCalledTimes( 1 );

		// The same input isn't analysed again.
		rerender( {
			doc,
			title: 'T2',
			seo: { focus_keyword: 'lumen' },
			locale: 'en_US',
			onResult,
		} );
		await act( async () => {
			jest.advanceTimersByTime( DEBOUNCE_MS + 10 );
		} );
		expect( analyse ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps the last result and says error when the worker fails', async () => {
		setAnalyzer( {
			analyse: jest.fn().mockRejectedValue( new Error( 'no worker' ) ),
		} );
		const { result } = renderHook( () =>
			useSeoAnalysis( {
				doc,
				title: 'T',
				seo: {},
				locale: 'en_US',
				initial: analysis,
			} )
		);
		await act( async () => {
			jest.advanceTimersByTime( DEBOUNCE_MS + 10 );
		} );
		expect( result.current.status ).toBe( 'error' );
		expect( result.current.analysis ).toBe( analysis );
	} );
} );
