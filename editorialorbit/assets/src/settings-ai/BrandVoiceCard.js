/**
 * The brand voice card of Settings › AI (EO-AI-010, EO-AI-013, EO-AI-014; SCR-SET-06 R54
 * additions): tone words (up to five), how we write (5,000 characters), audience, preferred
 * words, **Learn from posts** with an Accept per part, and the "Check brand voice when a task
 * is submitted" switch (saved with the page). The profile saves with its own button
 * (`PUT /ai/brand-voice`).
 */
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	Checkbox,
	Dialog,
	FormField,
	IconArrowRight,
	IconCheck,
	IconClose,
	Input,
	SkeletonText,
	Textarea,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage, fieldErrors } from '../common/api';
import { applyLearned, toggleTone, toneLabel, voiceSummary } from './model';

const MAX_GUIDELINES = 5000;

/**
 * @param {Object}   props
 * @param {Function} props.api             REST client.
 * @param {string[]} props.tones           The fixed tone words.
 * @param {boolean}  props.checkOnSubmit   The switch's value.
 * @param {Function} props.onCheckOnSubmit Set the switch.
 */
export function BrandVoiceCard( {
	api,
	tones,
	checkOnSubmit,
	onCheckOnSubmit,
} ) {
	const toast = useToast();
	const [ saved, setSaved ] = useState( null );
	const [ draft, setDraft ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ loadError, setLoadError ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const [ editing, setEditing ] = useState( false );
	const [ learning, setLearning ] = useState( false );

	const load = useCallback( async () => {
		setLoadError( '' );
		try {
			const voice = await api( '/ai/brand-voice' );
			setSaved( voice );
			setDraft( toDraft( voice ) );
		} catch ( failure ) {
			setLoadError( errorMessage( failure ) );
		}
	}, [ api ] );
	useEffect( () => {
		load();
	}, [ load ] );

	const save = async () => {
		setSaving( true );
		setErrors( {} );
		try {
			const voice = await api( '/ai/brand-voice', {
				method: 'PUT',
				data: {
					tone: draft.tone,
					tone_notes: draft.tone_notes,
					audience: draft.audience,
					guidelines: draft.guidelines,
					learned_from: draft.learned_from,
					preferred_terms: draft.preferred_terms.filter(
						( pair ) => pair.term.trim() && pair.replacement.trim()
					),
				},
			} );
			setSaved( voice );
			setDraft( toDraft( voice ) );
			setEditing( false );
			toast.show( {
				variant: 'success',
				message: __( 'Brand voice saved', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			setErrors( fieldErrors( failure ) || {} );
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setSaving( false );
		}
	};

	const set = ( key, value ) =>
		setDraft( ( current ) => ( { ...current, [ key ]: value } ) );
	const tooLong = ( draft?.guidelines || '' ).length > MAX_GUIDELINES;

	return (
		<Card
			title={ __( 'Brand voice', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-ai-settings__card eo-ai-voice"
			actions={
				saved &&
				! editing && (
					<>
						<Button
							variant="tertiary"
							size="sm"
							onClick={ () => setLearning( true ) }
						>
							{ __( 'Learn from posts', 'editorialorbit' ) }
						</Button>
						<Button
							variant="secondary"
							size="sm"
							onClick={ () => setEditing( true ) }
						>
							{ __( 'Edit', 'editorialorbit' ) }
						</Button>
					</>
				)
			}
		>
			{ loadError && (
				<Banner
					kind="error"
					actions={
						<Button variant="secondary" size="sm" onClick={ load }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ loadError }
				</Banner>
			) }
			{ ! saved && ! loadError && <SkeletonText lines={ 2 } /> }
			{ saved && ! editing && (
				<div className="eo-ai-voice__summary">
					<p>{ voiceSummary( saved ) }</p>
					{ saved.learned_from?.length > 0 && (
						<p className="eo-ai-voice__learned">
							{ __( 'Learned from', 'editorialorbit' ) }{ ' ' }
							{ saved.learned_from.map( ( post, index ) => (
								<span key={ post.id }>
									{ index > 0 && ', ' }
									<a href={ post.url }>{ post.title }</a>
								</span>
							) ) }
						</p>
					) }
				</div>
			) }
			{ saved && editing && draft && (
				<div className="eo-ai-voice__form">
					<FormField
						label={ __( 'Tone', 'editorialorbit' ) }
						help={ sprintf(
							/* translators: %d: tone words picked. */
							__( 'Pick up to 5. %d picked.', 'editorialorbit' ),
							draft.tone.length
						) }
						error={ errors.tone }
					>
						<div
							className="eo-ai-voice__tones"
							role="group"
							aria-label={ __( 'Tone words', 'editorialorbit' ) }
						>
							{ tones.map( ( tone ) => {
								const on = draft.tone.includes( tone );
								return (
									<Button
										key={ tone }
										size="sm"
										variant={ on ? 'primary' : 'secondary' }
										aria-pressed={ on }
										disabled={
											! on && draft.tone.length >= 5
										}
										disabledReason={ __(
											'Up to 5 tone words',
											'editorialorbit'
										) }
										onClick={ () =>
											set(
												'tone',
												toggleTone( draft.tone, tone )
											)
										}
									>
										{ toneLabel( tone ) }
									</Button>
								);
							} ) }
						</div>
					</FormField>
					<FormField
						label={ __( 'Tone, in your words', 'editorialorbit' ) }
						optional
						error={ errors.brand_voice }
					>
						<Input
							value={ draft.tone_notes }
							maxLength={ 200 }
							onChange={ ( text ) => set( 'tone_notes', text ) }
						/>
					</FormField>
					<FormField
						label={ __( 'Who you write for', 'editorialorbit' ) }
						optional
					>
						<Input
							value={ draft.audience }
							maxLength={ 300 }
							onChange={ ( text ) => set( 'audience', text ) }
						/>
					</FormField>
					<FormField
						label={ __( 'How we write', 'editorialorbit' ) }
						help={ __(
							'Do and don’t guidelines the AI checks against.',
							'editorialorbit'
						) }
						error={
							errors.guidelines ||
							( tooLong
								? __(
										'Use 5,000 characters or fewer.',
										'editorialorbit'
								  )
								: undefined )
						}
						counter={ {
							value: draft.guidelines.length,
							max: MAX_GUIDELINES,
						} }
					>
						<Textarea
							value={ draft.guidelines }
							rows={ 6 }
							maxRows={ 16 }
							invalid={ tooLong }
							onChange={ ( text ) => set( 'guidelines', text ) }
						/>
					</FormField>
					<PreferredTerms
						pairs={ draft.preferred_terms }
						error={ errors.preferred_terms }
						onChange={ ( pairs ) =>
							set( 'preferred_terms', pairs )
						}
					/>
					<div className="eo-ai-voice__actions">
						<Button
							variant="primary"
							onClick={ save }
							loading={ saving }
							disabled={ tooLong }
						>
							{ __( 'Save brand voice', 'editorialorbit' ) }
						</Button>
						<Button
							variant="tertiary"
							onClick={ () => {
								setDraft( toDraft( saved ) );
								setErrors( {} );
								setEditing( false );
							} }
						>
							{ __( 'Cancel', 'editorialorbit' ) }
						</Button>
					</div>
				</div>
			) }
			<Toggle
				variant="trailing"
				label={ __(
					'Check brand voice when a task is submitted',
					'editorialorbit'
				) }
				description={ __(
					'Runs in the background after Submit for review. It warns, it never blocks.',
					'editorialorbit'
				) }
				checked={ checkOnSubmit }
				onChange={ onCheckOnSubmit }
			/>
			{ learning && saved && (
				<LearnDialog
					api={ api }
					onClose={ () => setLearning( false ) }
					onApply={ ( suggestions, accepted, postIds ) => {
						setDraft( ( current ) =>
							applyLearned(
								current,
								suggestions,
								accepted,
								postIds
							)
						);
						setLearning( false );
						setEditing( true );
						toast.show( {
							variant: 'info',
							message: __(
								'Accepted parts are in the form. Save brand voice to keep them.',
								'editorialorbit'
							),
						} );
					} }
				/>
			) }
		</Card>
	);
}

/**
 * The saved profile as an editable draft.
 *
 * @param {Object} voice `GET /ai/brand-voice`.
 * @return {Object} Draft.
 */
function toDraft( voice ) {
	return {
		tone: [ ...( voice?.tone || [] ) ],
		tone_notes: voice?.tone_notes || '',
		audience: voice?.audience || '',
		guidelines: voice?.guidelines || '',
		learned_from: ( voice?.learned_from || [] ).map( ( post ) => post.id ),
		preferred_terms: ( voice?.preferred_terms || [] ).map( ( pair ) => ( {
			term: pair.term,
			replacement: pair.replacement,
		} ) ),
	};
}

/**
 * "Instead of → Write" pairs.
 *
 * @param {Object}   props
 * @param {Array}    props.pairs    Pairs.
 * @param {string}   props.error    Error.
 * @param {Function} props.onChange Setter.
 */
function PreferredTerms( { pairs, error, onChange } ) {
	const update = ( index, key, value ) =>
		onChange(
			pairs.map( ( pair, i ) =>
				i === index ? { ...pair, [ key ]: value } : pair
			)
		);
	return (
		<fieldset className="eo-ai-voice__terms">
			<legend className="eo-ai-voice__legend">
				{ __( 'Preferred words', 'editorialorbit' ) }
			</legend>
			<p className="eo-ai-voice__help">
				{ __(
					'Found without AI; the brand check suggests the word on the right.',
					'editorialorbit'
				) }
			</p>
			{ error && (
				<p className="eo-ai-voice__error" role="alert">
					{ error }
				</p>
			) }
			{ pairs.map( ( pair, index ) => (
				<div className="eo-ai-voice__pair" key={ index }>
					<Input
						aria-label={ __( 'Instead of', 'editorialorbit' ) }
						placeholder={ __( 'Instead of', 'editorialorbit' ) }
						value={ pair.term }
						maxLength={ 191 }
						onChange={ ( text ) => update( index, 'term', text ) }
					/>
					<span
						aria-hidden="true"
						className="eo-ai-voice__arrow eo-icon-sep"
					>
						<IconArrowRight size={ 16 } />
					</span>
					<Input
						aria-label={ __( 'Write', 'editorialorbit' ) }
						placeholder={ __( 'Write', 'editorialorbit' ) }
						value={ pair.replacement }
						maxLength={ 191 }
						onChange={ ( text ) =>
							update( index, 'replacement', text )
						}
					/>
					<Button
						variant="tertiary"
						size="sm"
						onClick={ () =>
							onChange( pairs.filter( ( _p, i ) => i !== index ) )
						}
						aria-label={ sprintf(
							/* translators: %s: the word. */
							__( 'Remove %s', 'editorialorbit' ),
							pair.term || __( 'this pair', 'editorialorbit' )
						) }
					>
						{ __( 'Remove', 'editorialorbit' ) }
					</Button>
				</div>
			) ) }
			<Button
				variant="tertiary"
				size="sm"
				disabled={ pairs.length >= 200 }
				onClick={ () =>
					onChange( [ ...pairs, { term: '', replacement: '' } ] )
				}
			>
				{ __( 'Add a pair', 'editorialorbit' ) }
			</Button>
		</fieldset>
	);
}

/**
 * Learn from posts: pick 3–5, get suggestions, accept per part.
 *
 * @param {Object}   props
 * @param {Function} props.api     REST client.
 * @param {Function} props.onClose Close.
 * @param {Function} props.onApply `( suggestions, accepted[], postIds[] )`.
 */
function LearnDialog( { api, onClose, onApply } ) {
	const [ search, setSearch ] = useState( '' );
	const [ posts, setPosts ] = useState( null );
	const [ picked, setPicked ] = useState( [] );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ result, setResult ] = useState( null );
	const [ accepted, setAccepted ] = useState( [] );

	useEffect( () => {
		let alive = true;
		const timer = setTimeout( () => {
			apiFetch( {
				path: `/wp/v2/posts?status=publish&per_page=20&_fields=id,title,link&search=${ encodeURIComponent(
					search
				) }`,
			} )
				.then( ( rows ) => alive && setPosts( rows ) )
				.catch( () => alive && setPosts( [] ) );
		}, 250 );
		return () => {
			alive = false;
			clearTimeout( timer );
		};
	}, [ search ] );

	const learn = async () => {
		setBusy( true );
		setError( '' );
		try {
			const response = await api( '/ai/brand-voice/learn', {
				method: 'POST',
				data: { post_ids: picked },
			} );
			setResult( response.suggestions );
			setAccepted( [] );
		} catch ( failure ) {
			setError( errorMessage( failure ) );
		} finally {
			setBusy( false );
		}
		// The suggestions show in this dialog: keep it open.
		return false;
	};

	const togglePart = ( part ) =>
		setAccepted( ( current ) =>
			current.includes( part )
				? current.filter( ( item ) => item !== part )
				: [ ...current, part ]
		);

	return (
		<Dialog
			open
			onOpenChange={ ( open ) => ! open && onClose() }
			size="lg"
			title={ __( 'Learn the brand voice from posts', 'editorialorbit' ) }
			description={
				result
					? __(
							'Accept the parts you want. Only accepted parts change your brand voice.',
							'editorialorbit'
					  )
					: __(
							'Pick 3 to 5 published posts you’re proud of, 300 words or more each. Only their titles and text are sent.',
							'editorialorbit'
					  )
			}
			primaryAction={
				result
					? {
							label: sprintf(
								/* translators: %d: parts accepted. */
								_n(
									'Use %d accepted part',
									'Use %d accepted parts',
									accepted.length,
									'editorialorbit'
								),
								accepted.length
							),
							onAction: () => onApply( result, accepted, picked ),
							disabledReason: accepted.length
								? undefined
								: __( 'Accept a part first', 'editorialorbit' ),
					  }
					: {
							label: busy
								? __( 'Reading the posts…', 'editorialorbit' )
								: __(
										'Learn from these posts',
										'editorialorbit'
								  ),
							onAction: learn,
							disabledReason:
								picked.length < 3 || picked.length > 5
									? __(
											'Pick 3 to 5 posts',
											'editorialorbit'
									  )
									: undefined,
					  }
			}
		>
			{ error && <Banner kind="error">{ error }</Banner> }
			{ ! result && (
				<div className="eo-ai-learn">
					<Input
						type="search"
						aria-label={ __( 'Search posts', 'editorialorbit' ) }
						placeholder={ __( 'Search posts', 'editorialorbit' ) }
						value={ search }
						onChange={ setSearch }
					/>
					{ posts === null ? (
						<SkeletonText lines={ 4 } />
					) : (
						<ul className="eo-ai-learn__posts">
							{ posts.map( ( post ) => (
								<li key={ post.id }>
									<Checkbox
										label={
											post.title?.rendered
												? decode( post.title.rendered )
												: `#${ post.id }`
										}
										checked={ picked.includes( post.id ) }
										disabled={
											! picked.includes( post.id ) &&
											picked.length >= 5
										}
										onChange={ ( on ) =>
											setPicked( ( current ) =>
												on
													? [ ...current, post.id ]
													: current.filter(
															( id ) =>
																id !== post.id
													  )
											)
										}
									/>
								</li>
							) ) }
						</ul>
					) }
					<p className="eo-ai-learn__count" aria-live="polite">
						{ sprintf(
							/* translators: %d: posts picked. */
							__( '%d of 3–5 picked', 'editorialorbit' ),
							picked.length
						) }
					</p>
				</div>
			) }
			{ result && (
				<ul className="eo-ai-learn__suggestions">
					<Suggestion
						label={ __( 'Tone', 'editorialorbit' ) }
						value={ result.tone.map( toneLabel ).join( ', ' ) }
						on={ accepted.includes( 'tone' ) }
						onToggle={ () => togglePart( 'tone' ) }
					/>
					<Suggestion
						label={ __( 'Who you write for', 'editorialorbit' ) }
						value={ result.audience }
						on={ accepted.includes( 'audience' ) }
						onToggle={ () => togglePart( 'audience' ) }
					/>
					<Suggestion
						label={ __( 'How we write', 'editorialorbit' ) }
						value={
							result.do.length + result.dont.length > 0 && (
								<GuidelineLines
									dos={ result.do }
									donts={ result.dont }
								/>
							)
						}
						on={ accepted.includes( 'guidelines' ) }
						onToggle={ () => togglePart( 'guidelines' ) }
					/>
					{ result.preferred_terms.map( ( pair, index ) => (
						<Suggestion
							key={ `${ pair.term }-${ index }` }
							label={ __( 'Preferred word', 'editorialorbit' ) }
							value={
								<span className="eo-ai-learn__pair">
									{ pair.term }
									<span
										className="eo-icon-sep"
										aria-hidden="true"
									>
										<IconArrowRight size={ 14 } />
									</span>
									<span className="eo-visually-hidden">
										{ ` ${ __(
											'to',
											'editorialorbit'
										) } ` }
									</span>
									{ pair.replacement }
								</span>
							}
							on={ accepted.includes( `terms:${ index }` ) }
							onToggle={ () => togglePart( `terms:${ index }` ) }
						/>
					) ) }
				</ul>
			) }
		</Dialog>
	);
}

/**
 * The "How we write" lines: a check icon for each thing to do, a cross for each to avoid.
 *
 * @param {Object}   props
 * @param {string[]} props.dos   Lines to follow.
 * @param {string[]} props.donts Lines to avoid.
 */
function GuidelineLines( { dos, donts } ) {
	const rows = [
		...dos.map( ( line ) => [ true, line ] ),
		...donts.map( ( line ) => [ false, line ] ),
	];
	return (
		<ul className="eo-ai-learn__lines">
			{ rows.map( ( [ isDo, line ], index ) => (
				<li
					key={ index }
					className={ `eo-ai-learn__line eo-ai-learn__line--${
						isDo ? 'do' : 'dont'
					}` }
				>
					{ isDo ? (
						<IconCheck size={ 14 } aria-hidden="true" />
					) : (
						<IconClose size={ 14 } aria-hidden="true" />
					) }
					<span className="eo-visually-hidden">
						{ isDo
							? __( 'Do:', 'editorialorbit' )
							: __( 'Don’t:', 'editorialorbit' ) }{ ' ' }
					</span>
					<span>{ line }</span>
				</li>
			) ) }
		</ul>
	);
}

/**
 * One AI suggestion with Accept.
 *
 * @param {Object}   props
 * @param {string}   props.label    Part.
 * @param {*}        props.value    Suggested value: words, or the lines to show.
 * @param {boolean}  props.on       Accepted.
 * @param {Function} props.onToggle Toggle.
 */
function Suggestion( { label, value, on, onToggle } ) {
	if ( ! value ) {
		return null;
	}
	return (
		<li
			className={ `eo-ai-learn__suggestion${ on ? ' is-accepted' : '' }` }
		>
			<div className="eo-ai-learn__suggestion-head">
				<span className="eo-ai-learn__part">{ label }</span>
				<Badge tone="accent" size="sm">
					{ __( 'AI suggestion', 'editorialorbit' ) }
				</Badge>
			</div>
			<div className="eo-ai-learn__value">{ value }</div>
			<Button
				size="sm"
				variant={ on ? 'primary' : 'secondary' }
				aria-pressed={ on }
				onClick={ onToggle }
			>
				{ on
					? __( 'Accepted', 'editorialorbit' )
					: __( 'Accept', 'editorialorbit' ) }
			</Button>
		</li>
	);
}

/**
 * Decode the entities in a rendered title.
 *
 * @param {string} html Rendered title.
 * @return {string} Text.
 */
function decode( html ) {
	const node = document.createElement( 'textarea' );
	node.innerHTML = html;
	return node.value;
}
