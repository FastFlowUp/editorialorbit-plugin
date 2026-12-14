/**
 * Merges a forwarded ref with a local one.
 */
import { useCallback } from 'react';
import type { ForwardedRef, MutableRefObject } from 'react';

export function useMergedRef< T >(
	forwarded: ForwardedRef< T >,
	local: MutableRefObject< T | null >
) {
	return useCallback(
		( node: T | null ) => {
			local.current = node;
			if ( typeof forwarded === 'function' ) {
				forwarded( node );
			} else if ( forwarded ) {
				forwarded.current = node;
			}
		},
		[ forwarded, local ]
	);
}
