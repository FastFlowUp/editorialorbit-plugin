/**
 * Opens a Menu from its trigger the way a keyboard user does (`↓`), so the first item
 * gets focus: Calendar and Board open "Move to…" with `M` (EO-DS-009).
 */
export function openMenu( trigger: HTMLElement | null ): void {
	if ( ! trigger ) {
		return;
	}
	trigger.focus();
	trigger.dispatchEvent(
		new KeyboardEvent( 'keydown', { key: 'ArrowDown', bubbles: true } )
	);
}

/** `M` without modifiers. */
export const isMoveMenuKey = ( event: {
	key: string;
	altKey: boolean;
	ctrlKey: boolean;
	metaKey: boolean;
} ) =>
	( event.key === 'm' || event.key === 'M' ) &&
	! event.altKey &&
	! event.ctrlKey &&
	! event.metaKey;
