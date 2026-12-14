/**
 * State that is controlled when `value` is defined and uncontrolled otherwise
 * (README §2: components are controlled and uncontrolled).
 */
import { useCallback, useRef, useState } from 'react';

export function useControllableState< T >(
	value: T | undefined,
	defaultValue: T
): [ T, ( next: T ) => void ] {
	const [ inner, setInner ] = useState< T >( defaultValue );
	const controlled = useRef( value !== undefined ).current;
	const current = controlled ? ( value as T ) : inner;
	const set = useCallback(
		( next: T ) => {
			if ( ! controlled ) {
				setInner( next );
			}
		},
		[ controlled ]
	);
	return [ current, set ];
}
