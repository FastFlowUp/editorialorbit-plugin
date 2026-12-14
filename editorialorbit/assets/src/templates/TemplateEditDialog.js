/**
 * New template and Edit (SCR-PLAN-14 "New template" and the row menu's Edit; EO-PLAN-029 AC3):
 * the name, description, Who can use it and Dates, and what it creates: the campaign's (or
 * task's) title and length, and for campaigns its tasks with their due day, counted from the
 * start date chosen when the template is used. Labels, fields, briefs, steps and
 * sub-campaigns stay as they were saved. `POST /templates` with a `payload`, or
 * `PATCH /templates/{id}`; records made from the template never change.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	FormField,
	IconButton,
	IconClose,
	IconPlus,
	Input,
	RadioGroup,
	Select,
	SkeletonText,
	Textarea,
} from '@editorialorbit/ui';
import { errorMessage, fieldErrors } from '../common/api';
import {
	DESCRIPTION_MAX,
	NAME_MAX,
	TITLE_MAX,
	editErrors,
	editPayload,
	editServerErrors,
	editValues,
} from './templates';

let rowCounter = 0;

/**
 * @param {Object}      props
 * @param {boolean}     props.open         Open.
 * @param {Function}    props.onOpenChange Open state change.
 * @param {Object|null} props.template     Template to edit (list row), or null for a new one.
 * @param {string}      props.type         Type of a new template.
 * @param {Function}    props.api          REST client.
 * @param {Function}    props.onSaved      `( template, isNew ) => void`.
 */
