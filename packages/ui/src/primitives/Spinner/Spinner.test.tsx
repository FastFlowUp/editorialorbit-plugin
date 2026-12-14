/**
 * Spinner (components/spinner.md).
 *
 * @covers TC-DS-006f (unit part) A page Spinner appears only after 300 ms
 */
import { act, screen } from '@testing-library/react';
import { Spinner } from './Spinner';
import { renderOrbit } from '../../../tests/utils/render';

afterEach( () => {
	jest.useRealTimers();
} );

describe( 'Spinner', () => {
	it( 'is a polite status named "Loading…" by default', () => {
		renderOrbit( <Spinner /> );
		const status = screen.getByRole( 'status' );
		expect( status ).toHaveTextContent( 'Loading…' );
		expect( status ).toHaveClass( 'eo-spinner', 'eo-spinner--md' );
	} );

	it( 'uses its label and can show it', () => {
		const { container } = renderOrbit(
			<Spinner label="Checking connection…" visibleLabel />
		);
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Checking connection…'
		);
		expect(
			container.querySelector( '.eo-spinner__label' )
		).toBeInTheDocument();
	} );

	it( 'has no status role when aria-hidden (inside a button)', () => {
		const { container } = renderOrbit( <Spinner aria-hidden="true" /> );
		expect( screen.queryByRole( 'status' ) ).toBeNull();
		expect( container.querySelector( '.eo-spinner' ) ).toHaveAttribute(
			'aria-hidden',
			'true'
		);
	} );

	it( 'waits 300 ms before a page spinner appears (TC-DS-006f)', () => {
		jest.useFakeTimers();
		renderOrbit( <Spinner variant="page" label="Loading tasks" /> );
		expect( screen.queryByRole( 'status' ) ).toBeNull();
		act( () => {
			jest.advanceTimersByTime( 299 );
		} );
		expect( screen.queryByRole( 'status' ) ).toBeNull();
		act( () => {
			jest.advanceTimersByTime( 1 );
		} );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Loading tasks'
		);
		expect( screen.getByRole( 'status' ) ).toHaveClass(
			'eo-spinner--page',
			'eo-spinner--lg'
		);
	} );
} );
