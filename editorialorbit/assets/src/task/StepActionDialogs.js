/**
 * The step action dialogs of the task page (M1-T43): Ask for changes (SCR-WF-14), with the
 * "Send it back to" step picker (EO-WF-011), and Skip step (EO-WF-012).
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Dialog, FormField, Select, Textarea } from '@editorialorbit/ui';
import {
	currentReviews,
	currentRunStep,
	sendBackTargets,
	stepAssignee,
} from './model';

export const MAX_COMMENT = 5000;

/**
 * A comment field with the counter near the limit.
 *
 * @param {Object}   props
 * @param {string}   props.label    Label.
 * @param {boolean}  props.required Required.
 * @param {string}   props.help     Help text.
 * @param {string}   props.value    Value.
 * @param {Function} props.onChange `( value ) => void`.
 */
function CommentField( { label, required, help, value, onChange } ) {
	return (
		<FormField
			label={ label }
			required={ required }
			optional={ ! required }
			help={ help }
			counter={
				value.length > MAX_COMMENT * 0.9
					? { value: value.length, max: MAX_COMMENT }
					: undefined
			}
		>
			<Textarea
				variant="comment"
				rows={ 4 }
				maxRows={ 10 }
				maxLength={ MAX_COMMENT }
				value={ value }
				onChange={ ( next ) => onChange( next ) }
			/>
		</FormField>
	);
}

/**
 * "Step 2 · Draft · Daniel Okafor".
 *
 * @param {Object} step  Run step.
 * @param {number} index Its place in the run, from 0.
 * @return {string} Label.
 */
export function stepOptionLabel( step, index ) {
	const who = stepAssignee( step )?.name;
	return [
		sprintf(
			/* translators: %d: step number. */
			__( 'Step %d', 'editorialorbit' ),
			index + 1
		),
		step.name,
		who,
	]
		.filter( Boolean )
		.join( ' · ' );
}

/**
 * Ask for changes (SCR-WF-14, R17, R48). It sends the task back to the first step; with
 * `send_back` in the run's actions the approver picks the earlier step that needs changes.
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Close.
 * @param {Object}   props.run          The task's run (`include[]=run`).
 * @param {Function} props.onSend       `( comment, toStepId|null ) => Promise`.
 * @param {string}   [props.reviewer]   The reviewer row that asks ("Legal"), with several
 *                                      reviewers on the step (EO-WF-036): the whole step
 *                                      goes back to the writer, so there's no step to pick.
 */
export function AskForChangesDialog( {
	open,
	onOpenChange,
	run,
	onSend,
	reviewer,
} ) {
	const targets = sendBackTargets( run );
	const pick =
		( run?.available_actions || [] ).includes( 'send_back' ) &&
		! currentReviews( run );
	const [ comment, setComment ] = useState( '' );
	const [ target, setTarget ] = useState( '' );

	useEffect( () => {
		if ( open ) {
			setComment( '' );
			setTarget(
				targets.preferred ? String( targets.preferred.id ) : ''
			);
		}
		// Reset only when the dialog opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const options = targets.steps.map( ( { step, index } ) => ( {
		value: String( step.id ),
		label: stepOptionLabel( step, index ),
	} ) );
	const chosen = targets.steps.find(
		( { step } ) => String( step.id ) === target
	)?.step;
	const who = stepAssignee( chosen )?.name;

	let missing;
	if ( pick && ! target ) {
		missing = __( 'Pick the step that needs changes.', 'editorialorbit' );
	} else if ( ! comment.trim() ) {
		missing = __(
			'Add a comment so they know what to change.',
			'editorialorbit'
		);
	}

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={
				reviewer
					? sprintf(
							/* translators: %s: reviewer name, e.g. "Legal". */
							__( 'Ask for changes as %s', 'editorialorbit' ),
							reviewer
					  )
					: __( 'Ask for changes', 'editorialorbit' )
			}
			description={
				pick
					? __(
							'Tell them what to change. The task goes back to the step you pick as Needs changes.',
							'editorialorbit'
					  )
					: __(
							'Tell the writer what to change. The task goes back to them as Needs changes.',
							'editorialorbit'
					  )
			}
			primaryAction={ {
				label: __( 'Ask for changes', 'editorialorbit' ),
				disabledReason: missing,
				onAction: () =>
					onSend(
						comment.trim(),
						pick && target ? Number( target ) : null
					),
			} }
		>
			{ pick && (
				<FormField
					label={ __( 'Send it back to', 'editorialorbit' ) }
					required
					help={
						who
							? sprintf(
									/* translators: %s: person or team the step is with. */
									__(
										'%s gets your comment. Every step after it starts again, approvals too.',
										'editorialorbit'
									),
									who
							  )
							: __(
									'Every step after it starts again, approvals too.',
									'editorialorbit'
							  )
					}
				>
					<Select
						value={ target }
						onChange={ setTarget }
						options={ options }
						placeholder={ __(
							'Which step needs changes?',
							'editorialorbit'
						) }
					/>
				</FormField>
			) }
			<CommentField
				label={ __( 'What needs to change?', 'editorialorbit' ) }
				required
				value={ comment }
				onChange={ setComment }
			/>
		</Dialog>
	);
}

/**
 * Skip step (EO-WF-012): confirms, with the reason the step may require.
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Close.
 * @param {Object}   props.run          The task's run.
 * @param {Function} props.onSkip       `( comment ) => Promise`.
 */
export function SkipStepDialog( { open, onOpenChange, run, onSkip } ) {
	const step = currentRunStep( run );
	const required = Boolean( step?.require_skip_comment );
	const [ comment, setComment ] = useState( '' );

	useEffect( () => {
		if ( open ) {
			setComment( '' );
		}
	}, [ open ] );

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			size="sm"
			title={
				step?.name
					? sprintf(
							/* translators: %s: step name. */
							__( 'Skip “%s”?', 'editorialorbit' ),
							step.name
					  )
					: __( 'Skip this step?', 'editorialorbit' )
			}
			description={
				step?.is_approval
					? __(
							'A skipped approval doesn’t count as approved. Another approval step has to pass before this can be published.',
							'editorialorbit'
					  )
					: __(
							'The next step starts now and the task’s author is told.',
							'editorialorbit'
					  )
			}
			primaryAction={ {
				label: __( 'Skip step', 'editorialorbit' ),
				disabledReason:
					required && ! comment.trim()
						? __(
								'Say why you’re skipping this step.',
								'editorialorbit'
						  )
						: undefined,
				onAction: () => onSkip( comment.trim() ),
			} }
		>
			<CommentField
				label={ __( 'Why skip it?', 'editorialorbit' ) }
				required={ required }
				help={
					required
						? __( 'This step needs a reason.', 'editorialorbit' )
						: undefined
				}
				value={ comment }
				onChange={ setComment }
			/>
		</Dialog>
	);
}
