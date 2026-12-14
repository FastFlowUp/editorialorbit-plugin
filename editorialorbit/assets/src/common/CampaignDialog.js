/**
 * New campaign / Edit campaign (SCR-PLAN-07 "Add/edit modal", EO-PLAN-011, EO-PLAN-012):
 * Title (required, up to 200 characters), Inside (parent campaign, new campaigns only: moves
 * use "Move to…", MoveCampaignDialog), Start and End dates (the end can't be before the start;
 * dates outside the parent's warn "Outside the dates of …" but still save, EO-PLAN-021), Owner,
 * Colour, Description and the label types that apply to campaigns. A sub-campaign that
 * inherits (EO-PLAN-024) shows its parent's labels read-only: they change on the parent, or
 * here after "Inherit from parent" is switched off in the Members card.
 *
 *   <CampaignDialog
 *     open={ open } onOpenChange={ setOpen } api={ api }
 *     campaign={ editing }                         // omit for a new campaign
 *     defaults={ { parent_id: 3 } }                // "Add sub-campaign": the parent's dates by default
 *     campaigns={ flatList } people={ people }
 *     onSaved={ ( campaign, created ) => … }
 *   />
 */
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	ColorPicker,
	Combobox,
	Dialog,
	FormField,
	Input,
	Select,
	Textarea,
} from '@editorialorbit/ui';
import { DatePicker } from '@editorialorbit/ui/date';
import { errorMessage } from '../common/api';
import {
	TITLE_MAX,
	formRequest,
	formValues,
	outsideParent,
	outsideText,
	parentOptions,
	serverErrors,
	validateForm,
} from './campaigns';

/**
 * Label types that apply to campaigns, from `window.editorialOrbitCampaigns` (CampaignScreens.php).
 *
 * @return {Array<{slug: string, name: string, single: boolean, terms: Array}>} Types.
 */
export function campaignLabelTypes() {
	const types = window.editorialOrbitCampaigns?.labelTypes;
	return Array.isArray( types ) ? types : [];
}

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open state change.
 * @param {Function} props.api          REST client.
 * @param {Object}   [props.campaign]   The campaign to edit.
 * @param {Object}   [props.defaults]   Starting values of a new one (`parent_id`).
 * @param {Array}    [props.campaigns]  Every campaign, flat (for "Inside").
 * @param {Array}    [props.people]     `{id, name}` people for Owner.
 * @param {Function} [props.onSaved]    Called with the saved campaign and whether it is new.
 */
