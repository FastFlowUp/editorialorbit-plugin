/**
 * "Edit tasks" (EO-PLAN-041, SCR-PLAN-03 "Bulk edit dialog"): categories, tags and other
 * labels (replace, add or remove), status (Scheduled and Published only for people who can
 * publish, through the approval check), author, campaign (while the campaigns module is on)
 * and custom fields, with a live preview of
 * how many tasks change. More than 50 tasks run in the background with a progress bar; the
 * result and Undo come back in the list's toast as for the quick actions.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Checkbox,
	Combobox,
	Dialog,
	FormField,
	IconButton,
	IconClose,
	Input,
	ProgressBar,
	SegmentedControl,
	Select,
	Textarea,
	Toggle,
} from '@editorialorbit/ui';
import { DatePicker } from '@editorialorbit/ui/date';
import { errorMessage } from '../../../common/api';
import {
	buildChanges,
	campaignOptions,
	emptyBulkState,
	fieldControl,
	previewBulk,
	previewSentence,
} from './bulk';

const PREVIEW_DELAY = 350;

/**
 * One part of the dialog: a checkbox that turns the change on, and its controls.
 *
 * @param {Object}   props
 * @param {string}   props.label    Checkbox label.
 * @param {string}   [props.help]   One line under it.
 * @param {boolean}  props.on       Turned on.
 * @param {Function} props.onToggle `( on ) => void`.
 * @param {*}        props.children Controls.
 */
function Part( { label, help, on, onToggle, children } ) {
	return (
		<section
			className={ `eo-bulk-edit__part${ on ? ' is-on' : '' }` }
			aria-label={ label }
		>
			<Checkbox
				variant="card"
				label={ label }
				description={ help }
				checked={ on }
				onChange={ onToggle }
			/>
			{ on && <div className="eo-bulk-edit__controls">{ children }</div> }
		</section>
	);
}

/**
 * The value control of one custom field.
 *
 * @param {Object}   props
 * @param {Object}   props.field    Field.
 * @param {*}        props.value    Value.
 * @param {Function} props.onChange `( value ) => void`.
 */
