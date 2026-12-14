/**
 * LineChart, BarChart, Sparkline, ChartLegend and ChartTable (components/chart.md).
 *
 * @covers TC-DS-010 "Show as table" swaps in a table with the same series and values; the toggle reads "Show as chart"; state kept on re-render
 * @covers TC-DS-010b the SVG is role="img", named by the title and described by the summary
 * @covers TC-DS-010c seven series: 1–6 use the series colours in order, the seventh folds into "Other"
 * @covers TC-DS-010d → three times from focus moves the crosshair to the fourth point and announces its value
 */
import { act, fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { OrbitProvider } from '../../provider/OrbitProvider';
import { createIntlDateAdapter } from '../../provider/dateAdapter';
import { renderOrbit } from '../../../tests/utils/render';
import { BarChart, ChartLegend, LineChart, Sparkline } from '.';
import type { ChartDatum } from '.';

const en = createIntlDateAdapter( { locale: 'en-GB', timeZone: 'UTC' } );

const views: ChartDatum[] = [
	{ x: '2026-11-07', current: 980, previous: 900 },
	{ x: '2026-11-08', current: 1100, previous: 950 },
	{ x: '2026-11-09', current: 1050, previous: 1000 },
	{ x: '2026-11-10', current: 1204, previous: 1010 },
	{ x: '2026-11-11', current: 1320, previous: 1100 },
];
const twoSeries = [
	{ id: 'current', label: 'This period' },
	{ id: 'previous', label: 'Previous period', kind: 'comparison' as const },
];

describe( 'LineChart', () => {
	it( 'swaps to a table with every value and keeps the choice (TC-DS-010)', async () => {
		const user = userEvent.setup();
		const ui = (
			<OrbitProvider dateAdapter={ en }>
				<LineChart
					title="Page views"
					data={ views }
					series={ twoSeries }
				/>
			</OrbitProvider>
		);
		const { container, rerender } = renderOrbit( ui );
		await user.click(
			screen.getByRole( 'button', { name: 'Show as table' } )
		);

		expect( container.querySelector( 'svg[role="img"]' ) ).toBeNull();
		const table = screen.getByRole( 'table', { name: 'Page views' } );
		const headers = within( table )
			.getAllByRole( 'columnheader' )
			.map( ( cell ) => cell.textContent );
		expect( headers ).toEqual( [
			'Date',
			'This period',
			'Previous period',
		] );
		expect(
			within( table ).getByRole( 'row', { name: /10 Nov/ } )
		).toHaveTextContent( '10 Nov1,2041,010' );
		expect(
			within( table ).getByRole( 'row', { name: /Total/ } )
		).toHaveTextContent( 'Total5,6544,960' );
		expect(
			screen.getByRole( 'button', { name: 'Show as chart' } )
		).toBeInTheDocument();

		rerender( ui );
		expect( screen.getByRole( 'table' ) ).toBeInTheDocument();

		await user.click(
			screen.getByRole( 'button', { name: 'Show as chart' } )
		);
		expect( container.querySelector( 'svg[role="img"]' ) ).not.toBeNull();
	} );

	it( 'names the SVG by the title and describes it with the summary (TC-DS-010b)', () => {
		renderOrbit(
			<OrbitProvider dateAdapter={ en }>
				<LineChart
					title="Page views"
					data={ views }
					series={ twoSeries }
					summary="Page views rose 12% vs the previous 7 days"
				/>
			</OrbitProvider>
		);
		const svg = screen.getByRole( 'img', { name: 'Page views' } );
		expect( svg ).toHaveAccessibleDescription(
			'Page views rose 12% vs the previous 7 days'
		);
		expect(
			screen.getByRole( 'figure', { name: 'Page views' } )
		).toBeInTheDocument();
	} );

	it( 'generates a summary when none is given', () => {
		renderOrbit(
			<OrbitProvider dateAdapter={ en }>
				<LineChart
					title="Page views"
					data={ views }
					series={ twoSeries }
				/>
			</OrbitProvider>
		);
		expect( screen.getByRole( 'img' ) ).toHaveAccessibleDescription(
			'Page views went from 980 to 1,320 between 7 Nov and 11 Nov.'
		);
	} );

	it( 'moves the crosshair point to point and announces it (TC-DS-010d)', async () => {
		const user = userEvent.setup();
		const announce = jest.fn();
		const { container } = renderOrbit(
			<OrbitProvider dateAdapter={ en } announce={ announce }>
				<LineChart
					title="Page views"
					data={ views }
					series={ [ { id: 'current', label: 'Page views' } ] }
				/>
			</OrbitProvider>
		);
		const svg = screen.getByRole( 'img' );
		act( () => svg.focus() );
		expect( svg ).toHaveFocus();
		await user.keyboard( '{ArrowRight}{ArrowRight}{ArrowRight}' );

		const tooltip = container.querySelector( '.eo-chart__tooltip' )!;
		expect( tooltip ).toHaveTextContent( '10 Nov' );
		expect( tooltip ).toHaveTextContent( '1,204' );
		expect(
			container.querySelector( '.eo-chart__crosshair' )
		).not.toBeNull();
		expect( announce ).toHaveBeenLastCalledWith(
			'10 Nov: Page views 1,204',
			'polite'
		);

		await user.keyboard( '{End}' );
		expect( announce ).toHaveBeenLastCalledWith(
			'11 Nov: Page views 1,320',
			'polite'
		);
		await user.keyboard( '{Home}' );
		expect(
			container.querySelector( '.eo-chart__tooltip' )
		).toHaveTextContent( '7 Nov' );
		await user.keyboard( '{Escape}' );
		expect( container.querySelector( '.eo-chart__tooltip' ) ).toBeNull();
	} );

	it( 'tabs through the view switch, the legend, then the plot', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<OrbitProvider dateAdapter={ en }>
				<LineChart
					title="Page views"
					data={ views }
					series={ twoSeries }
				/>
			</OrbitProvider>
		);
		await user.tab();
		expect(
			screen.getByRole( 'button', { name: 'Show as table' } )
		).toHaveFocus();
		await user.tab();
		expect(
			screen.getByRole( 'button', { name: 'This period' } )
		).toHaveFocus();
		await user.tab();
		expect(
			screen.getByRole( 'button', { name: 'Previous period' } )
		).toHaveFocus();
		await user.tab();
		expect( screen.getByRole( 'img' ) ).toHaveFocus();
	} );

	it( 'hides a series from the legend', async () => {
		const user = userEvent.setup();
		const { container } = renderOrbit(
			<OrbitProvider dateAdapter={ en }>
				<LineChart
					title="Page views"
					data={ views }
					series={ twoSeries }
				/>
			</OrbitProvider>
		);
		expect( container.querySelectorAll( '.eo-chart__line' ) ).toHaveLength(
			2
		);
		const previous = screen.getByRole( 'button', {
			name: 'Previous period',
		} );
		expect( previous ).toHaveAttribute( 'aria-pressed', 'true' );
		await user.click( previous );
		expect( previous ).toHaveAttribute( 'aria-pressed', 'false' );
		expect( container.querySelectorAll( '.eo-chart__line' ) ).toHaveLength(
			1
		);
	} );

	it( 'shows the loading, error and empty states', () => {
		const { container, rerender } = renderOrbit(
			<LineChart
				title="Page views"
				data={ views }
				series={ twoSeries }
				busy
			/>
		);
		expect(
			container.querySelector( '[aria-busy="true"]' )
		).not.toBeNull();
		expect( screen.getByText( 'Loading chart' ) ).toBeInTheDocument();

		rerender(
			<LineChart
				title="Page views"
				data={ views }
				series={ twoSeries }
				error="Couldn't load this report. Try again."
			/>
		);
		expect(
			screen.getByText( "Couldn't load this report. Try again." )
		).toBeInTheDocument();

		rerender(
			<LineChart
				title="Page views"
				data={ [] }
				series={ twoSeries }
				empty="No page views in this period."
			/>
		);
		expect(
			screen.getByText( 'No page views in this period.' )
		).toBeInTheDocument();
		expect(
			container.querySelector( '.eo-chart__baseline' )
		).not.toBeNull();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Show as table' } )
		);
		expect(
			screen.getByText( 'No page views in this period.' )
		).toBeInTheDocument();
	} );
} );

