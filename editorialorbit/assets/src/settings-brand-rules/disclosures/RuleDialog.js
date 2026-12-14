/**
 * The "Add disclosure rule" / "Edit rule" dialog (SCR-SET-18): name, When (a label type, a
 * category or a campaign, up to 5 values), the note (1–1,000 characters, links allowed), How
 * and, for "Add it for me", where it goes.
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Button,
	Combobox,
	Dialog,
	FormField,
	Input,
	RadioGroup,
	SegmentedControl,
	Select,
	Textarea,
} from '@editorialorbit/ui';
import { errorMessage, fieldErrors } from '../../common/api';
import { MAX_TEXT, MAX_VALUES, ruleErrors } from '../../common/disclosures';
import { fieldOf, whenOf } from './when';

/**
 * Core REST list, or [] when it fails.
 *
 * @param {string} path `/wp/v2/…`.
 * @return {Promise<Array>} Items.
 */
async function coreList( path ) {
	try {
		const items = await apiFetch( { path } );
		return Array.isArray( items ) ? items : [];
	} catch ( error ) {
		return [];
	}
}

/**
 * What a rule can match: label types with their terms, categories and campaigns.
 *
 * @param {Function} api REST client.
 * @return {{fields: Array, values: Object, names: Object, ready: boolean}} Choices.
 */
export function useRuleChoices( api ) {
	const [ state, setState ] = useState( {
		types: [],
		terms: {},
		categories: [],
		campaigns: [],
		ready: false,
	} );

	useEffect( () => {
		let live = true;
		( async () => {
			let types = [];
			let campaigns = [];
			try {
				types = await api( '/label-types?object_type=task' );
			} catch ( error ) {
				types = [];
			}
			try {
				campaigns = await api( '/campaigns?status=all&per_page=100' );
			} catch ( error ) {
				campaigns = [];
			}
			const terms = {};
			await Promise.all(
				( Array.isArray( types ) ? types : [] ).map( async ( type ) => {
					terms[ type.slug ] = type.rest_base
						? await coreList(
								`/wp/v2/${ type.rest_base }?per_page=100&_fields=id,name,slug`
						  )
						: [];
				} )
			);
			const categories = await coreList(
				'/wp/v2/categories?per_page=100&_fields=id,name,slug'
			);
			if ( live ) {
				setState( {
					types: Array.isArray( types ) ? types : [],
					terms,
					categories,
					campaigns: Array.isArray( campaigns ) ? campaigns : [],
					ready: true,
				} );
			}
		} )();
		return () => {
			live = false;
		};
	}, [ api ] );

	return useMemo( () => {
		const fields = [
			...state.types.map( ( type ) => ( {
				value: `label:${ type.slug }`,
				label: type.name,
				group: __( 'Labels', 'editorialorbit' ),
			} ) ),
			{ value: 'category', label: __( 'Category', 'editorialorbit' ) },
			{ value: 'campaign', label: __( 'Campaign', 'editorialorbit' ) },
		];
		const values = {};
		const names = { labelTypes: {}, values: {} };
		state.types.forEach( ( type ) => {
			names.labelTypes[ type.slug ] = type.name;
			values[ `label:${ type.slug }` ] = (
				state.terms[ type.slug ] || []
			).map( ( term ) => {
				names.values[ `label:${ type.slug }:${ term.slug }` ] =
					term.name;
				return { value: term.slug, label: term.name };
			} );
		} );
		values.category = state.categories.map( ( term ) => {
			names.values[ `category::${ term.slug }` ] = term.name;
			return { value: term.slug, label: term.name };
		} );
		values.campaign = state.campaigns.map( ( campaign ) => {
			names.values[ `campaign::${ campaign.id }` ] = campaign.title;
			return { value: String( campaign.id ), label: campaign.title };
		} );
		return { fields, values, names, ready: state.ready };
	}, [ state ] );
}

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Object}   props.rule         `{}` to add, a rule to edit, or null.
 * @param {Function} props.api          REST client.
 * @param {Object}   props.choices      useRuleChoices().
 * @param {Function} props.onOpenChange Close.
 * @param {Function} props.onSaved      After a save.
 * @param {Function} props.onDelete     Delete asked (edit only).
 */