function FieldValue( { field, value, onChange } ) {
	const label = __( 'New value', 'editorialorbit' );
	switch ( fieldControl( field ) ) {
		case 'textarea':
			return (
				<FormField label={ label }>
					<Textarea
						value={ value ?? '' }
						onChange={ ( next ) => onChange( next ) }
					/>
				</FormField>
			);
		case 'checkbox':
			return (
				<Toggle
					label={ field.label }
					checked={ value === true }
					onChange={ ( next ) => onChange( next ) }
				/>
			);
		case 'select':
			return (
				<FormField label={ label }>
					<Select
						value={ value ?? '' }
						placeholder={ __( 'Choose a value', 'editorialorbit' ) }
						options={ [
							{
								value: '',
								label: __(
									'Clear the value',
									'editorialorbit'
								),
							},
							...( field.choices || [] ).map( ( choice ) => ( {
								value: choice,
								label: choice,
							} ) ),
						] }
						onChange={ onChange }
					/>
				</FormField>
			);
		case 'multi':
			return (
				<FormField label={ label }>
					<Combobox
						multiple
						value={ Array.isArray( value ) ? value : [] }
						options={ ( field.choices || [] ).map( ( choice ) => ( {
							value: choice,
							label: choice,
						} ) ) }
						placeholder={ __( 'Choose values', 'editorialorbit' ) }
						onChange={ ( next ) =>
							onChange( Array.isArray( next ) ? next : [] )
						}
					/>
				</FormField>
			);
		case 'number':
			return (
				<FormField label={ label }>
					<Input
						variant="number"
						inputMode="decimal"
						value={ value ?? '' }
						onChange={ onChange }
					/>
				</FormField>
			);
		case 'date':
			return (
				<FormField label={ label }>
					<DatePicker
						mode="date"
						value={ value || null }
						clearable
						onChange={ ( next ) =>
							onChange( typeof next === 'string' ? next : '' )
						}
					/>
				</FormField>
			);
		case 'url':
			return (
				<FormField label={ label }>
					<Input
						type="url"
						value={ value ?? '' }
						placeholder="https://"
						onChange={ onChange }
					/>
				</FormField>
			);
		default:
			return (
				<FormField
					label={ label }
					help={ __( 'Leave empty to clear it.', 'editorialorbit' ) }
				>
					<Input value={ value ?? '' } onChange={ onChange } />
				</FormField>
			);
	}
}

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Shown.
 * @param {Function} props.onOpenChange `( open ) => void`.
 * @param {Function} props.api          Client.
 * @param {number[]} props.ids          Selected task IDs.
 * @param {Function} props.onApply      `( changes, {onProgress} ) => Promise` (the list's apply).
 */
export function BulkEditDialog( { open, onOpenChange, api, ids, onApply } ) {
	const [ options, setOptions ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ state, setState ] = useState( emptyBulkState );
	const [ preview, setPreview ] = useState( null );
	const [ progress, setProgress ] = useState( null );
	const [ applyError, setApplyError ] = useState( '' );

	useEffect( () => {
		if ( ! open || options ) {
			return;
		}
		api( '/tasks/bulk/options' )
			.then( ( data ) => setOptions( data ) )
			.catch( ( error ) =>
				setLoadError(
					errorMessage(
						error,
						__( 'Couldn’t load the choices.', 'editorialorbit' )
					)
				)
			);
	}, [ open, options, api ] );

	useEffect( () => {
		if ( ! open ) {
			setState( emptyBulkState() );
			setPreview( null );
			setProgress( null );
			setApplyError( '' );
		}
	}, [ open ] );

	const changes = useMemo(
		() => buildChanges( state, options ),
		[ state, options ]
	);
	const changesKey = JSON.stringify( changes );
	const ready = Object.keys( changes ).length > 0;

	useEffect( () => {
		if ( ! open || ! ready || ! ids.length ) {
			setPreview( null );
			return undefined;
		}
		let live = true;
		const timer = setTimeout( () => {
			previewBulk( api, ids, changes )
				.then( ( data ) => live && setPreview( data ) )
				.catch(
					( error ) =>
						live &&
						setPreview( {
							error: errorMessage(
								error,
								__(
									'Couldn’t check these changes.',
									'editorialorbit'
								)
							),
						} )
				);
		}, PREVIEW_DELAY );
		return () => {
			live = false;
			clearTimeout( timer );
		};
		// `changesKey` stands for `changes`.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open, ready, changesKey, ids, api ] );

	const set = ( part, patch ) =>
		setState( ( current ) => ( {
			...current,
			[ part ]: { ...current[ part ], ...patch },
		} ) );

	const labelTypes = ( options?.label_types || [] ).filter(
		( type ) => ( type.terms || [] ).length
	);
	const labelType =
		labelTypes.find( ( type ) => type.slug === state.labels.type ) ||
		labelTypes[ 0 ];
	const statuses = ( options?.statuses || [] ).filter(
		( status ) => ! status.publish || options?.can_publish
	);
	const chosenStatus = statuses.find(
		( status ) => status.slug === state.status.value
	);
	const fields = options?.fields || [];
	const canCampaign = ( options?.changes || [] ).includes( 'campaign_id' );
	const fieldByKey = Object.fromEntries(
		fields.map( ( field ) => [ field.key, field ] )
	);
	const running = progress !== null;
	const count = ids.length;

	const apply = async () => {
		setApplyError( '' );
		setProgress( { done: 0, total: count } );
		try {
			await onApply( changes, { onProgress: setProgress } );
		} catch ( error ) {
			setProgress( null );
			setApplyError(
				errorMessage(
					error,
					__( 'Couldn’t change the tasks.', 'editorialorbit' )
				)
			);
			return false;
		}
		setProgress( null );
		return undefined;
	};

	let footerText = '';
	if ( running ) {
		footerText = __( 'Changing the tasks…', 'editorialorbit' );
	} else if ( preview && ! preview.error ) {
		footerText = previewSentence( preview );
	}

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! running && onOpenChange( next ) }
			size="lg"
			className="eo-bulk-edit"
			title={ sprintf(
				/* translators: %d: number of tasks. */
				_n( 'Edit %d task', 'Edit %d tasks', count, 'editorialorbit' ),
				count
			) }
			description={ __(
				'Turn on what to change. Each task follows its own rules: tasks that need approval or that you can’t edit stay as they are and are listed afterwards.',
				'editorialorbit'
			) }
			primaryAction={ {
				label: sprintf(
					/* translators: %d: number of tasks. */
					_n(
						'Apply to %d task',
						'Apply to %d tasks',
						count,
						'editorialorbit'
					),
					count
				),
				onAction: apply,
				disabledReason: ready
					? undefined
					: __(
							'Choose something to change first.',
							'editorialorbit'
					  ),
			} }
			footerStart={
				footerText ? (
					<span
						className="eo-bulk-edit__summary"
						role="status"
						aria-live="polite"
					>
						{ footerText }
					</span>
				) : null
			}
		>
			{ loadError && <Banner kind="error">{ loadError }</Banner> }
			{ applyError && <Banner kind="error">{ applyError }</Banner> }
			{ preview?.error && (
				<Banner kind="warning">{ preview.error }</Banner>
			) }
			{ running && (
				<ProgressBar
					className="eo-bulk-edit__progress"
					label={ __( 'Tasks changed', 'editorialorbit' ) }
					value={ progress.done }
					max={ progress.total || count }
					showLabel
				/>
			) }
			{ ! options && ! loadError && (
				<p className="eo-bulk-edit__loading">
					{ __( 'Loading the choices…', 'editorialorbit' ) }
				</p>
			) }
			{ options && (
				<div className="eo-bulk-edit__parts">
					{ labelType && (
						<Part
							label={ __(
								'Categories, tags and labels',
								'editorialorbit'
							) }
							help={ __(
								'Replace them, or add or remove some.',
								'editorialorbit'
							) }
							on={ state.labels.on }
							onToggle={ ( on ) => set( 'labels', { on } ) }
						>
							{ labelTypes.length > 1 && (
								<FormField
									label={ __( 'Which', 'editorialorbit' ) }
								>
									<Select
										value={ labelType.slug }
										options={ labelTypes.map(
											( type ) => ( {
												value: type.slug,
												label: type.name || type.slug,
											} )
										) }
										onChange={ ( value ) =>
											set( 'labels', {
												type: value,
												terms: [],
											} )
										}
									/>
								</FormField>
							) }
							<SegmentedControl
								label={ __( 'How', 'editorialorbit' ) }
								size="sm"
								value={ state.labels.mode }
								onChange={ ( mode ) =>
									set( 'labels', { mode } )
								}
								options={ [
									{
										value: 'set',
										label: __(
											'Replace with',
											'editorialorbit'
										),
									},
									{
										value: 'add',
										label: __( 'Add', 'editorialorbit' ),
									},
									{
										value: 'remove',
										label: __( 'Remove', 'editorialorbit' ),
									},
								] }
							/>
							<FormField
								label={ labelType.name || labelType.slug }
								help={
									state.labels.mode === 'set'
										? __(
												'Leave empty to clear them.',
												'editorialorbit'
										  )
										: undefined
								}
							>
								<Combobox
									multiple
									value={ state.labels.terms }
									options={ ( labelType.terms || [] ).map(
										( term ) => ( {
											value: term.slug,
											label: term.name || term.slug,
										} )
									) }
									placeholder={ __(
										'Choose labels',
										'editorialorbit'
									) }
									onChange={ ( value ) =>
										set( 'labels', {
											type: labelType.slug,
											terms: Array.isArray( value )
												? value
												: [],
										} )
									}
								/>
							</FormField>
						</Part>
					) }
					<Part
						label={ __( 'Status', 'editorialorbit' ) }
						help={ __(
							'Approving stays a decision on each task.',
							'editorialorbit'
						) }
						on={ state.status.on }
						onToggle={ ( on ) => set( 'status', { on } ) }
					>
						<FormField
							label={ __( 'New status', 'editorialorbit' ) }
						>
							<Select
								value={ state.status.value }
								placeholder={ __(
									'Choose a status',
									'editorialorbit'
								) }
								options={ statuses.map( ( status ) => ( {
									value: status.slug,
									label: status.label,
								} ) ) }
								onChange={ ( value ) =>
									set( 'status', { value } )
								}
							/>
						</FormField>
						{ chosenStatus?.publish && (
							<Banner kind="info">
								{ __(
									'Only approved tasks change; the others are listed as needing approval. Publishing can’t be undone.',
									'editorialorbit'
								) }
							</Banner>
						) }
					</Part>
					<Part
						label={ __( 'Author', 'editorialorbit' ) }
						help={ __(
							'The byline of each task’s post.',
							'editorialorbit'
						) }
						on={ state.author.on }
						onToggle={ ( on ) => set( 'author', { on } ) }
					>
						<FormField
							label={ __( 'New author', 'editorialorbit' ) }
						>
							<Combobox
								variant="people"
								value={ state.author.value }
								placeholder={ __(
									'Type a name',
									'editorialorbit'
								) }
								options={ ( options.authors || [] ).map(
									( person ) => ( {
										value: String( person.id ),
										label: person.name,
										avatarId: person.id,
									} )
								) }
								onChange={ ( value ) =>
									set( 'author', {
										value: String( value || '' ),
									} )
								}
							/>
						</FormField>
					</Part>
					{ canCampaign && (
						<Part
							label={ __( 'Campaign', 'editorialorbit' ) }
							help={ __(
								'Each task’s primary campaign. Choose “No campaign” to take the tasks out of theirs.',
								'editorialorbit'
							) }
							on={ state.campaign.on }
							onToggle={ ( on ) => set( 'campaign', { on } ) }
						>
							<FormField
								label={ __( 'New campaign', 'editorialorbit' ) }
							>
								<Combobox
									value={ state.campaign.value }
									placeholder={ __(
										'Type a campaign',
										'editorialorbit'
									) }
									options={ campaignOptions(
										options.campaigns,
										__( 'No campaign', 'editorialorbit' )
									) }
									onChange={ ( value ) =>
										set( 'campaign', {
											value: String( value ?? '' ),
										} )
									}
								/>
							</FormField>
						</Part>
					) }
					{ fields.length > 0 && (
						<Part
							label={ __( 'Custom fields', 'editorialorbit' ) }
							help={ __(
								'Tasks whose post type doesn’t use a field are listed afterwards.',
								'editorialorbit'
							) }
							on={ state.fields.on }
							onToggle={ ( on ) => set( 'fields', { on } ) }
						>
							{ state.fields.rows.map( ( row, index ) => {
								const field = fieldByKey[ row.key ];
								const update = ( patch ) =>
									set( 'fields', {
										rows: state.fields.rows.map(
											( item, at ) =>
												at === index
													? { ...item, ...patch }
													: item
										),
									} );
								return (
									<div
										className="eo-bulk-edit__field"
										// Rows have no ID of their own; the order is stable.
										// eslint-disable-next-line react/no-array-index-key
										key={ index }
									>
										<FormField
											label={ __(
												'Field',
												'editorialorbit'
											) }
										>
											<Select
												value={ row.key }
												placeholder={ __(
													'Choose a field',
													'editorialorbit'
												) }
												options={ fields.map(
													( item ) => ( {
														value: item.key,
														label: item.label,
														disabled:
															state.fields.rows.some(
																( other, at ) =>
																	at !==
																		index &&
																	other.key ===
																		item.key
															),
													} )
												) }
												onChange={ ( key ) =>
													update( { key, value: '' } )
												}
											/>
										</FormField>
										{ field && (
											<FieldValue
												field={ field }
												value={ row.value }
												onChange={ ( value ) =>
													update( { value } )
												}
											/>
										) }
										{ state.fields.rows.length > 1 && (
											<IconButton
												icon={ IconClose }
												size="sm"
												label={ __(
													'Remove this field',
													'editorialorbit'
												) }
												onClick={ () =>
													set( 'fields', {
														rows: state.fields.rows.filter(
															( item, at ) =>
																at !== index
														),
													} )
												}
											/>
										) }
									</div>
								);
							} ) }
							{ state.fields.rows.length < fields.length && (
								<Button
									variant="tertiary"
									size="sm"
									onClick={ () =>
										set( 'fields', {
											rows: [
												...state.fields.rows,
												{ key: '', value: '' },
											],
										} )
									}
								>
									{ __(
										'Add another field',
										'editorialorbit'
									) }
								</Button>
							) }
						</Part>
					) }
				</div>
			) }
			{ preview &&
				! preview.error &&
				( preview.failed || [] ).length > 0 && (
					<details className="eo-bulk-edit__blocked">
						<summary>
							{ sprintf(
								/* translators: %d: tasks that won't change. */
								_n(
									'See the %d task that won’t change',
									'See the %d tasks that won’t change',
									preview.failed.length,
									'editorialorbit'
								),
								preview.failed.length
							) }
						</summary>
						<ul>
							{ preview.failed.slice( 0, 50 ).map( ( entry ) => (
								<li key={ `${ entry.id }-${ entry.code }` }>
									{ sprintf(
										/* translators: 1: task reference, 2: why. */
										__(
											'TSK-%1$d: %2$s',
											'editorialorbit'
										),
										entry.id,
										entry.message
									) }
								</li>
							) ) }
						</ul>
					</details>
				) }
		</Dialog>
	);
}

export default BulkEditDialog;
