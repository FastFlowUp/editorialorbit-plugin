/**
 * Toast, ToastRegion and useToast() (components/toast.md, EO-DS-006).
 *
 * @covers TC-DS-006  Undo toast stays 8 s; onExpire fires once after the window; onUndo never
 * @covers TC-DS-006b The timer pauses while hovered and resumes with the time left
 * @covers TC-DS-006c Tab reaches Undo; Enter runs it; "Undone" announced; onExpire never fires
 * @covers TC-DS-006d Toasts announce politely, error toasts assertively
 */
import { act, fireEvent, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useEffect } from 'react';
import { renderOrbit } from '../../../tests/utils/render';
import { useToast } from '../../provider/feedback';
import type { ToastOptions } from '../../provider/feedback';
import { Toast } from './Toast';

let api: ReturnType< typeof useToast >;

function Harness() {
	const toast = useToast();
	useEffect( () => {
		api = toast;
	}, [ toast ] );
	return <button type="button">Page button</button>;
}

const show = ( options: ToastOptions ) => {
	let id = '';
	act( () => {
		id = api.show( options );
	} );
	return id;
};

const advance = ( ms: number ) =>
	act( () => {
		jest.advanceTimersByTime( ms );
	} );

describe( 'Toast', () => {
	beforeEach( () => {
		jest.useFakeTimers();
	} );
	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'keeps an Undo toast for 8 s and fires onExpire once after it (TC-DS-006)', () => {
		renderOrbit( <Harness /> );
		const onExpire = jest.fn();
		const onUndo = jest.fn();
		show( { message: '3 tasks moved', onUndo, onExpire } );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'3 tasks moved'
		);
		expect(
			screen.getByRole( 'button', { name: 'Undo' } )
		).toBeInTheDocument();
		advance( 7900 );
		expect( screen.queryByText( '3 tasks moved' ) ).toBeInTheDocument();
		expect( onExpire ).not.toHaveBeenCalled();
		advance( 200 );
		expect( screen.queryByText( '3 tasks moved' ) ).not.toBeInTheDocument();
		expect( onExpire ).toHaveBeenCalledTimes( 1 );
		expect( onUndo ).not.toHaveBeenCalled();
	} );

	it( 'pauses while hovered and closes 3 s after the pointer leaves (TC-DS-006b)', async () => {
		const user = userEvent.setup( {
			advanceTimers: jest.advanceTimersByTime,
		} );
		renderOrbit( <Harness /> );
		const onExpire = jest.fn();
		show( { message: '3 tasks moved', onUndo: jest.fn(), onExpire } );
		advance( 5000 );
		await user.hover( screen.getByRole( 'status' ) );
		advance( 10000 );
		expect( screen.getByText( '3 tasks moved' ) ).toBeInTheDocument();
		await user.unhover( screen.getByRole( 'status' ) );
		advance( 2900 );
		expect( screen.getByText( '3 tasks moved' ) ).toBeInTheDocument();
		advance( 200 );
		expect( screen.queryByText( '3 tasks moved' ) ).not.toBeInTheDocument();
		expect( onExpire ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'runs Undo from the keyboard and announces "Undone" (TC-DS-006c)', async () => {
		const user = userEvent.setup( {
			advanceTimers: jest.advanceTimersByTime,
		} );
		const { announce } = renderOrbit( <Harness /> );
		const onExpire = jest.fn();
		const onUndo = jest.fn();
		show( { message: '3 tasks moved', onUndo, onExpire } );
		act( () =>
			screen.getByRole( 'button', { name: 'Page button' } ).focus()
		);
		// The toast's buttons are reachable with Tab at the end of the page (it never
		// steals focus); the portal root is the last child of <body>, as in wp-admin.
		document.body.appendChild(
			document.getElementById( 'eo-portal' ) as HTMLElement
		);
		await user.tab();
		expect( screen.getByRole( 'button', { name: 'Undo' } ) ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		expect( onUndo ).toHaveBeenCalledTimes( 1 );
		expect( screen.queryByText( '3 tasks moved' ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Undone' );
		expect( announce ).toHaveBeenLastCalledWith( 'Undone', 'polite' );
		advance( 10000 );
		expect( onExpire ).not.toHaveBeenCalled();
	} );

	it( 'announces politely, and errors assertively (TC-DS-006d)', () => {
		const { announce } = renderOrbit( <Harness /> );
		show( { variant: 'success', message: 'Saved' } );
		show( { variant: 'error', message: "Couldn't save your changes." } );
		expect( announce.mock.calls ).toEqual( [
			[ 'Saved', 'polite' ],
			[ "Couldn't save your changes.", 'assertive' ],
		] );
	} );

	it( 'shows a Spinner while Undo runs, then "Undone"', async () => {
		renderOrbit( <Harness /> );
		let finish: () => void = () => {};
		const onUndo = jest.fn(
			() =>
				new Promise< void >( ( resolve ) => {
					finish = resolve;
				} )
		);
		show( { message: 'Approved', onUndo } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Undo' } ) );
		expect( screen.getByRole( 'status' ) ).toHaveAttribute(
			'aria-busy',
			'true'
		);
		expect(
			screen.queryByRole( 'button', { name: 'Undo' } )
		).not.toBeInTheDocument();
		// The window doesn't run out while Undo is in flight.
		advance( 20000 );
		expect( screen.getByText( 'Approved' ) ).toBeInTheDocument();
		await act( async () => finish() );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Undone' );
	} );

	it( 'shows an error toast when Undo fails', async () => {
		const { announce } = renderOrbit( <Harness /> );
		show( {
			message: 'Approved',
			onUndo: () => Promise.reject( new Error( '' ) ),
		} );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Undo' } ) );
		} );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			"Couldn't undo. Try again."
		);
		expect( announce ).toHaveBeenLastCalledWith(
			"Couldn't undo. Try again.",
			'assertive'
		);
	} );

	it( 'keeps error toasts until dismissed, with a Dismiss button', () => {
		renderOrbit( <Harness /> );
		const onDismiss = jest.fn();
		show( {
			variant: 'error',
			message: "Couldn't approve “Lumen 3.0 launch FAQ”. Try again.",
			onDismiss,
		} );
		advance( 60000 );
		expect( screen.getByRole( 'status' ) ).toBeInTheDocument();
		fireEvent.click( screen.getByRole( 'button', { name: 'Dismiss' } ) );
		expect( screen.queryByRole( 'status' ) ).not.toBeInTheDocument();
		expect( onDismiss ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'closes plain toasts after 5 s and Esc dismisses the focused toast', () => {
		renderOrbit( <Harness /> );
		show( { message: 'Saved' } );
		advance( 4900 );
		expect( screen.getByText( 'Saved' ) ).toBeInTheDocument();
		advance( 200 );
		expect( screen.queryByText( 'Saved' ) ).not.toBeInTheDocument();

		const onDismiss = jest.fn();
		show( {
			message: 'Task created',
			action: { label: 'View', onAction: jest.fn() },
			onDismiss,
		} );
		const view = screen.getByRole( 'button', { name: 'View' } );
		act( () => view.focus() );
		fireEvent.keyDown( view, { key: 'Escape' } );
		expect( screen.queryByText( 'Task created' ) ).not.toBeInTheDocument();
		expect( onDismiss ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'shows one toast at a time; a plain toast waits behind an Undo', () => {
		renderOrbit( <Harness /> );
		const firstExpire = jest.fn();
		show( {
			message: 'Approved',
			onUndo: jest.fn(),
			onExpire: firstExpire,
		} );
		show( { message: 'Saved' } );
		expect( screen.getAllByRole( 'status' ) ).toHaveLength( 1 );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Approved' );
		// A newer Undo replaces the visible one, which is committed.
		const secondExpire = jest.fn();
		show( {
			message: '3 tasks moved',
			onUndo: jest.fn(),
			onExpire: secondExpire,
		} );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'3 tasks moved'
		);
		expect( firstExpire ).toHaveBeenCalledTimes( 1 );
		advance( 8100 );
		expect( secondExpire ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'Saved' );
	} );

	it( 'renders the region only while a toast shows, labelled for F6', () => {
		renderOrbit( <Harness /> );
		expect( screen.queryByRole( 'region' ) ).not.toBeInTheDocument();
		show( { message: 'Saved' } );
		const region = screen.getByRole( 'region', { name: 'Notifications' } );
		expect( region.closest( '.eo-portal' ) ).not.toBeNull();
	} );

	it( 'moves focus into the region and back with F6, and runs Undo with Alt+Z', () => {
		renderOrbit( <Harness /> );
		const onUndo = jest.fn();
		show( { message: 'Approved', onUndo } );
		const page = screen.getByRole( 'button', { name: 'Page button' } );
		act( () => page.focus() );
		fireEvent.keyDown( page, { key: 'F6' } );
		expect( screen.getByRole( 'button', { name: 'Undo' } ) ).toHaveFocus();
		fireEvent.keyDown( page.ownerDocument.activeElement as Element, {
			key: 'F6',
		} );
		expect( page ).toHaveFocus();
		fireEvent.keyDown( page, { key: 'z', code: 'KeyZ', altKey: true } );
		expect( onUndo ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'renders a standalone toast with its variant and forwards the ref', () => {
		const ref = { current: null as HTMLDivElement | null };
		renderOrbit(
			<Toast
				ref={ ref }
				variant="success"
				message="Published"
				className="extra"
			/>
		);
		expect( ref.current ).toHaveClass(
			'eo-toast',
			'eo-toast--success',
			'extra'
		);
		expect( ref.current?.querySelector( '.eo-glyph' ) ).toHaveAttribute(
			'aria-hidden',
			'true'
		);
	} );
} );
