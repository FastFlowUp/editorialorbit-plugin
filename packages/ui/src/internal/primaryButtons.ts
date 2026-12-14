/**
 * "One primary button per view" (ux-guidelines §5, R62c): in strict mode, a second
 * mounted primary Button inside the same view logs a development warning.
 *
 * A view is the closest `[data-eo-view]`, dialog, or `.eo-root` around the button.
 */
const VIEW_SELECTOR =
	'[data-eo-view], [role="dialog"], [role="alertdialog"], .eo-root';

const registry = new WeakMap< Element, Set< HTMLElement > >();

export const TWO_PRIMARY_WARNING =
	'Orbit UI: More than one primary button in this view (ux-guidelines §5). Make the others secondary or move them into a Menu.';

/**
 * Registers a primary button. Returns the cleanup and whether the view now has more
 * than one.
 */
export function registerPrimary( button: HTMLElement ): {
	unregister: () => void;
	duplicate: boolean;
} {
	const view = button.closest( VIEW_SELECTOR ) ?? button.ownerDocument.body;
	let buttons = registry.get( view );
	if ( ! buttons ) {
		buttons = new Set();
		registry.set( view, buttons );
	}
	buttons.add( button );
	const set = buttons;
	return {
		duplicate: set.size > 1,
		unregister: () => {
			set.delete( button );
		},
	};
}
