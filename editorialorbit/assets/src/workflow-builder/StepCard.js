/**
 * One step card of the vertical builder (SCR-WF-01 "Step card"): a drag handle, the number,
 * name and type, a ⋯ menu, and either the summary (Who, Due, Who approves, Needed at this
 * step, What they can do, Only when) or the step's form. The form has "This whole step ·
 * Only when…" (not on the first step, which always runs) and, on approval steps, the "How it
 * looks on a task" preview (EO-WF-037, M1-T117).
 */
import { forwardRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Checkbox,
	Combobox,
	FormField,
	IconButton,
	IconCheck,
	IconDocument,
	IconMore,
	IconTile,
	Input,
	Menu,
	SegmentedControl,
	Select,
	Textarea,
	Toggle,
} from '@editorialorbit/ui';
import { CSS, useSortable } from '@editorialorbit/ui/dnd';
import AssigneeField from './AssigneeField';
import ReviewersField from './ReviewersField';
import { approvesText } from './reviewers';
import {
	requiredFromValue,
	requiredNames,
	requiredOptions,
	requiredToValue,
} from './required';
import { dueText, escalationText } from './due';
import OnlyWhen from './OnlyWhen';
import TaskPreview from './TaskPreview';
import { problemMessage, ruleSentence } from './rules';
import { DUE_AFTER_START, DUE_BEFORE_PLANNED, initials } from './utils';

/**
 * Six dots: the drag handle's mark.
 */
function GripIcon() {
	return (
		<svg
			width="16"
			height="16"
			viewBox="0 0 16 16"
			aria-hidden="true"
			focusable="false"
		>
			{ [ 4, 8, 12 ].map( ( y ) =>
				[ 6, 10 ].map( ( x ) => (
					<circle
						key={ `${ x }-${ y }` }
						cx={ x }
						cy={ y }
						r="1.25"
						fill="currentColor"
					/>
				) )
			) }
		</svg>
	);
}

/**
 * The read-only summary of a step.
 *
 * @param {Object} props
 * @param {Object} props.step         Step.
 * @param {Object} props.actionLabels Key => label.
 * @param {Object} props.choices      `{labelTypes, fields}` a step can require.
 * @param {Array}  props.ruleChoices  Rule fields (fieldChoices()), null while loading.
 */