export function RuleDialog( {
	open,
	rule,
	api,
	choices,
	onOpenChange,
	onSaved,
	onDelete,
} ) {
	const editing = Boolean( rule?.id );
	const [ draft, setDraft ] = useState( {} );
	const [ errors, setErrors ] = useState( {} );
	const [ failure, setFailure ] = useState( '' );

	useEffect( () => {
		if ( open ) {
			setDraft( {
				name: rule?.name || '',
				field: fieldOf( rule?.when ),
				values: rule?.when?.rules?.[ 0 ]?.value || [],
				text: rule?.text || '',
				mode: rule?.mode || 'check',
				position: rule?.position || 'end',
			} );
			setErrors( {} );
			setFailure( '' );
		}
	}, [ open, rule ] );

	const set = ( key, value ) => {
		setDraft( ( current ) => ( { ...current, [ key ]: value } ) );
		setErrors( ( current ) => ( {
			...current,
			[ key === 'field' || key === 'values' ? 'when' : key ]: undefined,
		} ) );
	};

	const save = async () => {
		const body = {
			name: draft.name,
			when: whenOf( draft.field, draft.values || [] ),
			text: draft.text,
			mode: draft.mode,
			position: draft.position,
		};
		const local = ruleErrors( body );
		if ( Object.keys( local ).length ) {
			setErrors( local );
			return;
		}
		try {
			await api(
				editing
					? `/brand-rules/disclosures/${ rule.id }`
					: '/brand-rules/disclosures',
				{ method: editing ? 'PATCH' : 'POST', data: body }
			);
			onSaved();
		} catch ( error ) {
			const fields = fieldErrors( error );
			if ( fields ) {
				setErrors( fields );
			} else {
				setFailure( errorMessage( error ) );
			}
		}
	};

	const options = choices.values[ draft.field ] || [];

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={
				editing
					? __( 'Edit disclosure rule', 'editorialorbit' )
					: __( 'Add disclosure rule', 'editorialorbit' )
			}
			size="md"
			primaryAction={ {
				label: editing
					? __( 'Save rule', 'editorialorbit' )
					: __( 'Add rule', 'editorialorbit' ),
				onAction: save,
			} }
			footerStart={
				editing ? (
					<Button
						variant="tertiary"
						onClick={ () => onDelete( rule ) }
					>
						{ __( 'Delete rule', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
		>
			<div className="eo-disclosure-dialog">
				{ failure && (
					<p className="eo-disclosure-dialog__error">{ failure }</p>
				) }
				<FormField
					label={ __( 'Name', 'editorialorbit' ) }
					help={ __(
						'People see it in warnings, for example "Sponsored note".',
						'editorialorbit'
					) }
					error={ errors.name }
					required
				>
					<Input
						value={ draft.name || '' }
						maxLength={ 100 }
						onChange={ ( value ) => set( 'name', value ) }
					/>
				</FormField>
				<FormField
					label={ __( 'When a task has', 'editorialorbit' ) }
					help={ __(
						'Any of up to 5 values. A campaign counts its sub-campaigns.',
						'editorialorbit'
					) }
					error={ errors.when }
					required
				>
					<div className="eo-disclosure-dialog__when">
						<Select
							value={ draft.field || '' }
							placeholder={ __( 'Choose…', 'editorialorbit' ) }
							options={ choices.fields }
							loading={ ! choices.ready }
							onChange={ ( value ) => {
								set( 'field', value );
								set( 'values', [] );
							} }
						/>
						<Combobox
							multiple
							value={ draft.values || [] }
							options={ options }
							maxTokens={ MAX_VALUES }
							disabled={ ! draft.field }
							placeholder={ __(
								'Choose values',
								'editorialorbit'
							) }
							onChange={ ( value ) =>
								set(
									'values',
									( Array.isArray( value )
										? value
										: [ value ]
									).slice( 0, MAX_VALUES + 1 )
								)
							}
						/>
					</div>
				</FormField>
				<FormField
					label={ __( 'Note', 'editorialorbit' ) }
					help={ __( 'Links are allowed.', 'editorialorbit' ) }
					error={ errors.text }
					counter={ {
						value: ( draft.text || '' ).length,
						max: MAX_TEXT,
					} }
					required
				>
					<Textarea
						rows={ 3 }
						value={ draft.text || '' }
						onChange={ ( value ) => set( 'text', value ) }
					/>
				</FormField>
				<RadioGroup
					label={ __( 'How', 'editorialorbit' ) }
					value={ draft.mode || 'check' }
					onChange={ ( value ) => set( 'mode', value ) }
					options={ [
						{
							value: 'check',
							label: __(
								'Check it’s in the post',
								'editorialorbit'
							),
							description: __(
								'Warn on submit and approve when the note is missing.',
								'editorialorbit'
							),
						},
						{
							value: 'insert',
							label: __( 'Add it for me', 'editorialorbit' ),
							description: __(
								'Added to the post when it’s published or updated.',
								'editorialorbit'
							),
						},
					] }
				/>
				{ draft.mode === 'insert' && (
					<FormField label={ __( 'Where', 'editorialorbit' ) }>
						<SegmentedControl
							label={ __( 'Where', 'editorialorbit' ) }
							value={ draft.position || 'end' }
							onChange={ ( value ) => set( 'position', value ) }
							options={ [
								{
									value: 'end',
									label: __( 'End', 'editorialorbit' ),
								},
								{
									value: 'start',
									label: __( 'Start', 'editorialorbit' ),
								},
							] }
						/>
					</FormField>
				) }
			</div>
		</Dialog>
	);
}
