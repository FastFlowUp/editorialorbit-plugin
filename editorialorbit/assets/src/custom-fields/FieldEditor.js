/**
 * Add or change a custom field (SCR-SET-11, EO-SET-007). Opens from Settings › Fields &
 * labels; saves with `POST /fields` or `PATCH /fields/{id}`.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Checkbox,
	CheckboxGroup,
	Dialog,
	Fold,
	FormField,
	Input,
	Select,
	Toggle,
} from '@editorialorbit/ui';
import {
	CHOICE_TYPES,
	LIMITED_TYPES,
	UNFILTERABLE_TYPES,
	allowedTypeOptions,
	bodyFrom,
	draftFrom,
	errorText,
	filterScopes,
	keyFromName,
	paramErrors,
	validateDraft,
} from './utils';

/**
 * the boot data (`window.editorialOrbitPro.customFields`).
 *
 * @return {Object} `{acfActive, postTypes, limitMax, choicesMax}`.
 */
export function proBoot() {
	return window.editorialOrbitPro?.customFields || {};
}

/**
 * Choices as removable tags plus an input. FormField passes its id and ARIA props on.
 *
 * @param {Object}   props
 * @param {string[]} props.value    Choices.
 * @param {Function} props.onChange `( list ) => void`.
 */
function ChoicesInput( { value, onChange, ...field } ) {
	const [ draft, setDraft ] = useState( '' );
	const [ problem, setProblem ] = useState( '' );

	const add = () => {
		const text = draft.trim();
		if ( ! text ) {
			return;
		}
		if ( text.length > 200 ) {
			setProblem(
				__( 'Keep each choice to 200 characters.', 'editorialorbit' )
			);
			return;
		}
		setProblem( '' );
		setDraft( '' );
		if ( ! value.includes( text ) ) {
			onChange( [ ...value, text ] );
		}
	};

	return (
		<div className="eo-custom-fields__choices">
			{ value.length > 0 && (
				<ul className="eo-custom-fields__tags">
					{ value.map( ( choice ) => (
						<li key={ choice }>
							<Badge
								variant="tag"
								onRemove={ () =>
									onChange(
										value.filter(
											( other ) => other !== choice
										)
									)
								}
							>
								{ choice }
							</Badge>
						</li>
					) ) }
				</ul>
			) }
			<div className="eo-custom-fields__choices-add">
				<Input
					{ ...field }
					value={ draft }
					onChange={ ( text ) => {
						setDraft( text );
						setProblem( '' );
					} }
					onKeyDown={ ( event ) => {
						if ( event.key === 'Enter' ) {
							// Enter adds the choice; it must not also save the dialog.
							event.preventDefault();
							event.stopPropagation();
							add();
						}
					} }
					invalid={ Boolean( problem ) || field[ 'aria-invalid' ] }
					placeholder={ __( 'For example, EMEA', 'editorialorbit' ) }
				/>
				<Button variant="secondary" onClick={ add }>
					{ __( 'Add', 'editorialorbit' ) }
				</Button>
			</div>
			{ problem && (
				<p className="eo-custom-fields__error" role="alert">
					{ problem }
				</p>
			) }
		</div>
	);
}

/**
 * The dialog's description: what an adopted field does, or how many values it has.
 *
 * @param {Object|null} field    The field being changed.
 * @param {boolean}     adopting Adopting an existing custom field or ACF field.
 * @param {boolean}     fromAcf  It's an ACF field.
 * @return {string|undefined} Description.
 */
function editorDescription( field, adopting, fromAcf ) {
	if ( adopting ) {
		return fromAcf
			? __(
					'Shows this ACF field on tasks. Values are read and saved where ACF keeps them, so ACF keeps working.',
					'editorialorbit'
			  )
			: __(
					'Shows this custom field on tasks. Nothing is copied: values are read and saved on the posts where they already are.',
					'editorialorbit'
			  );
	}
	if ( field?.value_count ) {
		return sprintf(
			/* translators: %d: number of posts, tasks and campaigns with a value. */
			__(
				'Filled in on %d posts, tasks or campaigns.',
				'editorialorbit'
			),
			field.value_count
		);
	}
	return undefined;
}

