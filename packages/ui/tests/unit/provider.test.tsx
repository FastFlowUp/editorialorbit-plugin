/**
 * OrbitProvider, OrbitRoot and the portal root (M1-T119).
 *
 * @covers TC-DS-002d (unit part) Overlays render inside body > div.eo-root.eo-portal, never directly in <body>
 * @covers TC-DS-013  Components render through OrbitProvider with no WordPress globals
 */
import { act, render, screen } from '@testing-library/react';
import { Dialog, Popover, PopoverProvider } from '@ariakit/react';
import {
	OrbitPortal,
	OrbitProvider,
	OrbitRoot,
	PORTAL_SELECTOR,
	statusStyle,
	useAnnounce,
	useDateAdapter,
	useMessages,
	useOrbit,
	usePortal,
	IconClose,
	createIntlDateAdapter,
} from '../../src';

afterEach( () => {
	document.body.innerHTML = '';
} );

function Messages() {
	const messages = useMessages();
	return <span>{ messages.close }</span>;
}

describe( 'OrbitRoot and OrbitProvider', () => {
	it( 'renders an .eo-root with English messages and no WordPress globals', () => {
		expect( ( window as any ).wp ).toBeUndefined();
		const { container } = render(
			<OrbitRoot>
				<Messages />
			</OrbitRoot>
		);
		const root = container.firstElementChild as HTMLElement;
		expect( root ).toHaveClass( 'eo-root' );
		expect( root ).toHaveAttribute( 'data-orbit-ready' );
		expect( screen.getByText( 'Close' ) ).toBeInTheDocument();
	} );

	it( 'uses the messages it is given', () => {
		render(
			<OrbitProvider messages={ { close: 'Schließen' } }>
				<Messages />
			</OrbitProvider>
		);
		expect( screen.getByText( 'Schließen' ) ).toBeInTheDocument();
	} );

	it( 'creates one portal root as the last child of <body>', () => {
		render(
			<>
				<OrbitProvider />
				<OrbitProvider />
			</>
		);
		const portals = document.querySelectorAll( '.eo-portal' );
		expect( portals ).toHaveLength( 1 );
		expect( portals[ 0 ].parentElement ).toBe( document.body );
		expect( portals[ 0 ] ).toHaveClass( 'eo-root' );
		expect( portals[ 0 ] ).toBe( document.body.lastElementChild );
	} );

	it( 'renders OrbitPortal content inside the portal root', () => {
		render(
			<OrbitRoot>
				<OrbitPortal>
					<p>In the portal</p>
				</OrbitPortal>
			</OrbitRoot>
		);
		const text = screen.getByText( 'In the portal' );
		expect( text.closest( PORTAL_SELECTOR ) ).not.toBeNull();
		expect( text.parentElement ).not.toBe( document.body );
	} );

	it( 'puts Ariakit dialogs and popovers in the portal root, not directly in <body>', async () => {
		function Overlays() {
			const portalElement = usePortal() ?? undefined;
			return (
				<>
					<Dialog
						open
						portalElement={ portalElement }
						aria-label="Test dialog"
					>
						Dialog body
					</Dialog>
					<PopoverProvider open>
						<Popover
							portal
							portalElement={ portalElement }
							aria-label="Test popover"
						>
							Popover body
						</Popover>
					</PopoverProvider>
				</>
			);
		}
		await act( async () => {
			render(
				<OrbitRoot>
					<Overlays />
				</OrbitRoot>
			);
		} );
		expect( document.querySelector( '.eo-portal' ) ).toHaveAttribute(
			'id',
			'eo-portal'
		);
		for ( const label of [ 'Test dialog', 'Test popover' ] ) {
			const overlay = document.querySelector(
				`[aria-label="${ label }"]`
			);
			expect( overlay ).not.toBeNull();
			expect( overlay!.closest( PORTAL_SELECTOR ) ).not.toBeNull();
			expect( overlay!.parentElement ).not.toBe( document.body );
		}
		for ( const child of Array.from( document.body.children ) ) {
			// Only our roots (and Testing Library's container) sit directly in <body>.
			expect(
				child.classList.contains( 'eo-portal' ) ||
					child.querySelector( '.eo-root' )
			).toBeTruthy();
		}
	} );

	it( 'announces through its own live region when no announcer is given', () => {
		jest.useFakeTimers();
		function Announcer() {
			const announce = useAnnounce();
			return (
				<button onClick={ () => announce( 'Task moved', 'assertive' ) }>
					Go
				</button>
			);
		}
		render(
			<OrbitRoot>
				<Announcer />
			</OrbitRoot>
		);
		act( () => {
			screen.getByText( 'Go' ).click();
			jest.runAllTimers();
		} );
		const region = document.querySelector(
			`${ PORTAL_SELECTOR } [data-eo-live="assertive"]`
		);
		expect( region ).toHaveTextContent( 'Task moved' );
		expect( region ).toHaveAttribute( 'aria-live', 'assertive' );
		jest.useRealTimers();
	} );

	it( 'passes a custom announcer and date adapter', () => {
		const announce = jest.fn();
		const dateAdapter = createIntlDateAdapter( {
			timeZone: 'Europe/London',
			locale: 'en-GB',
		} );
		function Probe() {
			const dates = useDateAdapter();
			useAnnounce()( 'Saved' );
			return <span>{ dates.toLocalDate( '2026-11-09T23:30:00Z' ) }</span>;
		}
		render(
			<OrbitProvider announce={ announce } dateAdapter={ dateAdapter }>
				<Probe />
			</OrbitProvider>
		);
		expect( announce ).toHaveBeenCalledWith( 'Saved' );
		expect( screen.getByText( '2026-11-09' ) ).toBeInTheDocument();
	} );

	it( 'throws a clear error outside a provider', () => {
		const spy = jest
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );
		function Orphan() {
			useOrbit();
			return null;
		}
		expect( () => render( <Orphan /> ) ).toThrow( /OrbitProvider/ );
		spy.mockRestore();
	} );
} );

describe( 'tokens and icons', () => {
	it( 'exports status styles from the generated tokens', () => {
		expect( statusStyle( 'in-review' ) ).toMatchObject( {
			text: '#8A5710',
			bg: '#F8EFDC',
			vars: { text: 'var(--eo-color-status-in-review-text)' },
		} );
		expect( statusStyle( 'pitch' ) ).toBeUndefined();
	} );

	it( 'renders Lucide icons', () => {
		const { container } = render( <IconClose aria-hidden /> );
		expect( container.querySelector( 'svg' ) ).not.toBeNull();
	} );
} );
