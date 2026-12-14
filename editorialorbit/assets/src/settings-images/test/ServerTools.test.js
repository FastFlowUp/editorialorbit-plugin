/*
 * The server tools card renders one readable pill per format (it threw "StatusPill got the
 * unknown status" and took Settings › Images down, found by tests/e2e/specs/img/settings.spec.js).
 *
 * @covers TC-IMG-001b
 * @covers TC-IMG-001h
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { render, screen } from '@testing-library/react';
import ServerTools from '../ServerTools';

// Orbit UI isn't resolvable in the plugin's Jest; this stand-in keeps StatusPill's contract:
// a flag pill needs a known `flag`, a custom pill a hex `color` (packages/ui StatusPill).
jest.mock(
	'@editorialorbit/ui',
	() => {
		const passThrough = ( { children, title, actions } ) => (
			<div>
				{ title }
				{ actions }
				{ children }
			</div>
		);
		return {
			Banner: passThrough,
			Button: ( { children, onClick } ) => (
				<button onClick={ onClick }>{ children }</button>
			),
			Card: passThrough,
			Tooltip: ( { children } ) => children,
			StatusPill: ( { variant, flag, color, label } ) => {
				if ( variant === 'flag' && ! flag ) {
					throw new Error(
						'Orbit UI: StatusPill got the unknown status "undefined".'
					);
				}
				if (
					variant === 'custom' &&
					! /^#[0-9a-f]{6}$/i.test( color )
				) {
					throw new Error( 'A custom pill needs a hex colour.' );
				}
				return <span>{ label }</span>;
			},
		};
	},
	{ virtual: true }
);

describe( 'ServerTools', () => {
	it( 'shows the editor and a worded pill for each format', () => {
		render(
			<ServerTools
				caps={ {
					editor: 'gd',
					editor_version: null,
					checked_at: '2026-12-06T08:00:00Z',
					formats: {
						jpeg: { read: true, write: true },
						png: { read: true, write: true },
						gif: { read: true, write: true },
						webp: { read: true, write: true },
						avif: { read: true, write: false },
						heic: { read: false, write: false },
					},
				} }
				checking={ false }
				onCheck={ () => {} }
			/>
		);
		expect( screen.getByText( 'JPEG: Yes' ) ).toBeTruthy();
		expect( screen.getByText( 'AVIF: Read only' ) ).toBeTruthy();
		expect( screen.getByText( 'HEIC: No' ) ).toBeTruthy();
	} );
} );
