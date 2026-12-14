/**
 * The brief form (SCR-BRF-01, EO-BRF-001): a modal with one field per template section in
 * the template's order (EO-BRF-003), the reference links (URL and label) where the template
 * puts them, and **Save brief**, which sends
 * `PUT /tasks/{id}/brief` (`201` on create, `200` on update).
 *
 * Problems are checked before sending and again by the server: each shows under its field
 * and in an error summary whose links move focus to the field (TC-BRF-001e).
 *
 * Seams: the template is a prop, so brief templates (M1-T48) can add a template choice
 * above the fields; **Draft with AI** (EO-AI-003) goes in `footerStart` when the AI bundle has
 * set `window.editorialOrbit.brief.DraftWithAi` (`{ taskId, values, onFill }`). It fills only
 * empty sections; each keeps an "AI suggestion" badge until someone edits it, and on save the
 * ones left as written are logged as accepted (`POST /ai/decisions`, feature `brief`).
 */
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Dialog,
	FormField,
	IconButton,
	IconClose,
	Input,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import {
	LINKS,
	MAX_LINKS,
	OBJECTIVE,
	WORD_COUNT,
	emptyLink,
	errorSummary,
	fieldId,
	formValues,
	serverErrors,
	toPayload,
	validate,
} from './model';

/** Sections that take one line of text. */
const SHORT = [ 'primary_keyword', 'secondary_keywords', 'content_type' ];

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open state change.
 * @param {number}   props.taskId       Task.
 * @param {Object}   props.template     Template (`{key, name, sections[]}`).
 * @param {Object}   [props.brief]      The brief being edited; none to add one.
 * @param {Object}   props.calls        briefCalls().
 * @param {Function} props.onSaved      Called with the saved brief.
 * @return {Element} The dialog.
 */
