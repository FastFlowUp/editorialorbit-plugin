/**
 * Settings › Templates › Brief templates (SCR-BRF-03, EO-BRF-003, M1-T48).
 *
 * The list (Template · Content types · Sections) with "+ New brief template", and a dialog to
 * edit one: its name, the content types that use it, each section's Show and Required with
 * Move up / Move down, and custom sections (label, help, required). Saving sends the whole
 * list with `PUT /brief-templates` and says "Template saved". The built-in Standard brief
 * can be changed but not renamed or deleted; Objective always shows and is required.
 *
 * Only people with `eorb_manage_workflows` can change templates (TC-BRF-003f): others see
 * a note instead. Campaign and Task templates are added to this page later (SCR-PLAN-14).
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	CardHeader,
	Checkbox,
	Dialog,
	EmptyState,
	FormField,
	IconButton,
	IconChevronDown,
	IconChevronUp,
	IconClose,
	Input,
	SkeletonText,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../api';
import { useSettings } from '../context';
import { asObject, eligibleTypes } from './steps-utils';
import {
	STANDARD,
	changeSection,
	hiddenText,
	isLocked,
	listWith,
	moveSection,
	newCustomSection,
	newTemplate,
	sectionsSummary,
	templateErrors,
	typesSummary,
	validateTemplate,
} from './brief-templates-utils';
import './brief-templates.scss';

/**
 * `wp/v2/types` next to our REST root.
 *
 * @param {Object} boot Boot data.
 * @return {string} URL.
 */
function typesUrl( boot ) {
	const root = String( boot.restRoot || '' ).replace( /\/+$/, '' );
	return root.replace( /editorialorbit\/v1$/, 'wp/v2' ) + '/types';
}

/**
 * The template dialog (SCR-BRF-03 "Edit: …").
 *
 * @param {Object}   props
 * @param {Object}   props.draft    Template being edited (`null` closes it).
 * @param {Function} props.setDraft Change it.
 * @param {Array}    props.types    `[{slug, label}]` content types.
 * @param {Object}   props.errors   Field => message.
 * @param {Function} props.onSave   Save; rejects to keep the dialog open.
 * @param {Function} props.onClose  Close.
 * @return {Element} Dialog.
 */