function Summary( { step, actionLabels, choices, ruleChoices } ) {
	const stepRule = ruleChoices
		? ruleSentence( step.condition, ruleChoices )
		: '';
	const needed = requiredNames(
		step.required_fields,
		choices?.labelTypes,
		choices?.fields
	);
	const approves = approvesText( step );
	const rows = step.is_approval ? step.reviewers || [] : [];

	return (
		<dl className="eo-wfb__summary">
			<div>
				<dt>{ __( 'Who', 'editorialorbit' ) }</dt>
				<dd>
					{ rows.length > 0 && (
						<ul className="eo-wfb__people">
							{ rows.map( ( row ) => (
								<li key={ row.uid }>
									<span
										className="eo-wfb__initials"
										data-kind={ row.assignee?.type }
										aria-hidden="true"
									>
										{ initials( row.assignee?.name ) }
									</span>
									{ sprintf(
										/* translators: 1: reviewer name, e.g. "Legal", 2: who reviews. */
										__( '%1$s · %2$s', 'editorialorbit' ),
										row.name,
										row.assignee?.name ||
											__( 'Nobody yet', 'editorialorbit' )
									) }
									{ ruleChoices &&
										ruleSentence(
											row.condition,
											ruleChoices
										) && (
											<span className="eo-wfb__note">
												{ ruleSentence(
													row.condition,
													ruleChoices
												) }
											</span>
										) }
								</li>
							) ) }
						</ul>
					) }
					{ ! rows.length && step.assignees.length > 0 && (
						<ul className="eo-wfb__people">
							{ step.assignees.map( ( assignee ) => (
								<li
									key={ `${ assignee.type }:${
										assignee.value ?? ''
									}` }
								>
									<span
										className="eo-wfb__initials"
										data-kind={ assignee.type }
										aria-hidden="true"
									>
										{ initials( assignee.name ) }
									</span>
									{ assignee.name }
								</li>
							) ) }
						</ul>
					) }
					{ ! rows.length && ! step.assignees.length && (
						<span className="eo-wfb__muted">
							{ __( 'Nobody yet', 'editorialorbit' ) }
						</span>
					) }
					{ step.assignee_locked && (
						<span className="eo-wfb__note">
							{ __( 'Locked', 'editorialorbit' ) }
						</span>
					) }
				</dd>
			</div>
			<div>
				<dt>{ __( 'Due', 'editorialorbit' ) }</dt>
				<dd>
					{ dueText( step ) }
					{ escalationText( step ) && (
						<span className="eo-wfb__note">
							{ escalationText( step ) }
						</span>
					) }
				</dd>
			</div>
			<div>
				<dt>{ __( 'Who approves', 'editorialorbit' ) }</dt>
				<dd>{ approves }</dd>
			</div>
			<div>
				<dt>{ __( 'Needed at this step', 'editorialorbit' ) }</dt>
				<dd>
					{ needed.length ? (
						<span className="eo-wfb__tags">
							{ needed.map( ( item ) => (
								<Badge
									key={ item.value }
									variant="tag"
									tone={ item.gone ? 'error' : 'warn' }
									size="sm"
								>
									{ item.gone
										? sprintf(
												/* translators: %s: key of a label type or custom field that was deleted. */
												__(
													'%s (deleted)',
													'editorialorbit'
												),
												item.name
										  )
										: item.name }
								</Badge>
							) ) }
						</span>
					) : (
						__( 'None', 'editorialorbit' )
					) }
				</dd>
			</div>
			{ stepRule && (
				<div className="eo-wfb__summary-wide">
					<dt>{ __( 'Runs', 'editorialorbit' ) }</dt>
					<dd>{ stepRule }</dd>
				</div>
			) }
			<div className="eo-wfb__summary-wide">
				<dt>{ __( 'What they can do', 'editorialorbit' ) }</dt>
				<dd>
					{ step.actions.length ? (
						<span className="eo-wfb__tags">
							{ step.actions.map( ( key ) => (
								<Badge key={ key } variant="tag" size="sm">
									{ actionLabels[ key ] || key }
								</Badge>
							) ) }
						</span>
					) : (
						__( 'Nothing listed', 'editorialorbit' )
					) }
				</dd>
			</div>
		</dl>
	);
}

/**
 * The step's form.
 *
 * @param {Object}   props
 * @param {Object}   props.step              Step.
 * @param {Object}   props.errors            Field => message.
 * @param {Function} props.onChange          `( patch ) => void`.
 * @param {Function} props.onType            `( approval ) => void`.
 * @param {Array}    props.actions           `[{key, label}]`.
 * @param {Array}    props.teams             Teams.
 * @param {Function} props.api               REST fetcher.
 * @param {Object}   props.nameRef           Ref for the name input.
 * @param {number}   props.maxDays           Longest due offset.
 * @param {number}   props.maxEscalationDays Longest escalation delay.
 * @param {Function} props.onRemove          Remove the step.
 * @param {Function} props.onDone            Close the form.
 * @param {boolean}  props.canRemove         Whether it can be removed.
 * @param {Object}   props.choices           `{labelTypes, fields}` a step can require.
 * @param {number}   props.index             0-based position.
 * @param {Array}    props.ruleChoices       Rule fields (fieldChoices()), null while loading.
 * @param {Array}    props.ruleProblems      This workflow's rule-schema problems.
 */