export function TemplateEditDialog( {
	open,
	onOpenChange,
	template,
	type,
	api,
	onSaved,
} ) {
	const nameRef = useRef( null );
	const [ full, setFull ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ values, setValues ] = useState( () => editValues( null, type ) );
	const [ errors, setErrors ] = useState( {} );
	const isNew = ! template;

	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		setErrors( {} );
		setLoadError( '' );
		if ( isNew ) {
			setFull( null );
			setValues( editValues( null, type ) );
			return undefined;
		}
		let live = true;
		setFull( null );
		api( `/templates/${ template.id }` )
			.then( ( data ) => {
				if ( live ) {
					setFull( data );
					setValues( editValues( data ) );
				}
			} )
			.catch( ( error ) => {
				if ( live ) {
					setLoadError(
						errorMessage(
							error,
							__(
								'Couldn’t load the template. Try again.',
								'editorialorbit'
							)
						)
					);
				}
			} );
		return () => {
			live = false;
		};
		// Load when it opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open, template?.id ] );

	const set = ( key, value ) => {
		setValues( ( current ) => ( { ...current, [ key ]: value } ) );
		setErrors( ( current ) =>
			current[ key ] ? { ...current, [ key ]: '' } : current
		);
	};

	const setTask = ( key, field, value ) => {
		setValues( ( current ) => ( {
			...current,
			tasks: current.tasks.map( ( row ) =>
				row.key === key ? { ...row, [ field ]: value } : row
			),
		} ) );
		const errorKey = `task.${ key }.${ field }`;
		setErrors( ( current ) =>
			current[ errorKey ] ? { ...current, [ errorKey ]: '' } : current
		);
	};

	const addTask = () => {
		rowCounter += 1;
		setValues( ( current ) => ( {
			...current,
			tasks: [
				...current.tasks,
				{ key: `n${ rowCounter }`, index: null, title: '', due: '' },
			],
		} ) );
	};

	const removeTask = ( key ) =>
		setValues( ( current ) => ( {
			...current,
			tasks: current.tasks.filter( ( row ) => row.key !== key ),
		} ) );

	const save = async () => {
		const problems = editErrors( values );
		if ( Object.keys( problems ).length ) {
			setErrors( problems );
			throw new Error(
				__( 'Fix the fields marked below.', 'editorialorbit' )
			);
		}
		const payload = editPayload( isNew ? null : full, values );
		const body = {
			name: values.name.trim(),
			description: values.description.trim(),
			visibility: payload.visibility,
			dates: payload.dates,
			payload,
		};
		let saved;
		try {
			saved = isNew
				? await api( '/templates', {
						method: 'POST',
						data: { ...body, type: values.type },
				  } )
				: await api( `/templates/${ template.id }`, {
						method: 'PATCH',
						data: body,
				  } );
		} catch ( error ) {
			const fields = fieldErrors( error );
			if ( fields ) {
				const mapped = editServerErrors( fields, values );
				setErrors( mapped );
				if ( mapped.form ) {
					throw new Error( mapped.form );
				}
				throw new Error(
					__( 'Fix the fields marked below.', 'editorialorbit' )
				);
			}
			throw new Error(
				errorMessage(
					error,
					__(
						'Couldn’t save the template. Try again.',
						'editorialorbit'
					)
				)
			);
		}
		onSaved?.( saved, isNew );
	};

	const campaign = values.type !== 'task';
	const dated = values.dates !== 'none';
	const loading = ! isNew && ! full && ! loadError;

	let title = __( 'Edit template', 'editorialorbit' );
	if ( isNew ) {
		title = campaign
			? __( 'New campaign template', 'editorialorbit' )
			: __( 'New task template', 'editorialorbit' );
	}

	let body;
	if ( loadError ) {
		body = <Banner kind="error">{ loadError }</Banner>;
	} else if ( loading ) {
		body = (
			<SkeletonText
				lines={ 4 }
				label={ __( 'Loading the template', 'editorialorbit' ) }
			/>
		);
	} else {
		body = (
			<div className="eo-template-form">
				<FormField
					label={ __( 'Template name', 'editorialorbit' ) }
					required
					error={ errors.name }
					counter={ { value: values.name.length, max: NAME_MAX } }
				>
					<Input
						ref={ nameRef }
						value={ values.name }
						onChange={ ( value ) => set( 'name', value ) }
						width="full"
						maxLength={ NAME_MAX + 20 }
					/>
				</FormField>
				<FormField
					label={ __( 'Description', 'editorialorbit' ) }
					help={ __(
						'Shown when someone picks a template from + New.',
						'editorialorbit'
					) }
					error={ errors.description }
				>
					<Textarea
						value={ values.description }
						onChange={ ( value ) => set( 'description', value ) }
						rows={ 2 }
						maxLength={ DESCRIPTION_MAX }
					/>
				</FormField>
				<FormField
					label={
						campaign
							? __( 'Campaign title', 'editorialorbit' )
							: __( 'Task title', 'editorialorbit' )
					}
					required
					help={ __(
						'You can use {month}, {year} or {start_date}; they’re filled in when the template is used.',
						'editorialorbit'
					) }
					error={ errors.title }
					counter={ { value: values.title.length, max: TITLE_MAX } }
				>
					<Input
						value={ values.title }
						onChange={ ( value ) => set( 'title', value ) }
						width="full"
						maxLength={ TITLE_MAX + 20 }
					/>
				</FormField>
				<RadioGroup
					label={ __( 'Dates', 'editorialorbit' ) }
					value={ values.dates }
					onChange={ ( value ) => set( 'dates', value ) }
					variant="inline"
					options={ [
						{
							value: 'relative',
							label: __(
								'Relative to the start date',
								'editorialorbit'
							),
						},
						{
							value: 'none',
							label: __( 'No dates', 'editorialorbit' ),
						},
					] }
				/>
				{ dated && campaign && (
					<FormField
						label={ __( 'Length in days', 'editorialorbit' ) }
						help={ __(
							'Leave empty for a campaign without an end date.',
							'editorialorbit'
						) }
						error={ errors.duration }
					>
						<Input
							type="number"
							value={ values.duration }
							onChange={ ( value ) => set( 'duration', value ) }
						/>
					</FormField>
				) }
				{ dated && ! campaign && (
					<FormField
						label={ __(
							'Due, days after the start',
							'editorialorbit'
						) }
						help={ __(
							'Leave empty for no due date.',
							'editorialorbit'
						) }
						error={ errors.due }
					>
						<Input
							type="number"
							value={ values.due }
							onChange={ ( value ) => set( 'due', value ) }
						/>
					</FormField>
				) }
				{ campaign && (
					<fieldset className="eo-template-form__group">
						<legend className="eo-template-form__legend">
							{ sprintf(
								/* translators: %d: number of tasks. */
								__( 'Tasks (%d)', 'editorialorbit' ),
								values.tasks.length
							) }
						</legend>
						<p className="eo-template-form__help">
							{ __(
								'Steps, labels and briefs saved with each task are kept.',
								'editorialorbit'
							) }
						</p>
						{ values.tasks.length > 0 && (
							<ul className="eo-template-form__tasks">
								{ values.tasks.map( ( row, position ) => (
									<li
										key={ row.key }
										className="eo-template-form__task"
									>
										<FormField
											label={ sprintf(
												/* translators: %d: task number. */
												__(
													'Task %d title',
													'editorialorbit'
												),
												position + 1
											) }
											error={
												errors[
													`task.${ row.key }.title`
												]
											}
											className="eo-template-form__task-title"
										>
											<Input
												value={ row.title }
												onChange={ ( value ) =>
													setTask(
														row.key,
														'title',
														value
													)
												}
												width="full"
												maxLength={ TITLE_MAX + 20 }
											/>
										</FormField>
										{ dated && (
											<FormField
												label={ __(
													'Due, days after the start',
													'editorialorbit'
												) }
												error={
													errors[
														`task.${ row.key }.due`
													]
												}
												className="eo-template-form__task-due"
											>
												<Input
													type="number"
													value={ row.due }
													onChange={ ( value ) =>
														setTask(
															row.key,
															'due',
															value
														)
													}
												/>
											</FormField>
										) }
										<IconButton
											icon={ IconClose }
											label={ sprintf(
												/* translators: %s: task title. */
												__(
													'Remove %s',
													'editorialorbit'
												),
												row.title ||
													__(
														'this task',
														'editorialorbit'
													)
											) }
											onClick={ () =>
												removeTask( row.key )
											}
											className="eo-template-form__task-remove"
										/>
									</li>
								) ) }
							</ul>
						) }
						<div>
							<Button
								variant="secondary"
								size="sm"
								icon={ IconPlus }
								onClick={ addTask }
							>
								{ __( 'Add task', 'editorialorbit' ) }
							</Button>
						</div>
						{ values.subCampaigns > 0 && (
							<p className="eo-template-form__help">
								{ sprintf(
									/* translators: %d: number of sub-campaigns. */
									_n(
										'%d sub-campaign and its tasks are kept as saved.',
										'%d sub-campaigns and their tasks are kept as saved.',
										values.subCampaigns,
										'editorialorbit'
									),
									values.subCampaigns
								) }
							</p>
						) }
					</fieldset>
				) }
				<FormField label={ __( 'Who can use it', 'editorialorbit' ) }>
					<Select
						value={ values.visibility }
						onChange={ ( value ) => set( 'visibility', value ) }
						options={ [
							{
								value: 'everyone',
								label: campaign
									? __(
											'Everyone who can create campaigns',
											'editorialorbit'
									  )
									: __(
											'Everyone who can create tasks',
											'editorialorbit'
									  ),
							},
							{
								value: 'me',
								label: __( 'Only me', 'editorialorbit' ),
							},
						] }
					/>
				</FormField>
				{ errors.form && <Banner kind="error">{ errors.form }</Banner> }
			</div>
		);
	}

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ title }
			size="lg"
			initialFocus={ nameRef }
			className="eo-template-dialog"
			primaryAction={
				loading || loadError
					? undefined
					: {
							label: isNew
								? __( 'Create template', 'editorialorbit' )
								: __( 'Save changes', 'editorialorbit' ),
							onAction: save,
					  }
			}
		>
			{ body }
		</Dialog>
	);
}

export default TemplateEditDialog;