function TemplateDialog( { draft, setDraft, types, errors, onSave, onClose } ) {
	const standard = draft?.key === STANDARD;
	const sections = draft?.sections || [];
	const setSections = ( next ) =>
		setDraft( ( current ) => ( { ...current, sections: next } ) );

	const toggleType = ( slug, on ) =>
		setDraft( ( current ) => ( {
			...current,
			post_types: on
				? [ ...new Set( [ ...( current.post_types || [] ), slug ] ) ]
				: ( current.post_types || [] ).filter(
						( type ) => type !== slug
				  ),
		} ) );

	let title = __( 'New brief template', 'editorialorbit' );
	if ( standard ) {
		title = __( 'Edit: Standard brief', 'editorialorbit' );
	} else if ( draft?.key ) {
		title = sprintf(
			/* translators: %s: template name. */
			__( 'Edit: %s', 'editorialorbit' ),
			draft.name
		);
	}

	return (
		<Dialog
			open={ Boolean( draft ) }
			onOpenChange={ ( open ) => ! open && onClose() }
			size="lg"
			className="eo-brief-templates__dialog"
			title={ title }
			description={ __(
				'Choose which sections a brief asks for, which are needed before writing starts, and their order.',
				'editorialorbit'
			) }
			primaryAction={ {
				label: __( 'Save template', 'editorialorbit' ),
				onAction: onSave,
			} }
		>
			{ draft && (
				<div className="eo-brief-templates__form">
					{ errors.form && (
						<Banner kind="error">{ errors.form }</Banner>
					) }
					{ ! standard && (
						<FormField
							id="eo-brief-template-name"
							label={ __( 'Name', 'editorialorbit' ) }
							required
							error={ errors.name }
						>
							<Input
								value={ draft.name }
								onChange={ ( name ) =>
									setDraft( ( current ) => ( {
										...current,
										name,
									} ) )
								}
								width="full"
							/>
						</FormField>
					) }
					{ ! standard && (
						<fieldset className="eo-brief-templates__types">
							<legend className="eo-brief-templates__legend">
								{ __( 'Content types', 'editorialorbit' ) }
							</legend>
							<p className="eo-brief-templates__help">
								{ __(
									'Briefs on tasks of these types follow this template. Others use the Standard brief.',
									'editorialorbit'
								) }
							</p>
							{ errors.post_types && (
								<p
									className="eo-brief-templates__error"
									role="alert"
								>
									{ errors.post_types }
								</p>
							) }
							<div className="eo-brief-templates__type-list">
								{ types.map( ( type ) => (
									<Checkbox
										key={ type.slug }
										label={ type.label }
										checked={ (
											draft.post_types || []
										).includes( type.slug ) }
										onChange={ ( on ) =>
											toggleType( type.slug, on )
										}
									/>
								) ) }
							</div>
						</fieldset>
					) }
					<div className="eo-brief-templates__sections-wrap">
						<table className="eo-brief-templates__sections">
							<caption className="eo-visually-hidden">
								{ __( 'Sections', 'editorialorbit' ) }
							</caption>
							<thead>
								<tr>
									<th scope="col">
										{ __( 'Section', 'editorialorbit' ) }
									</th>
									<th scope="col">
										{ __( 'Show', 'editorialorbit' ) }
									</th>
									<th scope="col">
										{ __( 'Required', 'editorialorbit' ) }
									</th>
									<th scope="col">
										<span className="eo-visually-hidden">
											{ __( 'Order', 'editorialorbit' ) }
										</span>
									</th>
								</tr>
							</thead>
							<tbody>
								{ sections.map( ( section, index ) => {
									const locked = isLocked( section );
									const name =
										section.label ||
										__( 'New section', 'editorialorbit' );
									return (
										<tr
											key={
												section.key || `new-${ index }`
											}
											data-hidden={
												section.enabled === false ||
												undefined
											}
										>
											<th scope="row">
												{ section.custom ? (
													<div className="eo-brief-templates__custom">
														<FormField
															id={ `eo-brief-template-label-${ index }` }
															label={ __(
																'Label',
																'editorialorbit'
															) }
															required
															error={
																errors[
																	`sections.${ index }.label`
																]
															}
														>
															<Input
																value={
																	section.label
																}
																onChange={ (
																	label
																) =>
																	setSections(
																		changeSection(
																			sections,
																			index,
																			{
																				label,
																			}
																		)
																	)
																}
																width="full"
															/>
														</FormField>
														<FormField
															id={ `eo-brief-template-help-${ index }` }
															label={ __(
																'Help text',
																'editorialorbit'
															) }
															error={
																errors[
																	`sections.${ index }.help`
																]
															}
														>
															<Input
																value={
																	section.help
																}
																onChange={ (
																	help
																) =>
																	setSections(
																		changeSection(
																			sections,
																			index,
																			{
																				help,
																			}
																		)
																	)
																}
																width="full"
															/>
														</FormField>
													</div>
												) : (
													<span className="eo-brief-templates__name">
														{ section.label }
													</span>
												) }
												{ section.custom && (
													<Badge size="sm">
														{ __(
															'Custom',
															'editorialorbit'
														) }
													</Badge>
												) }
											</th>
											<td>
												<Checkbox
													label={
														<span className="eo-visually-hidden">
															{ sprintf(
																/* translators: %s: section name. */
																__(
																	'Show %s',
																	'editorialorbit'
																),
																name
															) }
														</span>
													}
													checked={
														section.enabled !==
														false
													}
													disabled={ locked }
													onChange={ ( on ) =>
														setSections(
															changeSection(
																sections,
																index,
																{ enabled: on }
															)
														)
													}
												/>
											</td>
											<td>
												<Checkbox
													label={
														<span className="eo-visually-hidden">
															{ sprintf(
																/* translators: %s: section name. */
																__(
																	'%s is required',
																	'editorialorbit'
																),
																name
															) }
														</span>
													}
													checked={ Boolean(
														section.required
													) }
													disabled={ locked }
													onChange={ ( on ) =>
														setSections(
															changeSection(
																sections,
																index,
																{ required: on }
															)
														)
													}
												/>
											</td>
											<td className="eo-brief-templates__order">
												<IconButton
													icon={ IconChevronUp }
													size="sm"
													label={ sprintf(
														/* translators: %s: section name. */
														__(
															'Move %s up',
															'editorialorbit'
														),
														name
													) }
													disabled={ index === 0 }
													onClick={ () =>
														setSections(
															moveSection(
																sections,
																index,
																-1
															)
														)
													}
												/>
												<IconButton
													icon={ IconChevronDown }
													size="sm"
													label={ sprintf(
														/* translators: %s: section name. */
														__(
															'Move %s down',
															'editorialorbit'
														),
														name
													) }
													disabled={
														index ===
														sections.length - 1
													}
													onClick={ () =>
														setSections(
															moveSection(
																sections,
																index,
																1
															)
														)
													}
												/>
												{ section.custom && (
													<IconButton
														icon={ IconClose }
														size="sm"
														label={ sprintf(
															/* translators: %s: section name. */
															__(
																'Remove %s',
																'editorialorbit'
															),
															name
														) }
														onClick={ () =>
															setSections(
																sections.filter(
																	( _, at ) =>
																		at !==
																		index
																)
															)
														}
													/>
												) }
											</td>
										</tr>
									);
								} ) }
							</tbody>
						</table>
					</div>
					<div>
						<Button
							variant="secondary"
							size="sm"
							onClick={ () =>
								setSections( [
									...sections,
									newCustomSection(),
								] )
							}
						>
							{ __( 'Add custom section', 'editorialorbit' ) }
						</Button>
					</div>
					<p className="eo-brief-templates__help">
						{ __(
							'Required sections are needed before writing starts. Answers to sections you hide or remove stay on existing briefs, under “Other”.',
							'editorialorbit'
						) }
					</p>
				</div>
			) }
		</Dialog>
	);
}