/**
 * The type's help line.
 *
 * @param {boolean} locked   The type can't change.
 * @param {boolean} fromAcf  It's an ACF field.
 * @param {boolean} adopting Adopting an existing custom field.
 * @return {string|undefined} Help.
 */
function typeHelp( locked, fromAcf, adopting ) {
	if ( fromAcf ) {
		return __(
			'Set by the ACF field. Change it in ACF.',
			'editorialorbit'
		);
	}
	if ( locked ) {
		return __(
			'Posts or tasks already have values, so the type can’t change. A “pick one” list can still become “pick several”.',
			'editorialorbit'
		);
	}
	if ( adopting ) {
		return __(
			'Our best guess from the values on your posts. Check it before you add the field.',
			'editorialorbit'
		);
	}
	return undefined;
}

/**
 * The editor.
 *
 * @param {Object}      props
 * @param {Object|null} props.field   The field, or null to add one.
 * @param {Object|null} props.preset  An existing custom field or ACF field to adopt
 *                                    (AdoptField), when adding.
 * @param {Array}       props.fields  Every custom field.
 * @param {Function}    props.api     Settings REST fetcher.
 * @param {Function}    props.onClose Close.
 * @param {Function}    props.onSaved `( field, created ) => void`.
 */
export default function FieldEditor( {
	field,
	preset = null,
	fields,
	api,
	onClose,
	onSaved,
} ) {
	const boot = proBoot();
	const postTypes = boot.postTypes || [];
	const creating = ! field;
	const [ draft, setDraft ] = useState( () =>
		draftFrom( field, postTypes, creating ? preset : null )
	);
	const adopting = creating && Boolean( preset );
	const fromAcf = draft.source === 'acf';
	const [ keyTouched, setKeyTouched ] = useState( ! creating || adopting );
	const [ errors, setErrors ] = useState( {} );

	const change = ( patch ) => {
		setDraft( ( current ) => ( { ...current, ...patch } ) );
		setErrors( ( current ) => {
			const next = { ...current };
			Object.keys( patch ).forEach( ( key ) => delete next[ key ] );
			if ( 'post_types' in patch || 'campaigns' in patch ) {
				delete next.targets;
			}
			return next;
		} );
	};

	const save = async () => {
		const found = validateDraft( draft, fields, creating );
		if ( Object.keys( found ).length ) {
			setErrors( found );
			throw new Error(
				__( 'Fix the marked fields to continue.', 'editorialorbit' )
			);
		}
		try {
			const saved = creating
				? await api( '/fields', {
						method: 'POST',
						data: bodyFrom( draft, true ),
				  } )
				: await api( `/fields/${ field.id }`, {
						method: 'PATCH',
						data: bodyFrom( draft, false ),
				  } );
			onSaved( saved, creating );
		} catch ( error ) {
			const params = paramErrors( error );
			if ( params ) {
				setErrors( params );
			}
			throw new Error(
				params
					? __(
							'Fix the marked fields to continue.',
							'editorialorbit'
					  )
					: errorText( error )
			);
		}
	};

	const limited = LIMITED_TYPES.includes( draft.type );
	const withChoices = CHOICE_TYPES.includes( draft.type );
	const filterable = ! UNFILTERABLE_TYPES.includes( draft.type );
	const showAcf = ! fromAcf && ( boot.acfActive || draft.use_acf );
	const typeLocked = Boolean( field?.value_count ) || fromAcf;
	const keyEditable = creating && ! adopting;

	const advancedSummary = [
		draft.group_label &&
			sprintf(
				/* translators: %s: group name. */
				__( 'Group: %s', 'editorialorbit' ),
				draft.group_label
			),
		draft.use_acf &&
			! fromAcf &&
			__( 'Uses an ACF field', 'editorialorbit' ),
		draft.include_in_feeds && __( 'In site feeds', 'editorialorbit' ),
	]
		.filter( Boolean )
		.join( ' · ' );

	return (
		<Dialog
			open
			onOpenChange={ ( next ) => ! next && onClose() }
			title={
				creating
					? __( 'Add custom field', 'editorialorbit' )
					: sprintf(
							/* translators: %s: field name, e.g. "Target market". */
							__( 'Change “%s”', 'editorialorbit' ),
							field.label
					  )
			}
			description={ editorDescription( field, adopting, fromAcf ) }
			size="lg"
			primaryAction={ {
				label: creating
					? __( 'Add field', 'editorialorbit' )
					: __( 'Save field', 'editorialorbit' ),
				onAction: save,
			} }
		>
			<div className="eo-custom-fields__form">
				<FormField
					label={ __( 'Name', 'editorialorbit' ) }
					help={ __(
						'What people see on the task, for example Target market.',
						'editorialorbit'
					) }
					error={ errors.label }
					required
				>
					<Input
						value={ draft.label }
						maxLength={ 100 }
						width="full"
						onChange={ ( text ) =>
							change(
								creating && ! keyTouched
									? { label: text, key: keyFromName( text ) }
									: { label: text }
							)
						}
					/>
				</FormField>

				<FormField
					label={ __( 'Key', 'editorialorbit' ) }
					help={
						keyEditable
							? __(
									'Lower-case letters, numbers or underscores. It’s also the custom field’s name on the post, which your theme, exports, feeds and other plugins read. It can’t change later.',
									'editorialorbit'
							  )
							: __(
									'The custom field’s name on the post. Your theme, exports, feeds and other plugins read it. It can’t change.',
									'editorialorbit'
							  )
					}
					error={ errors.key }
					required={ keyEditable }
				>
					<Input
						variant={ keyEditable ? 'mono' : 'readonly' }
						value={ draft.key }
						maxLength={ 64 }
						readOnly={ ! keyEditable }
						onChange={ ( text ) => {
							setKeyTouched( true );
							change( { key: text.trim().toLowerCase() } );
						} }
					/>
				</FormField>

				<FormField
					label={ __( 'Type', 'editorialorbit' ) }
					help={ typeHelp( typeLocked, fromAcf, adopting ) }
					error={ errors.type }
				>
					<Select
						disabled={ fromAcf }
						options={
							fromAcf
								? allowedTypeOptions( null ).filter(
										( option ) =>
											option.value === draft.type
								  )
								: allowedTypeOptions( field )
						}
						value={ draft.type }
						onChange={ ( type ) => change( { type } ) }
					/>
				</FormField>

				<FormField
					label={ __( 'Helper text', 'editorialorbit' ) }
					help={ __(
						'One sentence under the field on the task. Optional.',
						'editorialorbit'
					) }
					error={ errors.helper_text }
					counter={ { value: draft.helper_text.length, max: 255 } }
				>
					<Input
						value={ draft.helper_text }
						maxLength={ 255 }
						width="full"
						onChange={ ( text ) => change( { helper_text: text } ) }
					/>
				</FormField>

				{ limited && (
					<FormField
						label={ __( 'Character limit', 'editorialorbit' ) }
						help={ __(
							'People can’t type past it; a counter shows how many are left. Leave empty for no limit.',
							'editorialorbit'
						) }
						error={ errors.char_limit }
					>
						<Input
							type="number"
							min={ 1 }
							max={ boot.limitMax || 10000 }
							value={ draft.char_limit }
							onChange={ ( text ) =>
								change( { char_limit: text.trim() } )
							}
						/>
					</FormField>
				) }

				{ withChoices && (
					<FormField
						label={ __( 'Choices', 'editorialorbit' ) }
						help={ __(
							'People pick from these. Press Enter to add each one.',
							'editorialorbit'
						) }
						error={ errors.choices }
						required
					>
						<ChoicesInput
							value={ draft.choices }
							onChange={ ( choices ) => change( { choices } ) }
						/>
					</FormField>
				) }

				<CheckboxGroup
					label={ __( 'Use it on', 'editorialorbit' ) }
					value={ [
						...draft.post_types,
						...( draft.campaigns ? [ '__campaigns' ] : [] ),
					] }
					onChange={ ( value ) =>
						change( {
							post_types: value.filter(
								( item ) => item !== '__campaigns'
							),
							campaigns: value.includes( '__campaigns' ),
						} )
					}
				>
					{ postTypes.map( ( type ) => (
						<Checkbox
							key={ type.value }
							value={ type.value }
							label={ sprintf(
								/* translators: %s: post type name, e.g. "Posts". */
								__( 'Tasks for %s', 'editorialorbit' ),
								type.label
							) }
						/>
					) ) }
					<Checkbox
						value="__campaigns"
						label={ __( 'Campaigns', 'editorialorbit' ) }
					/>
				</CheckboxGroup>
				{ errors.targets && (
					<p className="eo-custom-fields__error" role="alert">
						{ errors.targets }
					</p>
				) }

				{ filterable ? (
					<CheckboxGroup
						label={ __( 'Show as a filter in', 'editorialorbit' ) }
						value={ draft.show_in_filters }
						onChange={ ( value ) =>
							change( { show_in_filters: value } )
						}
					>
						{ filterScopes().map( ( scope ) => (
							<Checkbox
								key={ scope.value }
								value={ scope.value }
								label={ scope.label }
							/>
						) ) }
						<p className="eo-custom-fields__note">
							{ __(
								'Plan adds it to the filters and as a column you can show in List.',
								'editorialorbit'
							) }
						</p>
					</CheckboxGroup>
				) : (
					<p className="eo-custom-fields__note">
						{ __(
							'Long text and images can’t be filters or List columns.',
							'editorialorbit'
						) }
					</p>
				) }

				<Toggle
					label={ __( 'Show on tasks', 'editorialorbit' ) }
					description={ __(
						'Turned off, the field is hidden from tasks and filters but keeps its values.',
						'editorialorbit'
					) }
					checked={ draft.is_active }
					onChange={ ( on ) => change( { is_active: on } ) }
				/>

				<Toggle
					label={ __( 'Show by default', 'editorialorbit' ) }
					description={ __(
						'Always show it on a task’s Details tab, even when empty. Turned off, it waits under “Add field” until someone fills it in.',
						'editorialorbit'
					) }
					checked={ draft.show_by_default }
					disabled={ ! draft.is_active }
					onChange={ ( on ) => change( { show_by_default: on } ) }
				/>

				<Fold
					title={ __( 'Advanced', 'editorialorbit' ) }
					summary={
						advancedSummary ||
						__( 'Group, ACF field, site feeds', 'editorialorbit' )
					}
					defaultOpen={ Boolean(
						errors.group_label || errors.acf_field_key
					) }
					headingLevel={ 3 }
				>
					<div className="eo-custom-fields__form">
						<FormField
							label={ __( 'Group', 'editorialorbit' ) }
							help={ __(
								'Fields in the same group sit together on the task. Optional.',
								'editorialorbit'
							) }
							error={ errors.group_label }
						>
							<Input
								value={ draft.group_label }
								maxLength={ 100 }
								width="full"
								onChange={ ( text ) =>
									change( { group_label: text } )
								}
							/>
						</FormField>

						{ showAcf ? (
							<>
								<Toggle
									label={ __(
										'Use an ACF field',
										'editorialorbit'
									) }
									description={ __(
										'The value is read from and saved to this Advanced Custom Fields field on the task’s post.',
										'editorialorbit'
									) }
									checked={ draft.use_acf }
									onChange={ ( on ) =>
										change( { use_acf: on } )
									}
								/>
								{ draft.use_acf && (
									<FormField
										label={ __(
											'ACF field name or key',
											'editorialorbit'
										) }
										error={ errors.acf_field_key }
										required
									>
										<Input
											variant="mono"
											value={ draft.acf_field_key }
											maxLength={ 64 }
											onChange={ ( text ) =>
												change( {
													acf_field_key: text.trim(),
												} )
											}
										/>
									</FormField>
								) }
								{ draft.use_acf && ! boot.acfActive && (
									<Banner kind="warning">
										{ __(
											'Advanced Custom Fields is off. The value stays in the post’s custom field, and ACF shows it again when it’s back on.',
											'editorialorbit'
										) }
									</Banner>
								) }
							</>
						) : null }

						<Checkbox
							label={ __(
								'Include in site feeds',
								'editorialorbit'
							) }
							description={ __(
								'Feeds that include custom fields carry this value.',
								'editorialorbit'
							) }
							checked={ draft.include_in_feeds }
							onChange={ ( on ) =>
								change( { include_in_feeds: on } )
							}
						/>
					</div>
				</Fold>
			</div>
		</Dialog>
	);
}