export function CampaignDialog( {
	open,
	onOpenChange,
	api,
	campaign,
	defaults,
	campaigns = [],
	people = [],
	onSaved,
} ) {
	const editing = !! campaign?.id;
	const titleRef = useRef( null );
	const [ values, setValues ] = useState( () => formValues( campaign ) );
	const [ errors, setErrors ] = useState( {} );
	const labelTypes = useMemo( () => campaignLabelTypes(), [] );

	const parentChoices = useMemo(
		() => parentOptions( campaigns, campaign?.id ),
		[ campaigns, campaign ]
	);
	const parent = campaigns.find(
		( item ) => String( item.id ) === values.parent
	);
	// Where inherited labels come from (EO-PLAN-024); null when the labels are its own.
	let labelsFrom = null;
	if ( editing ) {
		labelsFrom =
			campaign.parent_id && campaign.inherit_from_parent
				? campaign.inherited_from || parent || null
				: null;
	} else if ( parent ) {
		labelsFrom = parent;
	}
	const shownLabels =
		! editing && labelsFrom
			? formValues( { labels: parent?.labels } ).labels
			: values.labels;

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		if ( editing ) {
			setValues( formValues( campaign ) );
		} else {
			const from = campaigns.find(
				( item ) => item.id === Number( defaults?.parent_id )
			);
			setValues(
				formValues( {
					parent_id: from?.id,
					start_date: from?.start_date,
					end_date: from?.end_date,
				} )
			);
		}
		setErrors( {} );
		// Reset only when it opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const set = ( key, value ) => {
		setValues( ( current ) => ( { ...current, [ key ]: value } ) );
		setErrors( ( current ) =>
			current[ key ] ? { ...current, [ key ]: '' } : current
		);
	};

	// A new sub-campaign takes its parent's dates until they are changed (EO-PLAN-019).
	const chooseParent = ( value ) => {
		const next = campaigns.find( ( item ) => String( item.id ) === value );
		setValues( ( current ) => ( {
			...current,
			parent: value,
			start_date:
				next && ! current.start_date
					? next.start_date || ''
					: current.start_date,
			end_date:
				next && ! current.end_date
					? next.end_date || ''
					: current.end_date,
		} ) );
	};

	const peopleOptions = useMemo(
		() =>
			people.map( ( person ) => ( {
				value: String( person.id ),
				label: person.name,
				kind: 'person',
				avatarId: person.id,
			} ) ),
		[ people ]
	);

	const save = async () => {
		const found = validateForm( values );
		if ( Object.keys( found ).length ) {
			setErrors( found );
			throw new Error(
				__( 'Fix the fields marked below.', 'editorialorbit' )
			);
		}
		const body = formRequest(
			values,
			editing ? formValues( campaign ) : undefined
		);
		if ( labelsFrom ) {
			delete body.labels;
		}
		if ( editing && ! Object.keys( body ).length ) {
			onSaved?.( campaign, false );
			return;
		}
		try {
			const saved = await api(
				editing ? `/campaigns/${ campaign.id }` : '/campaigns',
				{ method: editing ? 'PATCH' : 'POST', data: body }
			);
			onSaved?.( saved, ! editing );
		} catch ( error ) {
			const fields = serverErrors( error );
			if ( fields ) {
				setErrors( fields );
			}
			throw new Error(
				fields
					? __( 'Fix the fields marked below.', 'editorialorbit' )
					: errorMessage(
							error,
							__(
								'Couldn’t save the campaign. Try again.',
								'editorialorbit'
							)
					  )
			);
		}
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={
				editing
					? __( 'Edit campaign', 'editorialorbit' )
					: __( 'New campaign', 'editorialorbit' )
			}
			size="lg"
			initialFocus={ titleRef }
			className="eo-campaign-dialog"
			primaryAction={ {
				label: editing
					? __( 'Save changes', 'editorialorbit' )
					: __( 'Create campaign', 'editorialorbit' ),
				onAction: save,
			} }
		>
			<div className="eo-campaign-form">
				<FormField
					label={ __( 'Title', 'editorialorbit' ) }
					required
					error={ errors.title }
					counter={ { value: values.title.length, max: TITLE_MAX } }
				>
					<Input
						ref={ titleRef }
						value={ values.title }
						onChange={ ( value ) => set( 'title', value ) }
						width="full"
						maxLength={ TITLE_MAX + 20 }
					/>
				</FormField>
				{ editing ? (
					parent && (
						<p className="eo-campaign-form__inside">
							{ __( 'Inside', 'editorialorbit' ) }{ ' ' }
							<strong>{ parent.title }</strong>
						</p>
					)
				) : (
					<FormField
						label={ __( 'Inside', 'editorialorbit' ) }
						help={ __(
							'Make it a sub-campaign of another campaign.',
							'editorialorbit'
						) }
						error={ errors.parent }
						optional
					>
						<Select
							value={ values.parent }
							onChange={ chooseParent }
							placeholder={ __(
								'Top level (no parent)',
								'editorialorbit'
							) }
							options={ [
								{
									value: '',
									label: __(
										'Top level (no parent)',
										'editorialorbit'
									),
								},
								...parentChoices,
							] }
						/>
					</FormField>
				) }
				<div className="eo-campaign-form__row">
					<FormField
						label={ __( 'Start date', 'editorialorbit' ) }
						error={ errors.start_date }
						optional
					>
						<DatePicker
							mode="date"
							value={ values.start_date || null }
							onChange={ ( value ) =>
								set(
									'start_date',
									typeof value === 'string' ? value : ''
								)
							}
							clearable
						/>
					</FormField>
					<FormField
						label={ __( 'End date', 'editorialorbit' ) }
						error={ errors.end_date }
						optional
					>
						<DatePicker
							mode="date"
							value={ values.end_date || null }
							onChange={ ( value ) =>
								set(
									'end_date',
									typeof value === 'string' ? value : ''
								)
							}
							clearable
						/>
					</FormField>
				</div>
				{ outsideParent(
					values.start_date,
					values.end_date,
					parent
				) && (
					<Banner
						kind="warning"
						className="eo-campaign-form__warning"
					>
						{ outsideText( parent.title ) }.{ ' ' }
						{ __(
							'You can still save: nothing is changed automatically.',
							'editorialorbit'
						) }
					</Banner>
				) }
				<FormField
					label={ __( 'Owner', 'editorialorbit' ) }
					error={ errors.owner }
					optional
				>
					<Combobox
						variant="people"
						value={ values.owner }
						onChange={ ( value ) =>
							set(
								'owner',
								Array.isArray( value )
									? value[ 0 ] || ''
									: value || ''
							)
						}
						options={ peopleOptions }
						placeholder={ __( 'No owner', 'editorialorbit' ) }
					/>
				</FormField>
				<FormField
					label={ __( 'Colour', 'editorialorbit' ) }
					error={ errors.color }
				>
					<ColorPicker
						value={ values.color || undefined }
						onChange={ ( value ) => set( 'color', value ) }
						previewLabel={
							values.title.trim() ||
							__( 'Campaign', 'editorialorbit' )
						}
					/>
				</FormField>
				<FormField
					label={ __( 'Description', 'editorialorbit' ) }
					error={ errors.description }
					optional
				>
					<Textarea
						value={ values.description }
						onChange={ ( value ) => set( 'description', value ) }
						rows={ 3 }
					/>
				</FormField>
				{ labelTypes.map( ( type ) => (
					<FormField
						key={ type.slug }
						label={ type.name }
						error={ errors.labels }
						optional={ ! type.required }
						required={ !! type.required }
						help={
							labelsFrom
								? sprintf(
										/* translators: %s: campaign title. */
										__(
											'From %s. To set its own, switch off “Inherit from parent” under Members.',
											'editorialorbit'
										),
										labelsFrom.title
								  )
								: undefined
						}
					>
						<Combobox
							disabled={ !! labelsFrom }
							multiple={ ! type.single }
							variant={ type.single ? 'single' : 'multiple' }
							value={
								type.single
									? shownLabels[ type.slug ]?.[ 0 ] || ''
									: shownLabels[ type.slug ] || []
							}
							onChange={ ( value ) => {
								let list = [];
								if ( Array.isArray( value ) ) {
									list = value;
								} else if ( value ) {
									list = [ value ];
								}
								set( 'labels', {
									...values.labels,
									[ type.slug ]: list,
								} );
							} }
							options={ ( type.terms || [] ).map( ( term ) => ( {
								value: term.slug,
								label: term.name,
							} ) ) }
						/>
					</FormField>
				) ) }
			</div>
		</Dialog>
	);
}

export default CampaignDialog;