export function BriefEditor( {
	open,
	onOpenChange,
	taskId,
	template,
	brief,
	calls,
	onSaved,
} ) {
	const toast = useToast();
	const start = useMemo(
		() => formValues( template, brief ),
		[ template, brief ]
	);
	const [ values, setValues ] = useState( start );
	const [ errors, setErrors ] = useState( {} );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ aiFilled, setAiFilled ] = useState( {} );
	const DraftWithAi = window.editorialOrbit?.brief?.DraftWithAi;
	const fillFromAi = ( sections ) => {
		const filled = {};
		setValues( ( current ) => {
			const next = { ...current.sections };
			Object.entries( sections || {} ).forEach( ( [ key, text ] ) => {
				if ( ! String( next[ key ] ?? '' ).trim() && text ) {
					next[ key ] = text;
					filled[ key ] = text;
				}
			} );
			return { ...current, sections: next };
		} );
		setAiFilled( ( current ) => ( { ...current, ...filled } ) );
	};
	const isAi = ( key ) =>
		Boolean( aiFilled[ key ] ) &&
		aiFilled[ key ] === values.sections[ key ];

	const setSection = ( key, value ) => {
		setValues( ( current ) => ( {
			...current,
			sections: { ...current.sections, [ key ]: value },
		} ) );
	};

	const setLink = ( index, part, value ) => {
		setValues( ( current ) => ( {
			...current,
			links: current.links.map( ( link, at ) =>
				at === index ? { ...link, [ part ]: value } : link
			),
		} ) );
	};

	const addLink = () => {
		setValues( ( current ) => ( {
			...current,
			links: [ ...current.links, emptyLink() ],
		} ) );
	};

	const removeLink = ( index ) => {
		setValues( ( current ) => {
			const links = current.links.filter( ( _, at ) => at !== index );
			return {
				...current,
				links: links.length ? links : [ emptyLink() ],
			};
		} );
		setErrors( {} );
	};

	const save = async () => {
		const found = validate( values );
		setAttempt( ( n ) => n + 1 );
		if ( Object.keys( found ).length ) {
			setErrors( found );
			// No banner: the summary and the fields say what to fix.
			throw null; // eslint-disable-line no-throw-literal
		}
		setErrors( {} );
		try {
			const saved = await calls.save( taskId, toPayload( values ) );
			toast.show( {
				variant: 'success',
				message: __( 'Brief saved', 'editorialorbit' ),
			} );
			Object.keys( aiFilled )
				.filter( isAi )
				.forEach( ( key ) =>
					calls.decide?.( taskId, key, values.sections[ key ] )
				);
			onSaved( saved );
		} catch ( caught ) {
			const fields = serverErrors( caught, values );
			if ( Object.keys( fields ).length ) {
				setErrors( fields );
				throw null; // eslint-disable-line no-throw-literal
			}
			throw new Error(
				errorMessage(
					caught,
					__(
						'The brief couldn’t be saved. Try again.',
						'editorialorbit'
					)
				)
			);
		}
	};

	const summary = errorSummary( errors, template );
	const linkCount = values.links.length;

	// Where the template puts them (EO-BRF-003); not shown when it hides them.
	const linksField = (
		<fieldset
			className="eo-brief-editor__links"
			aria-describedby={ errors.links ? fieldId( 'links' ) : undefined }
		>
			<legend className="eo-brief-editor__legend">
				{ __( 'Reference links', 'editorialorbit' ) }
			</legend>
			{ errors.links && (
				<p id={ fieldId( 'links' ) } className="eo-brief-editor__error">
					{ errors.links }
				</p>
			) }
			{ values.links.map( ( link, index ) => (
				<div
					// Rows have no ID of their own; the index is their identity.
					// eslint-disable-next-line react/no-array-index-key
					key={ index }
					className="eo-brief-editor__link"
				>
					<FormField
						id={ fieldId( `links.${ index }.url` ) }
						label={ sprintf(
							/* translators: %d: link number. */
							__( 'Link %d URL', 'editorialorbit' ),
							index + 1
						) }
						error={ errors[ `links.${ index }.url` ] }
					>
						<Input
							type="url"
							value={ link.url }
							placeholder="https://"
							onChange={ ( next ) =>
								setLink( index, 'url', next )
							}
						/>
					</FormField>
					<FormField
						id={ fieldId( `links.${ index }.label` ) }
						label={ sprintf(
							/* translators: %d: link number. */
							__( 'Link %d label', 'editorialorbit' ),
							index + 1
						) }
						error={ errors[ `links.${ index }.label` ] }
					>
						<Input
							value={ link.label }
							onChange={ ( next ) =>
								setLink( index, 'label', next )
							}
						/>
					</FormField>
					<IconButton
						className="eo-brief-editor__remove"
						icon={ IconClose }
						label={ sprintf(
							/* translators: %d: link number. */
							__( 'Remove link %d', 'editorialorbit' ),
							index + 1
						) }
						onClick={ () => removeLink( index ) }
					/>
				</div>
			) ) }
			{ linkCount < MAX_LINKS && (
				<Button variant="tertiary" size="sm" onClick={ addLink }>
					{ __( 'Add link', 'editorialorbit' ) }
				</Button>
			) }
		</fieldset>
	);

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			size="lg"
			className="eo-brief-editor"
			title={
				brief
					? __( 'Edit brief', 'editorialorbit' )
					: __( 'Add brief', 'editorialorbit' )
			}
			description={
				template?.name
					? sprintf(
							/* translators: %s: brief template name. */
							__( 'Template: %s', 'editorialorbit' ),
							template.name
					  )
					: undefined
			}
			primaryAction={ {
				label: __( 'Save brief', 'editorialorbit' ),
				onAction: save,
			} }
			footerStart={
				DraftWithAi ? (
					<DraftWithAi
						taskId={ taskId }
						values={ values }
						onFill={ fillFromAi }
					/>
				) : undefined
			}
		>
			<div className="eo-brief-editor__body">
				{ summary.length > 0 && (
					<FormField.ErrorSummary
						key={ attempt }
						errors={ summary }
					/>
				) }
				{ ( template?.sections || [] ).map( ( section ) => {
					if ( section.key === LINKS ) {
						return <div key={ LINKS }>{ linksField }</div>;
					}
					const field = `sections.${ section.key }`;
					const value = values.sections[ section.key ] ?? '';
					const common = {
						value,
						onChange: ( next ) => setSection( section.key, next ),
					};
					let control;
					if ( section.key === WORD_COUNT ) {
						control = (
							<Input
								{ ...common }
								type="number"
								min={ 0 }
								step={ 1 }
								inputMode="numeric"
								width="auto"
							/>
						);
					} else if ( SHORT.includes( section.key ) ) {
						control = <Input { ...common } width="full" />;
					} else {
						control = (
							<Textarea
								{ ...common }
								rows={ section.key === OBJECTIVE ? 3 : 2 }
								maxRows={ 12 }
							/>
						);
					}
					return (
						<FormField
							key={ section.key }
							id={ fieldId( field ) }
							label={
								isAi( section.key ) ? (
									<>
										{ section.label }{ ' ' }
										<Badge tone="accent" size="sm">
											{ __(
												'AI suggestion',
												'editorialorbit'
											) }
										</Badge>
									</>
								) : (
									section.label
								)
							}
							help={
								[
									section.help,
									section.required &&
									section.key !== OBJECTIVE
										? __(
												'Needed before writing starts.',
												'editorialorbit'
										  )
										: '',
								]
									.filter( Boolean )
									.join( ' ' ) || undefined
							}
							required={
								section.key === OBJECTIVE ||
								Boolean( section.required )
							}
							error={ errors[ field ] }
						>
							{ control }
						</FormField>
					);
				} ) }
			</div>
		</Dialog>
	);
}

export default BriefEditor;
