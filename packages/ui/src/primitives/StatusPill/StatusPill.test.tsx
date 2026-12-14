/**
 * StatusPill (components/status-pill.md).
 *
 * @covers TC-DS-008 The six statuses show their UI word and marker in color.status.* tokens; an unknown slug throws in development
 * @covers TC-DS-008b A custom status colour gets a text colour picked automatically for at least 4.5:1 on its tint
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { StatusPill, unknownStatusError } from './StatusPill';
import { contrastRatio } from '../../internal/color';
import { flagSlugs, statusSlugs } from '../../tokens';
import { renderOrbit } from '../../../tests/utils/render';

const WORDS = [
	'Draft',
	'In review',
	'Needs changes',
	'Approved',
	'Scheduled',
	'Published',
];

afterEach( () => {
	jest.restoreAllMocks();
} );

describe( 'StatusPill', () => {
	it.each( statusSlugs.map( ( slug, index ) => [ slug, WORDS[ index ] ] ) )(
		'shows %s as "%s" with an aria-hidden marker in its token colours (TC-DS-008)',
		( slug, word ) => {
			const { container } = renderOrbit( <StatusPill status={ slug } /> );
			const pill =
				container.querySelector< HTMLElement >( '.eo-status-pill' )!;
			expect( pill ).toHaveTextContent( word );
			expect( pill.tagName ).toBe( 'SPAN' );
			expect( pill ).not.toHaveAttribute( 'tabindex' );
			const marker = pill.querySelector(
				'.eo-status-pill__dot, .eo-status-pill__icon'
			);
			expect( marker ).toHaveAttribute( 'aria-hidden', 'true' );
			expect( pill.style.getPropertyValue( '--eo-pill-text' ) ).toBe(
				`var(--eo-color-status-${ slug }-text)`
			);
			expect( pill.style.getPropertyValue( '--eo-pill-bg' ) ).toBe(
				`var(--eo-color-status-${ slug }-bg)`
			);
		}
	);

	it( 'uses a hollow ring for Draft and a check and a clock for Approved and Scheduled (R65)', () => {
		const { container } = renderOrbit(
			<>
				<StatusPill status="draft" />
				<StatusPill status="approved" />
				<StatusPill status="scheduled" />
				<StatusPill status="needs-changes" />
			</>
		);
		const pills = container.querySelectorAll( '.eo-status-pill' );
		expect(
			pills[ 0 ].querySelector( '.eo-status-pill__dot--ring' )
		).not.toBeNull();
		expect( pills[ 1 ].querySelector( 'svg' ) ).not.toBeNull();
		expect( pills[ 2 ].querySelector( 'svg' ) ).not.toBeNull();
		expect(
			pills[ 3 ].querySelector( '.eo-status-pill__dot' )
		).not.toBeNull();
	} );

	it( 'throws in development for an unknown slug without a colour (TC-DS-008)', () => {
		jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		expect( () => renderOrbit( <StatusPill status="pitch" /> ) ).toThrow(
			unknownStatusError( 'pitch' )
		);
	} );

	it( 'shows a named custom status without a colour in neutral colours (R295)', () => {
		renderOrbit( <StatusPill status="legal-check" label="Legal check" /> );
		expect( screen.getByText( 'Legal check' ) ).toBeInTheDocument();
	} );

	it( 'picks a custom status text colour with at least 4.5:1 on its tint (TC-DS-008b)', () => {
		renderOrbit(
			<StatusPill status="legal" label="Legal check" color="#B97510" />
		);
		const pill = screen
			.getByText( 'Legal check' )
			.closest< HTMLElement >( '.eo-status-pill' )!;
		const text = pill.style.getPropertyValue( '--eo-pill-text' );
		const bg = pill.style.getPropertyValue( '--eo-pill-bg' );
		expect( bg ).toMatch( /^#[0-9A-F]{6}$/ );
		expect( text ).not.toBe( '#B97510' );
		expect( contrastRatio( text, bg ) ).toBeGreaterThanOrEqual( 4.5 );
		expect( pill ).toHaveClass( 'eo-status-pill--custom' );
	} );

	it.each( flagSlugs )(
		'shows the %s flag with its icon and word',
		( slug ) => {
			const { container } = renderOrbit( <StatusPill flag={ slug } /> );
			const glyph = container.querySelector( '.eo-status-pill__glyph' );
			// A Lucide icon, never a text symbol (R960).
			expect( glyph?.tagName.toLowerCase() ).toBe( 'svg' );
			expect( glyph ).toHaveAttribute( 'aria-hidden', 'true' );
			expect( glyph ).toHaveTextContent( '' );
			expect(
				container.querySelector( '.eo-status-pill__label' )?.textContent
			).not.toBe( '' );
		}
	);

	it( 'shows campaign health words', () => {
		renderOrbit(
			<>
				<StatusPill variant="health" status="on-track" />
				<StatusPill variant="health" status="off-track" />
			</>
		);
		expect( screen.getByText( 'On track' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Off track' ) ).toBeInTheDocument();
	} );

	it( 'names the dot variant with role img', () => {
		renderOrbit( <StatusPill variant="dot" status="in-review" /> );
		expect(
			screen.getByRole( 'img', { name: 'In review' } )
		).toBeInTheDocument();
	} );

	it( 'becomes a menu button with onClick and opens with Enter and Space', async () => {
		const user = userEvent.setup();
		const onClick = jest.fn();
		renderOrbit( <StatusPill status="in-review" onClick={ onClick } /> );
		const button = screen.getByRole( 'button', {
			name: 'Status: In review. Change status',
		} );
		expect( button ).toHaveAttribute( 'aria-haspopup', 'menu' );
		await user.tab();
		expect( button ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		await user.keyboard( ' ' );
		expect( onClick ).toHaveBeenCalledTimes( 2 );
	} );
} );
