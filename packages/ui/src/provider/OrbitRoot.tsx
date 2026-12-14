/**
 * OrbitRoot: an `.eo-root` element with an OrbitProvider inside, plus the root's
 * `ToastRegion` and `ConfirmHost` (toast.md, dialog.md). Used by Storybook, tests and
 * the standalone app; in wp-admin `mount()` uses the server-rendered node.
 */
import { forwardRef } from 'react';
import type { HTMLAttributes } from 'react';
import { ConfirmHost } from '../components/Dialog/ConfirmDialog';
import { ToastRegion } from '../components/Toast/ToastRegion';
import { OrbitProvider } from './OrbitProvider';
import type { OrbitProviderProps } from './OrbitProvider';

export interface OrbitRootProps
	extends OrbitProviderProps,
		Omit< HTMLAttributes< HTMLDivElement >, 'children' > {}

export const OrbitRoot = forwardRef< HTMLDivElement, OrbitRootProps >(
	function OrbitRoot(
		{
			children,
			messages,
			announce,
			dateAdapter,
			linkComponent,
			strict,
			portalElement,
			shortcutsEnabled,
			avatarPhotos,
			storage,
			className,
			...rest
		},
		ref
	) {
		return (
			<div
				ref={ ref }
				className={ className ? `eo-root ${ className }` : 'eo-root' }
				data-orbit-ready=""
				{ ...rest }
			>
				<OrbitProvider
					messages={ messages }
					announce={ announce }
					dateAdapter={ dateAdapter }
					linkComponent={ linkComponent }
					strict={ strict }
					portalElement={ portalElement }
					shortcutsEnabled={ shortcutsEnabled }
					avatarPhotos={ avatarPhotos }
					storage={ storage }
				>
					{ children }
					<ToastRegion />
					<ConfirmHost />
				</OrbitProvider>
			</div>
		);
	}
);