/**
 * The section.
 *
 * @return {Element} Brief templates.
 */
/**
 * @param {Object}  props
 * @param {boolean} [props.secondaryNew] "New brief template" is secondary (the templates
 *                                       card above holds the page's primary, SCR-PLAN-14).
 */
export default function BriefTemplatesSection( { secondaryNew = false } = {} ) {
	const { api, boot } = useSettings();
	const toast = useToast();
	const confirm = useConfirm();
	const canManage = boot?.can?.manage_workflows !== false;
	const [ list, setList ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ types, setTypes ] = useState( {} );
	const [ draft, setDraft ] = useState( null );
	const [ editIndex, setEditIndex ] = useState( -1 );
	const [ errors, setErrors ] = useState( {} );

	const load = useCallback( async () => {
		setLoadError( '' );
		try {
			const data = await api( '/brief-templates' );
			setList( Array.isArray( data ) ? data : [] );
		} catch ( error ) {
			setLoadError( errorMessage( error ) );
		}
	}, [ api ] );

	useEffect( () => {
		if ( canManage ) {
			load();
		}
	}, [ load, canManage ] );

	useEffect( () => {
		let live = true;
		apiFetch( {
			url: typesUrl( boot ),
			headers: boot.restNonce ? { 'X-WP-Nonce': boot.restNonce } : {},
		} )
			.catch( () => null )
			.then( ( data ) => live && setTypes( asObject( data ) ) );
		return () => {
			live = false;
		};
	}, [ boot ] );

	const typeRows = useMemo( () => eligibleTypes( types ), [ types ] );
	const labels = useMemo(
		() =>
			Object.fromEntries(
				typeRows.map( ( row ) => [ row.slug, row.label ] )
			),
		[ typeRows ]
	);

	const open = ( template, index ) => {
		setErrors( {} );
		setEditIndex( index );
		setDraft( {
			...template,
			sections: ( template.sections || [] ).map( ( section ) => ( {
				...section,
			} ) ),
		} );
	};

	const close = () => {
		setDraft( null );
		setErrors( {} );
	};

	const save = async () => {
		const found = validateTemplate( draft );
		if ( Object.keys( found ).length ) {
			setErrors( found );
			throw new Error(
				__( 'Fix the marked fields to save.', 'editorialorbit' )
			);
		}
		const body = listWith( list, draft, editIndex );
		const sentIndex = editIndex >= 0 ? editIndex : body.length - 1;
		try {
			const saved = await api( '/brief-templates', {
				method: 'PUT',
				data: { templates: body },
			} );
			setList( Array.isArray( saved ) ? saved : list );
			setErrors( {} );
			toast.show( {
				variant: 'success',
				message: __( 'Template saved', 'editorialorbit' ),
			} );
		} catch ( error ) {
			const fields = templateErrors( error, sentIndex );
			setErrors( fields );
			throw new Error(
				fields.form ||
					( Object.keys( fields ).length
						? __(
								'Fix the marked fields to save.',
								'editorialorbit'
						  )
						: errorMessage( error ) )
			);
		}
	};

	const remove = async ( template, index ) => {
		const ok = await confirm( {
			title: sprintf(
				/* translators: %s: template name. */
				__( 'Delete “%s”?', 'editorialorbit' ),
				template.name
			),
			description: __(
				'New briefs use the Standard brief instead. Existing briefs keep their answers.',
				'editorialorbit'
			),
			confirmLabel: __( 'Delete', 'editorialorbit' ),
			tone: 'danger',
		} );
		if ( ! ok ) {
			return;
		}
		try {
			const saved = await api( '/brief-templates', {
				method: 'PUT',
				data: { templates: listWith( list, null, index ) },
			} );
			setList( Array.isArray( saved ) ? saved : list );
			toast.show( {
				variant: 'success',
				message: __( 'Template deleted', 'editorialorbit' ),
			} );
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		}
	};

	if ( ! canManage ) {
		return (
			<EmptyState
				size="inline"
				message={ __(
					'Only people who manage steps can change brief templates.',
					'editorialorbit'
				) }
			/>
		);
	}

	let body;
	if ( loadError ) {
		body = (
			<div className="eo-brief-templates__pad">
				<Banner
					kind="error"
					actions={
						<Button variant="secondary" onClick={ load }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ loadError }
				</Banner>
			</div>
		);
	} else if ( list === null ) {
		body = (
			<div className="eo-brief-templates__pad">
				<SkeletonText
					lines={ 3 }
					label={ __( 'Loading brief templates', 'editorialorbit' ) }
				/>
			</div>
		);
	} else {
		body = (
			<div className="eo-brief-templates__table-wrap">
				<table className="eo-brief-templates__table">
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Template', 'editorialorbit' ) }
							</th>
							<th scope="col">
								{ __( 'Content types', 'editorialorbit' ) }
							</th>
							<th scope="col">
								{ __( 'Sections', 'editorialorbit' ) }
							</th>
							<th scope="col">
								<span className="eo-visually-hidden">
									{ __( 'Actions', 'editorialorbit' ) }
								</span>
							</th>
						</tr>
					</thead>
					<tbody>
						{ list
							.filter(
								( template ) => template.target !== 'campaign'
							)
							.map( ( template ) => {
								const index = list.indexOf( template );
								const standard = template.key === STANDARD;
								const name = standard
									? __( 'Standard brief', 'editorialorbit' )
									: template.name;
								return (
									<tr key={ template.key }>
										<th scope="row">
											<span className="eo-brief-templates__name">
												{ name }
											</span>
											{ standard && (
												<span className="eo-brief-templates__muted">
													{ ' ' }
													{ __(
														'(built-in)',
														'editorialorbit'
													) }
												</span>
											) }
										</th>
										<td>
											{ typesSummary( template, labels ) }
										</td>
										<td>
											{ sectionsSummary( template ) }
											{ hiddenText( template ) && (
												<span className="eo-brief-templates__muted">
													{ ' · ' }
													{ hiddenText( template ) }
												</span>
											) }
										</td>
										<td className="eo-brief-templates__actions">
											<div className="eo-brief-templates__row-actions">
												<Button
													variant="secondary"
													size="sm"
													onClick={ () =>
														open( template, index )
													}
												>
													{ __(
														'Edit',
														'editorialorbit'
													) }
													<span className="eo-visually-hidden">
														{ ' ' }
														{ name }
													</span>
												</Button>
												{ ! standard && (
													<Button
														variant="tertiary"
														size="sm"
														onClick={ () =>
															remove(
																template,
																index
															)
														}
													>
														{ __(
															'Delete',
															'editorialorbit'
														) }
														<span className="eo-visually-hidden">
															{ ' ' }
															{ name }
														</span>
													</Button>
												) }
											</div>
										</td>
									</tr>
								);
							} ) }
					</tbody>
				</table>
			</div>
		);
	}

	return (
		<div className="eo-brief-templates">
			<Card
				as="section"
				padding="none"
				aria-labelledby="eo-brief-templates-title"
				className="eo-brief-templates__card"
			>
				<CardHeader
					title={ __( 'Brief templates', 'editorialorbit' ) }
					titleId="eo-brief-templates-title"
					description={ __(
						'Each content type’s brief asks for the right things. Types without a template use the Standard brief.',
						'editorialorbit'
					) }
					headingLevel={ 2 }
					actions={
						<Button
							variant={ secondaryNew ? 'secondary' : 'primary' }
							disabled={ list === null }
							onClick={ () => {
								const standard = ( list || [] ).find(
									( template ) => template.key === STANDARD
								);
								open( newTemplate( standard ), -1 );
							} }
						>
							{ __( 'New brief template', 'editorialorbit' ) }
						</Button>
					}
				/>
				{ body }
			</Card>
			<TemplateDialog
				draft={ draft }
				setDraft={ setDraft }
				types={ typeRows }
				errors={ errors }
				onSave={ save }
				onClose={ close }
			/>
		</div>
	);
}