describe( 'BarChart', () => {
	it( 'colours six series in order and folds the seventh into Other (TC-DS-010c)', async () => {
		const user = userEvent.setup();
		const series = Array.from( { length: 7 }, ( _, index ) => ( {
			id: `s${ index + 1 }`,
			label: `Source ${ index + 1 }`,
		} ) );
		const data: ChartDatum[] = [
			{ x: 'Week 1', s1: 1, s2: 2, s3: 3, s4: 4, s5: 5, s6: 6, s7: 7 },
			{ x: 'Week 2', s1: 2, s2: 2, s3: 2, s4: 2, s5: 2, s6: 2, s7: 2 },
		];
		const { container } = renderOrbit(
			<BarChart
				title="Sources"
				data={ data }
				series={ series }
				xLabel="Week"
			/>
		);
		const swatches = [
			...container.querySelectorAll( '.eo-chart-legend__swatch' ),
		];
		expect( swatches ).toHaveLength( 7 );
		swatches
			.slice( 0, 6 )
			.forEach( ( swatch, index ) =>
				expect( swatch ).toHaveClass( `eo-chart-c-${ index + 1 }` )
			);
		expect( swatches[ 6 ] ).toHaveClass( 'eo-chart-c-other' );
		expect(
			screen.getByRole( 'button', { name: 'Other' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Source 7' } )
		).toBeNull();

		await user.click(
			screen.getByRole( 'button', { name: 'Show as table' } )
		);
		const headers = screen
			.getAllByRole( 'columnheader' )
			.map( ( cell ) => cell.textContent );
		expect( headers[ 0 ] ).toBe( 'Week' );
		expect( headers[ 7 ] ).toBe( 'Other' );
		expect(
			screen.getByRole( 'row', { name: /Week 1/ } )
		).toHaveTextContent( /7$/ );
	} );

	it( 'draws the latest column in series 1 and the rest in the column colour', () => {
		const { container } = renderOrbit(
			<BarChart
				title="Tasks published per week"
				data={ [
					{ x: 'W1', count: 3 },
					{ x: 'W2', count: 5 },
					{ x: 'W3', count: 8 },
				] }
				series={ [ { id: 'count', label: 'Tasks' } ] }
			/>
		);
		const bars = container.querySelectorAll( '.eo-chart__bar' );
		expect( bars ).toHaveLength( 3 );
		expect( bars[ 0 ] ).toHaveClass( 'eo-chart-c-column' );
		expect( bars[ 2 ] ).toHaveClass( 'eo-chart-c-1' );
		expect( container.querySelector( '.eo-chart-legend' ) ).toBeNull();
	} );

	it( 'darkens the bar under the keyboard marker', async () => {
		const user = userEvent.setup();
		const { container } = renderOrbit(
			<BarChart
				title="Sources"
				horizontal
				data={ [
					{ x: 'Search', visits: 30 },
					{ x: 'Social', visits: 12 },
				] }
				series={ [ { id: 'visits', label: 'Visits' } ] }
			/>
		);
		act( () => screen.getByRole( 'img' ).focus() );
		await user.keyboard( '{ArrowDown}' );
		const groups = container.querySelectorAll( '.eo-chart__bar-group' );
		expect( groups[ 1 ] ).toHaveClass( 'is-active' );
	} );
} );

describe( 'Sparkline and ChartLegend', () => {
	it( 'is decorative without a label and an image with one', () => {
		const { container, rerender } = renderOrbit(
			<Sparkline values={ [ 1, 3, null, 2, 5 ] } />
		);
		expect( container.querySelector( 'svg' ) ).toHaveAttribute(
			'aria-hidden',
			'true'
		);
		expect(
			container.querySelector( '.eo-sparkline__dot' )
		).not.toBeNull();
		rerender( <Sparkline values={ [ 1, 3, 5 ] } label="Rising" /> );
		expect(
			screen.getByRole( 'img', { name: 'Rising' } )
		).toBeInTheDocument();
	} );

	it( 'toggles a series with Space', async () => {
		const user = userEvent.setup();
		const onToggle = jest.fn();
		renderOrbit(
			<ChartLegend
				series={ [ { id: 'a', label: 'This period', color: '1' } ] }
				onToggle={ onToggle }
			/>
		);
		await user.tab();
		await user.keyboard( ' ' );
		expect( onToggle ).toHaveBeenCalledWith( 'a' );
	} );
} );