function StepForm( {
	step,
	errors,
	onChange,
	onType,
	actions,
	teams,
	api,
	nameRef,
	maxDays,
	maxEscalationDays = 30,
	onRemove,
	onDone,
	canRemove,
	choices,
	index,
	ruleChoices = null,
	ruleProblems = [],
} ) {
	const requiredChoices = requiredOptions(
		choices?.labelTypes,
		choices?.fields
	);
	// Keep what's stored even when it no longer exists, so it can be removed.
	requiredNames( step.required_fields, choices?.labelTypes, choices?.fields )
		.filter( ( item ) => item.gone )
		.forEach( ( item ) =>
			requiredChoices.push( {
				value: item.value,
				label: sprintf(
					/* translators: %s: key of a label type or custom field that was deleted. */
					__( '%s (deleted)', 'editorialorbit' ),
					item.name
				),
			} )
		);
	const dueValue =
		step.due_offset_days === null ? '' : String( step.due_offset_days );

	return (
		<div className="eo-wfb__form">
			<div className="eo-wfb__form-row">
				<FormField
					label={ __( 'Step name', 'editorialorbit' ) }
					error={ errors.name }
					required
				>
					<Input
						ref={ nameRef }
						value={ step.name }
						onChange={ ( name ) => onChange( { name } ) }
						maxLength={ 100 }
						invalid={ Boolean( errors.name ) }
						width="full"
					/>
				</FormField>
				<FormField
					label={ __( 'Kind of step', 'editorialorbit' ) }
					layout="group"
				>
					<SegmentedControl
						label={ __( 'Kind of step', 'editorialorbit' ) }
						options={ [
							{
								value: 'work',
								label: __( 'Work step', 'editorialorbit' ),
							},
							{
								value: 'approval',
								label: __( 'Approval step', 'editorialorbit' ),
							},
						] }
						value={ step.is_approval ? 'approval' : 'work' }
						onChange={ ( kind ) => onType( kind === 'approval' ) }
					/>
				</FormField>
			</div>

			<FormField
				label={ __( 'Description', 'editorialorbit' ) }
				help={ __(
					'Optional. Shown to whoever does this step.',
					'editorialorbit'
				) }
				error={ errors.description }
			>
				<Textarea
					value={ step.description }
					onChange={ ( description ) => onChange( { description } ) }
					rows={ 2 }
					maxLength={ 1000 }
				/>
			</FormField>

			{ step.is_approval && step.reviewers?.length > 0 ? (
				<FormField
					label={ __( 'Reviewers', 'editorialorbit' ) }
					help={ __(
						'They review at the same time and are all told when the step starts. Authors never approve their own task.',
						'editorialorbit'
					) }
					layout="group"
				>
					<ReviewersField
						step={ step }
						onChange={ onChange }
						teams={ teams }
						api={ api }
						errors={ errors }
						choices={ ruleChoices }
						problems={ ruleProblems }
					/>
				</FormField>
			) : (
				<FormField
					label={
						step.is_approval
							? __( 'Who approves', 'editorialorbit' )
							: __( 'Who', 'editorialorbit' )
					}
					help={
						step.is_approval
							? __(
									'Any one person listed can approve or ask for changes. Authors never approve their own task.',
									'editorialorbit'
							  )
							: __(
									'Each step can go to someone different.',
									'editorialorbit'
							  )
					}
					error={ errors.assignees }
				>
					<AssigneeField
						value={ step.assignees }
						onChange={ ( assignees ) => onChange( { assignees } ) }
						isApproval={ step.is_approval }
						teams={ teams }
						api={ api }
						stepName={ step.name }
						error={ errors.assignees }
					/>
				</FormField>
			) }
			{ step.is_approval && ! step.reviewers?.length && (
				<ReviewersField
					step={ step }
					onChange={ onChange }
					teams={ teams }
					api={ api }
					errors={ errors }
					choices={ ruleChoices }
					problems={ ruleProblems }
				/>
			) }

			<div className="eo-wfb__whole-step">
				<p className="eo-wfb__cap">
					{ __( 'This whole step', 'editorialorbit' ) }
				</p>
				{ index === 0 && ! step.condition ? (
					<p className="eo-wfb__muted">
						{ __(
							'The first step always runs: every task starts here.',
							'editorialorbit'
						) }
					</p>
				) : (
					<OnlyWhen
						rule={ step.condition }
						choices={ ruleChoices }
						subject={
							step.name || __( 'Untitled step', 'editorialorbit' )
						}
						title={ sprintf(
							/* translators: %s: step name. */
							__( '%s runs only when…', 'editorialorbit' ),
							step.name || __( 'Untitled step', 'editorialorbit' )
						) }
						note={ __(
							'Checked when the task reaches this step. If it doesn’t match, the step is skipped and the reason shows in the Steps panel and the Activity log. A step that has started is never dropped.',
							'editorialorbit'
						) }
						empty={ __( 'always runs now', 'editorialorbit' ) }
						warning={ problemMessage(
							ruleProblems,
							step.step_key,
							null
						) }
						error={ errors.condition }
						onChange={ ( condition ) => onChange( { condition } ) }
					/>
				) }
			</div>

			{ step.is_approval && (
				<TaskPreview
					step={ step }
					number={ index + 1 }
					choices={ ruleChoices }
				/>
			) }

			<div className="eo-wfb__form-row">
				<FormField
					label={ __( 'Due', 'editorialorbit' ) }
					help={ __(
						'Leave empty for no due date.',
						'editorialorbit'
					) }
					error={ errors.due_offset_days || errors.due_mode }
				>
					<Input
						type="number"
						min={ 0 }
						max={ maxDays }
						value={ dueValue }
						onChange={ ( text ) =>
							onChange( {
								due_offset_days:
									text.trim() === ''
										? null
										: Math.max(
												0,
												Math.min(
													maxDays,
													parseInt( text, 10 ) || 0
												)
										  ),
							} )
						}
						suffix={ __( 'days', 'editorialorbit' ) }
						invalid={ Boolean( errors.due_offset_days ) }
					/>
				</FormField>
				<FormField label={ __( 'Counted', 'editorialorbit' ) }>
					<Select
						value={ step.due_mode }
						options={ [
							{
								value: DUE_AFTER_START,
								label: __(
									'After the step starts',
									'editorialorbit'
								),
							},
							{
								value: DUE_BEFORE_PLANNED,
								label: __(
									'Before the planned date',
									'editorialorbit'
								),
							},
						] }
						onChange={ ( mode ) => onChange( { due_mode: mode } ) }
						disabled={ step.due_offset_days === null }
					/>
				</FormField>
			</div>

			{ step.due_offset_days !== null && (
				<div className="eo-wfb__form-row">
					<FormField
						label={ __( 'If it’s late, tell', 'editorialorbit' ) }
						help={ __(
							'Optional. They get a notification once when the step is this many days past its due date.',
							'editorialorbit'
						) }
						error={ errors.escalate_to }
					>
						<AssigneeField
							value={ step.escalate_to || [] }
							onChange={ ( list ) =>
								onChange( { escalate_to: list } )
							}
							isApproval={ false }
							escalation
							teams={ teams }
							api={ api }
							stepName={ step.name }
							error={ errors.escalate_to }
						/>
					</FormField>
					<FormField
						label={ __( 'Days late', 'editorialorbit' ) }
						error={ errors.escalation_delay_days }
					>
						<Input
							type="number"
							min={ 0 }
							max={ maxEscalationDays }
							value={ String( step.escalation_delay_days ?? 1 ) }
							onChange={ ( text ) =>
								onChange( {
									escalation_delay_days: Math.max(
										0,
										Math.min(
											maxEscalationDays,
											parseInt( text, 10 ) || 0
										)
									),
								} )
							}
							suffix={ __( 'days', 'editorialorbit' ) }
							invalid={ Boolean( errors.escalation_delay_days ) }
							disabled={ ! step.escalate_to?.length }
						/>
					</FormField>
				</div>
			) }

			<FormField
				label={ __( 'What they can do', 'editorialorbit' ) }
				help={ __(
					'Shown as a to-do list on the task while it’s on this step.',
					'editorialorbit'
				) }
				error={ errors.actions }
				layout="group"
			>
				<div className="eo-wfb__checks">
					{ actions.map( ( action ) => (
						<Checkbox
							key={ action.key }
							label={ action.label }
							checked={ step.actions.includes( action.key ) }
							onChange={ ( on ) =>
								onChange( {
									actions: on
										? [ ...step.actions, action.key ]
										: step.actions.filter(
												( key ) => key !== action.key
										  ),
								} )
							}
						/>
					) ) }
				</div>
			</FormField>

			<FormField
				label={ __( 'Needed at this step', 'editorialorbit' ) }
				help={
					<>
						{ __(
							'The task can’t leave this step until these are filled in.',
							'editorialorbit'
						) }{ ' ' }
						<a href="admin.php?page=eorb-settings&tab=fields">
							{ __( 'Create field…', 'editorialorbit' ) }
						</a>
					</>
				}
				error={ errors.required_fields }
			>
				<Combobox
					multiple
					variant="multiple"
					value={ requiredToValue( step.required_fields ) }
					onChange={ ( value ) =>
						onChange( {
							required_fields: requiredFromValue( value ),
						} )
					}
					options={ requiredChoices }
					placeholder={ __( 'Add field…', 'editorialorbit' ) }
					invalid={ Boolean( errors.required_fields ) }
				/>
			</FormField>

			<div className="eo-wfb__toggles">
				<Toggle
					label={ __(
						'Only people who manage steps can reassign it',
						'editorialorbit'
					) }
					checked={ step.assignee_locked }
					onChange={ ( on ) => onChange( { assignee_locked: on } ) }
				/>
				<Toggle
					label={ __(
						'Ask for a reason when someone skips this step',
						'editorialorbit'
					) }
					description={ __(
						'Skip step then needs a short note saying why. It’s kept in the task’s history.',
						'editorialorbit'
					) }
					checked={ step.require_skip_comment }
					onChange={ ( on ) =>
						onChange( { require_skip_comment: on } )
					}
				/>
			</div>

			<div className="eo-wfb__form-foot">
				<Button
					variant="danger-secondary"
					size="sm"
					onClick={ onRemove }
					disabled={ ! canRemove }
					disabledReason={ __(
						'A set needs at least one step',
						'editorialorbit'
					) }
				>
					{ __( 'Remove step', 'editorialorbit' ) }
				</Button>
				<Button variant="secondary" size="sm" onClick={ onDone }>
					{ __( 'Done', 'editorialorbit' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.step         Step.
 * @param {number}   props.index        0-based position.
 * @param {number}   props.count        Number of steps.
 * @param {boolean}  props.editing      Whether its form is open.
 * @param {boolean}  props.held         Whether it's picked up with the keyboard.
 * @param {Object}   props.errors       Field => message.
 * @param {Object}   props.actionLabels Key => label.
 * @param {Function} props.onToggle     Open or close the form.
 * @param {Function} props.onMove       `( delta ) => void`.
 * @param {Function} props.onDuplicate  Copy the step below it.
 * @param {Function} props.onRemove     Remove it.
 * @param {string}   props.describedBy  Id of the drag instructions.
 * @param {*}        [props.after]      Shown under the card (the "add step" connector).
 *                                      Other props go to the step's form (`choices` also
 *                                      names what the summary lists).
 */
const StepCard = forwardRef( function StepCard(
	{
		step,
		index,
		count,
		editing,
		held,
		errors,
		actionLabels,
		onToggle,
		onMove,
		onDuplicate,
		onRemove,
		describedBy,
		after,
		...formProps
	},
	ref
) {
	const {
		attributes,
		listeners,
		setNodeRef,
		setActivatorNodeRef,
		transform,
		transition,
		isDragging,
	} = useSortable( { id: step.uid } );

	const setRefs = ( node ) => {
		setNodeRef( node );
		if ( typeof ref === 'function' ) {
			ref( node );
		} else if ( ref ) {
			ref.current = node;
		}
	};

	const hasErrors = Object.keys( errors ).length > 0;
	const bodyId = `eo-wfb-step-${ step.uid }`;

	return (
		<li
			ref={ setRefs }
			className="eo-wfb__item"
			style={ {
				transform: CSS.Translate.toString( transform ),
				transition,
			} }
		>
			<div
				className="eo-wfb__step"
				data-kind={ step.is_approval ? 'approval' : 'work' }
				data-editing={ editing || undefined }
				data-dragging={ isDragging || held || undefined }
				data-invalid={ hasErrors || undefined }
			>
				<div className="eo-wfb__step-head">
					<button
						type="button"
						ref={ setActivatorNodeRef }
						className="eo-wfb__grip"
						{ ...attributes }
						{ ...listeners }
						aria-describedby={ describedBy }
						aria-label={ sprintf(
							/* translators: 1: step name, 2: position, 3: number of steps. */
							__(
								'Move %1$s, step %2$d of %3$d',
								'editorialorbit'
							),
							step.name ||
								__( 'Untitled step', 'editorialorbit' ),
							index + 1,
							count
						) }
					>
						<GripIcon />
					</button>
					<span className="eo-wfb__number" aria-hidden="true">
						<IconTile
							icon={ step.is_approval ? IconCheck : IconDocument }
							tint={ step.is_approval ? 'lilac' : 'sky' }
						/>
						<span className="eo-wfb__number-badge">
							{ index + 1 }
						</span>
					</span>
					<h3 className="eo-wfb__step-title">
						<button
							type="button"
							className="eo-wfb__name"
							aria-expanded={ editing }
							aria-controls={ bodyId }
							onClick={ onToggle }
						>
							{ step.name ||
								__( 'Untitled step', 'editorialorbit' ) }
						</button>
					</h3>
					<Badge
						variant="tag"
						tone={ step.is_approval ? 'accent' : 'neutral' }
						size="sm"
					>
						{ step.is_approval
							? __( 'Approval', 'editorialorbit' )
							: __( 'Work', 'editorialorbit' ) }
					</Badge>
					{ hasErrors && ! editing && (
						<Badge variant="result" tone="error" size="sm">
							{ __( 'Needs a fix', 'editorialorbit' ) }
						</Badge>
					) }
					<span className="eo-wfb__spacer" />
					<Menu
						placement="bottom-end"
						trigger={
							<IconButton
								icon={ IconMore }
								size="sm"
								label={ sprintf(
									/* translators: %s: step name. */
									__(
										'More actions for %s',
										'editorialorbit'
									),
									step.name
								) }
							/>
						}
						items={ [
							{
								label: editing
									? __( 'Close', 'editorialorbit' )
									: __( 'Edit', 'editorialorbit' ),
								onSelect: onToggle,
							},
							{
								label: __( 'Duplicate', 'editorialorbit' ),
								onSelect: onDuplicate,
							},
							{
								label: __( 'Move up', 'editorialorbit' ),
								disabled: index === 0,
								onSelect: () => onMove( -1 ),
							},
							{
								label: __( 'Move down', 'editorialorbit' ),
								disabled: index === count - 1,
								onSelect: () => onMove( 1 ),
							},
							'separator',
							{
								label: __( 'Remove', 'editorialorbit' ),
								tone: 'danger',
								disabled: count < 2,
								onSelect: onRemove,
							},
						] }
					/>
				</div>
				<div id={ bodyId } className="eo-wfb__step-body">
					{ step.description && ! editing && (
						<p className="eo-wfb__description">
							{ step.description }
						</p>
					) }
					{ editing ? (
						<StepForm
							step={ step }
							index={ index }
							errors={ errors }
							onRemove={ onRemove }
							onDone={ onToggle }
							canRemove={ count > 1 }
							{ ...formProps }
						/>
					) : (
						<Summary
							step={ step }
							actionLabels={ actionLabels }
							choices={ formProps.choices }
							ruleChoices={ formProps.ruleChoices }
						/>
					) }
				</div>
			</div>
			{ after }
		</li>
	);
} );

export default StepCard;
