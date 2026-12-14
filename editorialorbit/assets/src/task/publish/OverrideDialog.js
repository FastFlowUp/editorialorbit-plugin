/**
 * Publish without approval (M1-T39, SCR-WF-04, EO-WF-019, R19): an administrator with
 * `eorb_override_gate` publishes, or schedules, a task the Approval check still blocks. A
 * reason of 10–5,000 characters is required; the dialog names the approvers and the author
 * who are told. Confirming asks `POST /tasks/{id}/gate/override` for a one-time pass (15 min),
 * then runs the same Publish or Schedule as the header.
 *
 * The link is offered when the run lists `override` in `available_actions`; the server sends
 * who is told in `run.override.notifies`. The badge afterwards is WithoutApprovalBadge.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Banner, Button, ConfirmDialog } from '@editorialorbit/ui';
import { isFuture } from './model';

/**
 * Whether the viewer is offered "Publish without approval…".
 *
 * @param {Object} task Task with its run (`include[]=run`).
 * @return {boolean} Offered.
 */
export function canOverride( task ) {
	return Boolean( task?.run?.available_actions?.includes( 'override' ) );
}

/**
 * "Priya Raman (approver), Daniel Okafor (author)".
 *
 * @param {Object[]} people `[{name, role}]`.
 * @return {string} Names.
 */
export function notifyList( people ) {
	return ( people || [] )
		.filter( ( person ) => person?.name )
		.map( ( person ) =>
			person.role === 'approver'
				? sprintf(
						/* translators: %s: a person's name. */
						__( '%s (approver)', 'editorialorbit' ),
						person.name
				  )
				: sprintf(
						/* translators: %s: a person's name. */
						__( '%s (author)', 'editorialorbit' ),
						person.name
				  )
		)
		.join( ', ' );
}

/**
 * The "Publish without approval…" link (Approval check, SCR-WF-03).
 *
 * @param {Object}   props
 * @param {Function} props.onClick Open the dialog.
 */
export function OverrideLink( { onClick } ) {
	return (
		<Button
			variant="link"
			size="sm"
			className="eo-publish-override-link"
			onClick={ onClick }
		>
			{ __( 'Publish without approval…', 'editorialorbit' ) }
		</Button>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.task         Task with its run.
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange `( open ) => void`.
 * @param {Function} props.onConfirm    `( reason ) => Promise`: rejects with the message to show.
 */
export function OverrideDialog( { task, open, onOpenChange, onConfirm } ) {
	const people = task?.run?.override?.notifies || [];
	const names = notifyList( people );
	const plain = people
		.map( ( person ) => person?.name )
		.filter( Boolean )
		.join( ', ' );
	const scheduling = isFuture( task?.planned_at );
	const title =
		task?.display_title ||
		task?.title ||
		__( 'Untitled', 'editorialorbit' );

	return (
		<ConfirmDialog
			open={ open }
			onOpenChange={ onOpenChange }
			size="md"
			className="eo-override-dialog"
			title={ __( 'Publish without approval?', 'editorialorbit' ) }
			reason={ {
				label: __( 'Why can’t this wait?', 'editorialorbit' ),
				help: plain
					? sprintf(
							/* translators: %s: names of the people who are told. */
							__( '%s will see this.', 'editorialorbit' ),
							plain
					  )
					: __(
							'This is kept in the activity log.',
							'editorialorbit'
					  ),
				minLength: 10,
				maxLength: 5000,
			} }
			primaryAction={ {
				label: scheduling
					? __( 'Schedule without approval', 'editorialorbit' )
					: __( 'Publish without approval', 'editorialorbit' ),
				tone: 'danger',
				onAction: ( reason ) => onConfirm( reason ),
			} }
		>
			<Banner kind="warning" className="eo-override-dialog__warning">
				{ names
					? sprintf(
							/* translators: 1: task title, 2: names of the people who are told, e.g. "Priya Raman (approver)". */
							__(
								'This skips the approval step for “%1$s”. This is recorded in the activity log and %2$s will be notified.',
								'editorialorbit'
							),
							title,
							names
					  )
					: sprintf(
							/* translators: %s: task title. */
							__(
								'This skips the approval step for “%s”. This is recorded in the activity log.',
								'editorialorbit'
							),
							title
					  ) }
			</Banner>
		</ConfirmDialog>
	);
}
