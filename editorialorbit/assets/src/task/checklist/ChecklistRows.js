/**
 * Checklist results as an Orbit UI Checklist. A failing row with a fix link gets the
 * component's "Go to field" link to the tab where it's fixed (checklist.md `check`).
 */
import { Checklist } from '@editorialorbit/ui';

/**
 * @param {Object}   props
 * @param {Object[]} props.items     Rows from checklistItems().
 * @param {string}   [props.variant] Checklist variant (`compact` by default).
 * @param {string}   [props.title]   Title (`check` variant).
 * @param {boolean}  [props.busy]    Re-checking.
 * @return {Element} Checklist.
 */
export default function ChecklistRows( {
	items,
	variant = 'compact',
	title,
	busy = false,
} ) {
	return (
		<Checklist
			variant={ variant }
			title={ title }
			busy={ busy }
			items={ items }
		/>
	);
}
