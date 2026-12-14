/**
 * OrbitPortal: Ariakit's Portal pointed at the shared `div.eo-root.eo-portal`.
 * Overlay components pass the same element to Ariakit's `portalElement`.
 */
import { Portal } from '@ariakit/react';
import type { ReactNode } from 'react';
import { usePortal } from './usePortal';

export interface OrbitPortalProps {
	children?: ReactNode;
}

export function OrbitPortal( { children }: OrbitPortalProps ) {
	const portalElement = usePortal();
	return (
		<Portal portalElement={ portalElement ?? undefined }>
			{ children }
		</Portal>
	);
}
