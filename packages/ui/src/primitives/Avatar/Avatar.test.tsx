/**
 * Avatar and AvatarGroup (components/avatar.md).
 *
 * @covers TC-DS-008e Initials, a stable tint from the user ID, the name as accessible name, and "+2" naming the hidden people
 */
import { fireEvent, screen } from '@testing-library/react';
import { Avatar, AvatarGroup, avatarHue } from './Avatar';
import { OrbitProvider } from '../../provider/OrbitProvider';
import { renderOrbit } from '../../../tests/utils/render';

describe( 'Avatar', () => {
	it( 'shows initials in the same tint every time, named by the person (TC-DS-008e)', () => {
		renderOrbit(
			<>
				<Avatar name="Priya Raman" id={ 42 } />
				<Avatar name="Priya Raman" id={ 42 } />
			</>
		);
		const [ first, second ] = screen.getAllByRole( 'img', {
			name: 'Priya Raman',
		} );
		expect( first ).toHaveTextContent( 'PR' );
		const tint = [ ...first.classList ].find( ( name ) =>
			/^eo-avatar--(blue|violet|mint|amber|rose|sky|orange)$/.test( name )
		);
		expect( tint ).toBeDefined();
		expect( second ).toHaveClass( tint! );
		expect( avatarHue( 42 ) ).toBe( avatarHue( 42 ) );
	} );

	it( 'spreads people over seven tints and keeps slate for no access', () => {
		const hues = new Set(
			Array.from( { length: 14 }, ( _, id ) => avatarHue( id ) )
		);
		expect( hues.size ).toBe( 7 );
		expect( hues.has( 'slate' ) ).toBe( false );
	} );

	it( 'makes initials from one name or an email', () => {
		renderOrbit(
			<>
				<Avatar name="Maya" />
				<Avatar name="sam@lumen.com" />
			</>
		);
		expect( screen.getByRole( 'img', { name: 'Maya' } ) ).toHaveTextContent(
			/^M$/
		);
		expect(
			screen.getByRole( 'img', { name: 'sam@lumen.com' } )
		).toHaveTextContent( /^S$/ );
	} );

	it( 'reads a team and an unassigned avatar', () => {
		renderOrbit(
			<>
				<Avatar name="Lumen editors" kind="team" />
				<Avatar name="" />
			</>
		);
		expect(
			screen.getByRole( 'img', { name: 'Lumen editors (team)' } )
		).toBeInTheDocument();
		const empty = screen.getByRole( 'img', { name: 'Unassigned' } );
		expect( empty ).toHaveClass( 'eo-avatar--empty' );
		expect( empty ).toHaveTextContent( '' );
	} );

	it( 'is hidden when decorative', () => {
		const { container } = renderOrbit(
			<Avatar name="Maya Chen" decorative />
		);
		expect( screen.queryByRole( 'img' ) ).toBeNull();
		expect( container.querySelector( '.eo-avatar' ) ).toHaveAttribute(
			'aria-hidden',
			'true'
		);
	} );

	it( 'shows a photo only when photos are allowed, and falls back to initials on error', () => {
		const { container, rerender } = renderOrbit(
			<Avatar name="Maya Chen" src="/maya.png" />
		);
		expect( container.querySelector( 'img' ) ).toBeNull();
		rerender(
			<OrbitProvider avatarPhotos>
				<Avatar name="Maya Chen" src="/maya.png" />
			</OrbitProvider>
		);
		const photo = container.querySelector( 'img' )!;
		expect( photo ).toHaveAttribute( 'alt', '' );
		fireEvent.error( photo );
		expect( container.querySelector( 'img' ) ).toBeNull();
		expect(
			screen.getByRole( 'img', { name: 'Maya Chen' } )
		).toHaveTextContent( 'MC' );
	} );

	it( 'is not in the tab order', () => {
		renderOrbit( <Avatar name="Maya Chen" tooltip /> );
		expect(
			screen.getByRole( 'img', { name: 'Maya Chen' } )
		).not.toHaveAttribute( 'tabindex' );
	} );
} );

describe( 'AvatarGroup', () => {
	it( 'shows max avatars then "+2" naming the hidden people (TC-DS-008e)', () => {
		renderOrbit(
			<AvatarGroup max={ 3 } label="Following">
				<Avatar name="Maya Chen" id={ 1 } />
				<Avatar name="Priya Raman" id={ 42 } />
				<Avatar name="Daniel Okafor" id={ 3 } />
				<Avatar name="Lena Park" id={ 4 } />
				<Avatar name="Sam Ito" id={ 5 } />
			</AvatarGroup>
		);
		const group = screen.getByRole( 'group', {
			name: 'Following: Maya Chen, Priya Raman, Daniel Okafor and 2 others',
		} );
		const more = screen.getByRole( 'img', {
			name: '2 more: Lena Park, Sam Ito',
		} );
		expect( more ).toHaveTextContent( '+2' );
		expect( group.querySelectorAll( '[role="img"]' ) ).toHaveLength( 4 );
	} );

	it( 'has no overflow when everyone fits', () => {
		renderOrbit(
			<AvatarGroup>
				<Avatar name="Maya Chen" />
				<Avatar name="Sam Ito" />
			</AvatarGroup>
		);
		expect(
			screen.getByRole( 'group', { name: 'Maya Chen, Sam Ito' } )
		).toBeInTheDocument();
		expect( screen.queryByText( /^\+/ ) ).toBeNull();
	} );
} );
