/**
 * Users › Profile: Two-step verification and Ways to sign in (SCR-AUTH-05; EO-AUTH-013,
 * EO-AUTH-016…019). Mounted into `#eo-sign-in-profile`, which SignInMethods prints on the
 * person's own profile.
 */
import apiFetch from '@wordpress/api-fetch';
import { mount } from '@editorialorbit/ui/wp';
import { ProfileSignIn } from './ProfileSignIn';
import { readProfileContext } from './utils';
import './two-step.scss';

const node = document.getElementById( 'eo-sign-in-profile' );

if ( node ) {
	const context = readProfileContext( window.eorbProfileSignIn );
	const api = ( path, { method = 'GET', data } = {} ) =>
		apiFetch( { path: `/editorialorbit/v1${ path }`, method, data } );

	mount( node, <ProfileSignIn api={ api } context={ context } /> );

	// Coming back from Google or Microsoft lands on the section.
	if ( window.location.hash === '#eo-sign-in-methods' || context.message ) {
		window.setTimeout( () => {
			document
				.getElementById( 'eo-sign-in-methods' )
				?.scrollIntoView( { block: 'start' } );
		}, 50 );
	}
}
