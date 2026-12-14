/*
 * The task page's Analytics summary (M4-T08) with stand-ins for Orbit UI.
 *
 * @covers TC-ANA-008e (unit part) the summary shows the last 28 days' key figures with their
 *         change against the 28 days before and links to Post analytics.
 * @covers TC-ANA-008f (unit part) no `metrics`: nothing shows.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { render, screen } from '@testing-library/react';

jest.mock(
	'@editorialorbit/ui',
	() => ( {
		IconArrowRight: () => null,
		Card: ( { children } ) => <div>{ children }</div>,
		StatGroup: ( { children } ) => <dl>{ children }</dl>,
		Stat: ( { label, value, delta, comparison, sparkline } ) => (
			<div
				data-testid={ `stat-${ label }` }
				data-delta={ delta }
				data-spark={ sparkline ? sparkline.join( ',' ) : '' }
			>
				<dt>{ label }</dt>
				<dd>{ value }</dd>
				<span>{ comparison }</span>
			</div>
		),
	} ),
	{ virtual: true }
);

import {
	AnalyticsSummary,
	sparklineFor,
	rangeLabel,
} from '../AnalyticsSummary';

const kpi = ( value, previous, pct ) => ( {
	value,
	previous,
	delta: { value: value - previous, pct, new: false },
	better: value >= previous,
} );

const metrics = {
	range: { from: '2026-11-09', to: '2026-12-06' },
	compare: { from: '2026-10-12', to: '2026-11-08' },
	kpis: {
		pageviews: kpi( 70, 35, 100 ),
		users: kpi( 50, 25, 100 ),
		attention_seconds: kpi( 98, 60, 63.3 ),
		key_events: kpi( 2, 1, 100 ),
		clicks: kpi( 12, 16, -25 ),
		position: kpi( 4.2, 6.1, -31.1 ),
	},
	trend: [
		{ date: '2026-11-09', pageviews: 10, clicks: 0 },
		{ date: '2026-11-10', pageviews: 60, clicks: 12 },
	],
	has_data: true,
	url: 'http://example.test/wp-admin/admin.php?page=eorb-reports&tab=post&post_id=7',
};

describe( 'AnalyticsSummary', () => {
	it( 'shows each figure with its change and links to Post analytics', () => {
		render( <AnalyticsSummary metrics={ metrics } /> );
		expect( screen.getByText( 'How it’s doing' ) ).toBeTruthy();
		expect( screen.getByTestId( 'stat-Page views' ).textContent ).toContain(
			'70'
		);
		expect( screen.getByTestId( 'stat-Page views' ).dataset.delta ).toBe(
			'1'
		);
		expect( screen.getByTestId( 'stat-Search clicks' ).dataset.delta ).toBe(
			'-0.25'
		);
		expect(
			screen.getByTestId( 'stat-Time on page' ).textContent
		).toContain( '1m 38s' );
		expect( screen.getByTestId( 'stat-Page views' ).dataset.spark ).toBe(
			'10,60'
		);
		expect( screen.getAllByText( /vs .* – / ).length ).toBe( 6 );
		expect(
			screen
				.getByRole( 'link', { name: /Open post analytics/ } )
				.getAttribute( 'href' )
		).toContain( 'tab=post&post_id=7' );
	} );

	it( 'says so when the post has no figures yet', () => {
		render(
			<AnalyticsSummary metrics={ { ...metrics, has_data: false } } />
		);
		expect( screen.getByText( /No visits or search clicks/ ) ).toBeTruthy();
		expect( screen.queryByTestId( 'stat-Page views' ) ).toBeNull();
	} );

	it( 'renders nothing without metrics', () => {
		const { container } = render( <AnalyticsSummary metrics={ null } /> );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'draws sparklines only for daily counts with some data', () => {
		expect( sparklineFor( metrics.trend, 'users' ) ).toBeUndefined();
		expect( sparklineFor( metrics.trend, 'clicks' ) ).toEqual( [ 0, 12 ] );
		expect(
			sparklineFor( [ { pageviews: 0 }, { pageviews: 0 } ], 'pageviews' )
		).toBeUndefined();
		expect( rangeLabel( null ) ).toBe( '' );
	} );
} );
