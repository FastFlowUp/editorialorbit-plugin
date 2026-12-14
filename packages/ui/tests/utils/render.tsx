/**
 * Renders inside an OrbitRoot with English messages, a spy `announce` and strict mode,
 * as the DS test cases' shared preconditions describe. The root is a wrapper, so
 * `rerender` keeps it.
 */
import { act, render } from '@testing-library/react';
import type { RenderOptions } from '@testing-library/react';
import type { ReactElement, ReactNode } from 'react';
import { OrbitRoot } from '../../src/provider/OrbitRoot';

export function renderOrbit(
	ui: ReactElement,
	{
		strict = true,
		dir,
		...options
	}: RenderOptions & { strict?: boolean; dir?: 'ltr' | 'rtl' } = {}
) {
	const announce = jest.fn();
	const Wrapper = ( { children }: { children?: ReactNode } ) => (
		<OrbitRoot announce={ announce } strict={ strict } dir={ dir }>
			{ children }
		</OrbitRoot>
	);
	const result = render( ui, { wrapper: Wrapper, ...options } );
	return { ...result, announce };
}

/**
 * Lets Ariakit finish its asynchronous work (composite items registering, popover
 * positioning) inside act().
 */
export const flush = () =>
	act(
		() => new Promise< void >( ( resolve ) => setTimeout( resolve, 20 ) )
	);
