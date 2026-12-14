/**
 * Reads the writing direction an element renders in, so arrow keys follow the visual
 * direction in RTL (EO-DS-003).
 */
import { useLayoutEffect, useState } from 'react';
import type { RefObject } from 'react';

export function useIsRtl( ref: RefObject< HTMLElement > ): boolean {
	const [ rtl, setRtl ] = useState( false );
	useLayoutEffect( () => {
		const element = ref.current;
		if ( ! element ) {
			return;
		}
		const view = element.ownerDocument.defaultView;
		const direction =
			view?.getComputedStyle( element ).direction ||
			element.closest( '[dir]' )?.getAttribute( 'dir' );
		setRtl( direction === 'rtl' );
	}, [ ref ] );
	return rtl;
}
