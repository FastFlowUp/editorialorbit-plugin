/**
 * The current step's to-do list in the Steps panel (EO-WF-008, SCR-WF-02 "Current step
 * card"): the step's actions from the builder ("What they can do") that leave something on the
 * task, each marked done once the task shows it (R765). Edit content and Edit fields only say
 * what the person may change, and Approve and Publish are the step's own buttons, so they
 * aren't listed; neither are actions an add-on registered.
 */
import { __ } from '@wordpress/i18n';

/**
 * Labels of the actions a step can list (StepActions::all()).
 *
 * @return {Object<string, string>} Action key → label.
 */
export function todoLabels() {
	return {
		setPublishDate: __( 'Set publish date', 'editorialorbit' ),
		selectImage: __( 'Select featured image', 'editorialorbit' ),
		editLabels: __( 'Edit labels', 'editorialorbit' ),
		editCustomFields: __( 'Edit custom fields', 'editorialorbit' ),
	};
}

/**
 * Whether the task shows an action as done.
 *
 * @param {string}  key        Action key.
 * @param {Object}  task       Task.
 * @param {boolean} [hasImage] Whether the task has a featured image.
 * @return {boolean} Done.
 */
function isDone( key, task, hasImage ) {
	switch ( key ) {
		case 'setPublishDate':
			return Boolean( task?.planned_at || task?.scheduled_at );
		case 'selectImage':
			return Boolean( hasImage );
		case 'editLabels':
			return Object.values( task?.labels || {} ).some(
				( list ) => Array.isArray( list ) && list.length > 0
			);
		case 'editCustomFields':
			return Object.values( task?.fields || {} ).some(
				( value ) =>
					value !== null &&
					value !== '' &&
					! ( Array.isArray( value ) && ! value.length )
			);
		default:
			return false;
	}
}

/**
 * Checklist items for a step's actions.
 *
 * @param {Object}  step       Run step (`actions[]`).
 * @param {Object}  task       Task.
 * @param {boolean} [hasImage] Whether the task has a featured image.
 * @return {Array<{id: string, label: string, status: string}>} Items.
 */
export function todoItems( step, task, hasImage = false ) {
	const labels = todoLabels();
	return ( step?.actions || [] )
		.filter( ( key ) => labels[ key ] )
		.map( ( key ) => ( {
			id: key,
			label: labels[ key ],
			status: isDone( key, task, hasImage ) ? 'done' : 'open',
		} ) );
}

/**
 * Whether the Steps panel warns that editing sends the task back to review (R18, R765,
 * TC-WF-004af): the task is approved and not yet scheduled or published, the viewer can edit
 * it, and its set of steps resets approvals on edits (`run.resets_on_edit`; "Re-approve after
 * edits" off keeps the approval, TC-WF-004ae).
 *
 * @param {Object|null} task Task with its run.
 * @return {boolean} Warn.
 */
export function editSendsBack( task ) {
	return (
		task?.status === 'approved' &&
		Boolean( task?.can?.edit ) &&
		task?.run?.resets_on_edit === true
	);
}
