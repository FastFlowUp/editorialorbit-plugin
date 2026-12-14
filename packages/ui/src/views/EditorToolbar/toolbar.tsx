/**
 * The toolbar primitive under EditorToolbar (components/editor-toolbar.md "Built on"):
 * Ariakit `Toolbar` and `ToolbarItem` with Orbit UI's direction. One tab stop, `←`/`→`
 * between items (mirrored in RTL), `Home`/`End` to the ends.
 *
 * It lives in the core bundle, not the lazy `editor` chunk: Ariakit's composite code is
 * already here for Tabs, Menu and Select, so the toolbar adds a few hundred bytes, while
 * a chunk would carry its own ~18 KB copy (R85). Items render Orbit UI controls
 * (`<ToolbarItem render={ <IconButton … /> } />`), and a `Menu` or `Select` trigger can be
 * a toolbar item because they share this Ariakit copy.
 */
import {
	Toolbar as AriakitToolbar,
	ToolbarItem as AriakitToolbarItem,
} from '@ariakit/react';
import type { ToolbarItemProps as AriakitToolbarItemProps } from '@ariakit/react';
import { forwardRef } from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useHostDir } from '../../internal/useHostDir';

export interface ToolbarProps extends HTMLAttributes< HTMLDivElement > {
	/** Names the toolbar ("Formatting"). */
	'aria-label'?: string;
	/** `aria-controls`: the id of the editor the toolbar acts on. */
	'aria-controls'?: string;
	children?: ReactNode;
	/** Appended to `eo-toolbar`; the ref is forwarded to the `role="toolbar"` element. */
	className?: string;
}

/** `role="toolbar"` with roving focus across its `ToolbarItem`s. */
export const Toolbar = forwardRef< HTMLDivElement, ToolbarProps >(
	function Toolbar( { className, children, ...rest }, ref ) {
		const { hostRef, dir } = useHostDir();
		return (
			<AriakitToolbar
				ref={ ref }
				rtl={ dir === 'rtl' }
				className={ cx( 'eo-toolbar', className ) }
				{ ...rest }
			>
				<span ref={ hostRef } hidden />
				{ children }
			</AriakitToolbar>
		);
	}
);

export type ToolbarItemProps = AriakitToolbarItemProps;

/** One stop of the toolbar's roving focus; `render` the Orbit UI control it is. */
export const ToolbarItem = AriakitToolbarItem;
