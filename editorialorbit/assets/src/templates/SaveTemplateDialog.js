/**
 * Save as template (SCR-PLAN-15, EO-PLAN-029 AC1): from the campaign page ⋯ More or the task
 * page More menu. Name (prefilled with the title), Description, what to include, Dates and
 * Who can use it; `POST /templates` with `from_campaign_id` or `from_task_id`. A taken name
 * shows the server's sentence under the field; other failures stay in the dialog.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Checkbox,
	Dialog,
	FormField,
	Input,
	RadioGroup,
	Select,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage, fieldErrors } from '../common/api';
import {
	DESCRIPTION_MAX,
	NAME_MAX,
	nameError,
	saveRequest,
	saveValues,
} from './templates';

/**
 * @param {Object}   props
 * @param {boolean}  props.open          Open.
 * @param {Function} props.onOpenChange  Open state change.
 * @param {Object}   props.source        `{type, id, title, tasks?, subCampaigns?}`.
 * @param {Function} props.api           REST client.
 * @param {string}   [props.settingsUrl] Settings › Templates, for the toast's View.
 * @param {Function} [props.onSaved]     Called with the new template.
 */
export function SaveTemplateDialog( {
	open,
	onOpenChange,
	source,
	api,
	settingsUrl,
	onSaved,
} ) {
	const toast = useToast();
	const nameRef = useRef( null );
	const [ values, setValues ] = useState( () => saveValues( source ) );
	const [ errors, setErrors ] = useState( {} );
	const campaign = source?.type === 'campaign';

	useEffect( () => {
		if ( open ) {
			setValues( saveValues( source ) );
			setErrors( {} );
		}
		// Reset when it opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const set = ( key, value ) => {
		setValues( ( current ) => ( { ...current, [ key ]: value } ) );
		setErrors( ( current ) =>
			current[ key ] ? { ...current, [ key ]: '' } : current
		);
	};

	const save = async () => {
		const problem = nameError( values.name );
		if ( problem ) {
			setErrors( { name: problem } );
			nameRef.current?.focus();
			throw new Error(
				__( 'Fix the fields marked below.', 'editorialorbit' )
			);
		}
		let template;
		try {
			template = await api( '/templates', {
				method: 'POST',
				data: saveRequest( source, values ),
			} );
		} catch ( error ) {
			const fields = fieldErrors( error );
			if ( fields?.name || fields?.description ) {
				setErrors( fields );
				if ( fields.name ) {
					nameRef.current?.focus();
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
		toast.show( {
			variant: 'success',
			message: __( 'Template saved', 'editorialorbit' ),
			action: settingsUrl
				? {
						label: __( 'View', 'editorialorbit' ),
						onAction: () =>
							window.location.assign(
								`${ settingsUrl }&type=${ template.type }`
							),
				  }
				: undefined,
		} );
		onSaved?.( template );
	};

	const tasks = Number( source?.tasks || 0 );
	const subs = Number( source?.subCampaigns || 0 );

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ sprintf(
				/* translators: %s: campaign or task title. */
				__( 'Save “%s” as a template', 'editorialorbit' ),
				source?.title || ''
			) }
			size="md"
			initialFocus={ nameRef }
			className="eo-template-dialog"
			primaryAction={ {
				label: __( 'Save template', 'editorialorbit' ),
				onAction: save,
			} }
		>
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
				<fieldset className="eo-template-form__group">
					<legend className="eo-template-form__legend">
						{ __( 'Include', 'editorialorbit' ) }
					</legend>
					{ campaign && (
						<Checkbox
							label={ sprintf(
								/* translators: %d: number of tasks. */
								__( 'Tasks (%d)', 'editorialorbit' ),
								tasks
							) }
							description={ __(
								'Titles, steps, labels and checklists. The writing itself isn’t copied.',
								'editorialorbit'
							) }
							checked={ values.tasks }
							onChange={ ( on ) => set( 'tasks', on ) }
						/>
					) }
					{ campaign && subs > 0 && (
						<Checkbox
							label={ sprintf(
								/* translators: %d: number of sub-campaigns. */
								__( 'Sub-campaigns (%d)', 'editorialorbit' ),
								subs
							) }
							description={ __(
								'Keeps the campaigns inside this one, with their tasks.',
								'editorialorbit'
							) }
							checked={ values.sub_campaigns }
							onChange={ ( on ) => set( 'sub_campaigns', on ) }
						/>
					) }
					<Checkbox
						label={ __( 'Brief', 'editorialorbit' ) }
						description={
							campaign
								? __(
										'Every new campaign starts with this brief.',
										'editorialorbit'
								  )
								: __(
										'The new task starts with this brief.',
										'editorialorbit'
								  )
						}
						checked={ values.brief }
						onChange={ ( on ) => set( 'brief', on ) }
					/>
					<Checkbox
						label={
							campaign
								? __(
										'Campaign fields and labels',
										'editorialorbit'
								  )
								: __( 'Fields and labels', 'editorialorbit' )
						}
						description={ __(
							'The values chosen now are filled in again.',
							'editorialorbit'
						) }
						checked={ values.fields }
						onChange={ ( on ) => set( 'fields', on ) }
					/>
					<Checkbox
						label={ __( 'Assignees', 'editorialorbit' ) }
						description={
							values.assignees
								? __(
										'The same people get the same tasks.',
										'editorialorbit'
								  )
								: __(
										'Off: new tasks start unassigned.',
										'editorialorbit'
								  )
						}
						checked={ values.assignees }
						onChange={ ( on ) => set( 'assignees', on ) }
					/>
				</fieldset>
				<RadioGroup
					label={ __( 'Dates', 'editorialorbit' ) }
					value={ values.dates }
					onChange={ ( value ) => set( 'dates', value ) }
					options={ [
						{
							value: 'relative',
							label: campaign
								? __(
										'Relative to the campaign start',
										'editorialorbit'
								  )
								: __(
										'Relative to the start date',
										'editorialorbit'
								  ),
							description: campaign
								? __(
										'Press release on day 2, release notes on day 4.',
										'editorialorbit'
								  )
								: __(
										'Due dates move with the date picked when it’s used.',
										'editorialorbit'
								  ),
						},
						{
							value: 'none',
							label: __( 'No dates', 'editorialorbit' ),
						},
					] }
				/>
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
			</div>
		</Dialog>
	);
}

export default SaveTemplateDialog;
