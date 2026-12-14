/**
 * The writing direction of the place an overlay was opened from. Overlays render in the
 * shared portal root under `<body>`, outside the `.eo-root` that carries `dir`, so they
 * copy it onto their surface (EO-DS-003: a Drawer opens from the left in RTL).
 *
 * Render `<span ref={ hostRef } hidden />` where the overlay is declared.
 */
import { useLayoutEffect, useRef, useState } from 'react';

export function useHostDir() {
	const hostRef = useRef< HTMLSpanElement | null >( null );
	const [ dir, setDir ] = useState< 'ltr' | 'rtl' | undefined >();
	// Every render: the root's direction can change (the Storybook RTL toggle). The
	// functional update bails out when nothing changed, so this can't loop.
	// eslint-disable-next-line react-hooks/exhaustive-deps
	useLayoutEffect( () => {
		const value = hostRef.current
			?.closest( '[dir]' )
			?.getAttribute( 'dir' );
		let next: 'ltr' | 'rtl' | undefined;
		if ( value === 'rtl' || value === 'ltr' ) {
			next = value;
		}
		setDir( ( current ) => ( current === next ? current : next ) );
	} );
	return { hostRef, dir };
}
