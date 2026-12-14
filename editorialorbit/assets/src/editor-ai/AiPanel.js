/**
 * The ✦ AI panel beside the draft (SCR-AI-01; EO-AI-002, EO-AI-004, EO-AI-006, EO-AI-009,
 * EO-AI-015).
 *
 * Three asks: **Search suggestions** (titles, keyword gaps, heading rewrites, internal links),
 * **Check brand and tone** (Brand rules and preferred words first, found without AI, then the
 * AI's notes) and **Search description** (1–3 options). Nothing changes until someone clicks
 * Apply: an Apply is one undoable edit in the editor (a suggestion in Suggesting mode, because
 * the suggestion plugin tracks every edit then) or a change to the SEO fields, saved with the
 * text. Accepted and dismissed suggestions are logged (`POST /ai/decisions`), and accepted text
 * carries the invisible AI mark (EO-AI-015). Only `/editorialorbit/v1/ai/*` is called.
 */
import { useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	EmptyState,
	IconAI,
	SkeletonText,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { creditsLine } from '../cloud/model';
import {
	costLine,
	docToHtml,
	htmlWordCount,
	issueKind,
	provenanceId,
	spendCredits,
	spendLine,
	wordCount,
} from './model';

const MIN_WORDS = 100;

/**
 * @param {Object}   props
 * @param {Object}   props.task           Task.
 * @param {Object}   props.doc            Live doc.
 * @param {Object}   props.editor         Editor API (text tools).
 * @param {Function} props.api            REST client.
 * @param {boolean}  props.editable       The person can edit.
 * @param {Object}   props.fields         `{seo, excerpt}`.
 * @param {Function} props.onFieldsChange Set `{seo}` (saved with the text).
 * @param {string}   [props.html]         The draft as HTML instead of `doc` (the block editor).
 * @param {Object}   [props.fieldAction]  Instead of filling the SEO fields (the block editor,
 *                                        which has no EditorialOrbit SEO fields):
 *                                        `{label, apply( field, text ) → Promise<message>}`.
 */
export function AiPanel( {
	task,
	doc,
	editor,
	api,
	editable,
	fields,
	onFieldsChange,
	html,
	fieldAction,
} ) {
	const ai = window.eorbAi || {};
	const toast = useToast();
	const [ seo, setSeo ] = useState( { busy: false, data: null, error: '' } );
	const [ brand, setBrand ] = useState( {
		busy: false,
		data: null,
		error: '',
	} );
	const [ meta, setMeta ] = useState( {
		busy: false,
		data: null,
		error: '',
	} );
	const [ gone, setGone ] = useState( {} );
	const [ credits, setCredits ] = useState( ai.credits || null );
	const live = useRef( null );

	const words =
		typeof html === 'string' ? htmlWordCount( html ) : wordCount( doc );
	const short = words < MIN_WORDS;
	const capped = Boolean( ai.capReached );
	const notReady = ! ai.ready;
	const blocked = capped || notReady;
	const blockedReason = capped
		? __( 'This month’s AI limit has been reached', 'editorialorbit' )
		: __( 'AI isn’t set up yet', 'editorialorbit' );
	const shortReason = __(
		'Write at least 100 words to get suggestions.',
		'editorialorbit'
	);

	const base = () => ( {
		task_id: task.id,
		post_id: task.post_id || 0,
		title: task.title,
		content: typeof html === 'string' ? html : docToHtml( doc ),
	} );

	const ask = async ( path, data, set, feature ) => {
		set( { busy: true, data: null, error: '' } );
		try {
			const result = await api( path, { method: 'POST', data } );
			set( { busy: false, data: result, error: '' } );
			setCredits( ( current ) =>
				spendCredits( current, ai.creditCosts?.[ feature ] )
			);
		} catch ( failure ) {
			set( {
				busy: false,
				data: null,
				error:
					failure?.code === 'eorb_ai_failed'
						? __( 'Couldn’t get suggestions.', 'editorialorbit' )
						: errorMessage( failure ),
				addCreditsUrl:
					failure?.code === 'eorb_ai_credits_exhausted'
						? failure?.data?.add_credits_url || ''
						: '',
			} );
			if ( failure?.code === 'eorb_ai_credits_exhausted' ) {
				setCredits( ( current ) =>
					current ? { ...current, left: 0 } : current
				);
			}
		}
	};

	const decide = ( feature, decision, extra = {} ) =>
		api( '/ai/decisions', {
			method: 'POST',
			data: { feature, decision, task_id: task.id, ...extra },
		} ).catch( () => {} );

	const dismiss = ( key, feature, detail ) => {
		setGone( ( current ) => ( { ...current, [ key ]: true } ) );
		decide( feature, 'rejected', {
			detail: String( detail ).slice( 0, 200 ),
		} );
	};

	const announce = ( text ) => {
		if ( live.current ) {
			live.current.textContent = text;
		}
	};

	const applyText = ( key, feature, quote, text ) => {
		if ( ! editor?.replaceText?.( quote, text, { ai: provenanceId() } ) ) {
			toast.show( {
				variant: 'info',
				message: __(
					'That text isn’t in the draft any more.',
					'editorialorbit'
				),
			} );
			return;
		}
		setGone( ( current ) => ( { ...current, [ key ]: true } ) );
		decide( feature, 'accepted', {
			part: 'body',
			chars: String( text ).length,
		} );
		announce( __( 'Applied. Undo with Ctrl+Z.', 'editorialorbit' ) );
	};

	const applySeoField = ( key, feature, field, text, part ) => {
		if ( fieldAction ) {
			Promise.resolve( fieldAction.apply( field, text ) ).then(
				( message ) => {
					setGone( ( current ) => ( { ...current, [ key ]: true } ) );
					decide( feature, 'accepted', {
						part,
						chars: String( text ).length,
					} );
					toast.show( { variant: 'success', message } );
				},
				() =>
					toast.show( {
						variant: 'error',
						message: __(
							'Couldn’t copy. Select the text and copy it yourself.',
							'editorialorbit'
						),
					} )
			);
			return;
		}
		onFieldsChange( {
			seo: { ...( fields?.seo || {} ), [ field ]: text },
		} );
		setGone( ( current ) => ( { ...current, [ key ]: true } ) );
		decide( feature, 'accepted', { part, chars: String( text ).length } );
		toast.show( {
			variant: 'success',
			message:
				part === 'seo_description'
					? __(
							'Search description filled. It saves with the text.',
							'editorialorbit'
					  )
					: __(
							'Search title filled. It saves with the text.',
							'editorialorbit'
					  ),
		} );
	};

	const spend = spendLine( ai );
	const left = creditsLine( credits );

	return (
		<div className="eo-ai-panel">
			<div
				className="eo-visually-hidden"
				aria-live="polite"
				ref={ live }
			/>
			{ notReady && (
				<Banner kind="info">
					{ ai.canManage ? (
						<>
							{ __( 'AI isn’t set up yet.', 'editorialorbit' ) }{ ' ' }
							<a href="admin.php?page=eorb-settings&tab=ai">
								{ __(
									'Set it up in Settings › AI',
									'editorialorbit'
								) }
							</a>
						</>
					) : (
						__(
							'AI isn’t set up yet. Ask an administrator.',
							'editorialorbit'
						)
					) }
				</Banner>
			) }
			{ capped && (
				<Banner kind="warning">
					{ __(
						'This month’s AI limit has been reached',
						'editorialorbit'
					) }
				</Banner>
			) }

			<Card
				title={ __( 'Search suggestions', 'editorialorbit' ) }
				headingLevel={ 3 }
				padding="sm"
				className="eo-ai-panel__card"
			>
				<p className="eo-ai-panel__help">
					{ __(
						'Title ideas, missing search terms, better headings and links to your own posts.',
						'editorialorbit'
					) }
				</p>
				<div className="eo-ai-panel__ask">
					<Button
						size="sm"
						variant="secondary"
						loading={ seo.busy }
						disabled={ blocked || short }
						disabledReason={ blocked ? blockedReason : shortReason }
						onClick={ () =>
							ask(
								'/ai/seo',
								{
									...base(),
									focus_keyword:
										fields?.seo?.focus_keyword || '',
								},
								setSeo,
								'seo'
							)
						}
					>
						{ seo.data
							? __( 'Ask again', 'editorialorbit' )
							: __( 'Get SEO suggestions', 'editorialorbit' ) }
					</Button>
					<Cost text={ costLine( ai, 'seo' ) } />
				</div>
				<Result
					state={ seo }
					onRetry={ () => ask( '/ai/seo', base(), setSeo, 'seo' ) }
				>
					{ seo.data && (
						<SeoResults
							fieldLabel={ fieldAction?.label }
							data={ seo.data.suggestions }
							gone={ gone }
							editable={ editable }
							onTitle={ ( key, text ) =>
								applySeoField(
									key,
									'seo',
									'title',
									text,
									'seo_title'
								)
							}
							onHeading={ ( key, current, next ) =>
								applyText( key, 'seo', current, next )
							}
							onShow={ ( quote ) =>
								editor?.revealText?.( quote )
							}
							onDismiss={ dismiss }
						/>
					) }
				</Result>
			</Card>

			<Card
				title={ __( 'Brand and tone', 'editorialorbit' ) }
				headingLevel={ 3 }
				padding="sm"
				className="eo-ai-panel__card"
			>
				<p className="eo-ai-panel__help">
					{ __(
						'Checks the selected text, or the whole draft, against your brand voice and Brand rules.',
						'editorialorbit'
					) }
				</p>
				<div className="eo-ai-panel__ask">
					<Button
						size="sm"
						variant="secondary"
						loading={ brand.busy }
						disabled={ blocked }
						disabledReason={ blockedReason }
						onClick={ () => {
							const selection =
								editor?.getSelectionText?.() || '';
							ask(
								'/ai/brand-check',
								selection ? { ...base(), selection } : base(),
								setBrand,
								'brand_check'
							);
						} }
					>
						{ __( 'Check brand and tone', 'editorialorbit' ) }
					</Button>
					<Cost text={ costLine( ai, 'brand_check' ) } />
				</div>
				<Result
					state={ brand }
					onRetry={ () =>
						ask(
							'/ai/brand-check',
							base(),
							setBrand,
							'brand_check'
						)
					}
				>
					{ brand.data && (
						<BrandResults
							issues={ brand.data.issues }
							gone={ gone }
							editable={ editable }
							onShow={ ( quote ) =>
								editor?.revealText?.( quote )
							}
							onApply={ ( key, quote, text ) =>
								applyText( key, 'brand_check', quote, text )
							}
							onDismiss={ dismiss }
						/>
					) }
				</Result>
			</Card>

			<Card
				title={ __( 'Search description', 'editorialorbit' ) }
				headingLevel={ 3 }
				padding="sm"
				className="eo-ai-panel__card"
			>
				<div className="eo-ai-panel__ask">
					<Button
						size="sm"
						variant="secondary"
						loading={ meta.busy }
						disabled={ blocked || short }
						disabledReason={ blocked ? blockedReason : shortReason }
						onClick={ () =>
							ask(
								'/ai/meta-description',
								{ ...base(), excerpt: fields?.excerpt || '' },
								setMeta,
								'meta_description'
							)
						}
					>
						{ __( 'Suggest meta description', 'editorialorbit' ) }
					</Button>
					<Cost text={ costLine( ai, 'meta_description' ) } />
				</div>
				<Result
					state={ meta }
					onRetry={ () =>
						ask(
							'/ai/meta-description',
							base(),
							setMeta,
							'meta_description'
						)
					}
				>
					{ meta.data && (
						<ul className="eo-ai-panel__list">
							{ meta.data.options.map( ( option, index ) => {
								const key = `meta-${ index }-${ option.text }`;
								if ( gone[ key ] ) {
									return null;
								}
								return (
									<li
										key={ key }
										className="eo-ai-panel__item"
									>
										<p className="eo-ai-panel__text">
											{ option.text }
										</p>
										<span className="eo-ai-panel__count">
											{ sprintf(
												/* translators: %d: characters. */
												__(
													'%d/155',
													'editorialorbit'
												),
												option.length
											) }
										</span>
										<ItemActions
											applyLabel={
												fieldAction?.label ||
												__(
													'Use this',
													'editorialorbit'
												)
											}
											name={ option.text }
											disabled={ ! editable }
											onApply={ () =>
												applySeoField(
													key,
													'meta_description',
													'description',
													option.text,
													'seo_description'
												)
											}
											onDismiss={ () =>
												dismiss(
													key,
													'meta_description',
													option.text
												)
											}
										/>
									</li>
								);
							} ) }
						</ul>
					) }
				</Result>
			</Card>

			<p className="eo-ai-panel__foot">
				{ __(
					'Suggestions never change your draft until you apply them, and nothing is published.',
					'editorialorbit'
				) }
				{ spend && (
					<span className="eo-ai-panel__spend"> { spend }.</span>
				) }
				{ left && (
					<span className="eo-ai-panel__credits"> { left }.</span>
				) }
			</p>
		</div>
	);
}

/**
 * Loading, error or results.
 *
 * @param {Object}   props
 * @param {Object}   props.state    `{busy, data, error}`.
 * @param {Function} props.onRetry  Retry.
 * @param {*}        props.children Results.
 */
function Result( { state, onRetry, children } ) {
	if ( state.busy ) {
		return (
			<div aria-live="polite">
				<p className="eo-ai-panel__working">
					{ __( 'Working… up to 30 seconds', 'editorialorbit' ) }
				</p>
				<SkeletonText lines={ 3 } />
			</div>
		);
	}
	if ( state.error ) {
		return (
			<Banner
				kind="error"
				actions={
					state.addCreditsUrl ? (
						<Button
							size="sm"
							variant="secondary"
							render={
								// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
								<a
									href={ state.addCreditsUrl }
									target="_blank"
									rel="noopener noreferrer"
								/>
							}
						>
							{ __( 'Add credits', 'editorialorbit' ) }
						</Button>
					) : (
						<Button
							size="sm"
							variant="secondary"
							onClick={ onRetry }
						>
							{ __( 'Retry', 'editorialorbit' ) }
						</Button>
					)
				}
			>
				{ state.error }
			</Banner>
		);
	}
	return <div aria-live="polite">{ children }</div>;
}

/**
 * "Uses 1 credit" beside an ask, when AI runs on EditorialOrbit Cloud.
 *
 * @param {Object} props
 * @param {string} props.text Line, or '' to show nothing.
 */
function Cost( { text } ) {
	return text ? <span className="eo-ai-panel__cost">{ text }</span> : null;
}

/**
 * Apply and Dismiss for one suggestion.
 *
 * @param {Object}   props
 * @param {string}   props.applyLabel       Apply's label.
 * @param {string}   props.name             What it is (for screen readers).
 * @param {boolean}  props.disabled         Can't apply.
 * @param {string}   [props.disabledReason] Why.
 * @param {Function} props.onApply          Apply.
 * @param {Function} props.onDismiss        Dismiss.
 * @param {Function} [props.onShow]         Show in the text.
 */
function ItemActions( {
	applyLabel,
	name,
	disabled,
	disabledReason,
	onApply,
	onDismiss,
	onShow,
} ) {
	return (
		<div className="eo-ai-panel__actions">
			<Button
				size="sm"
				variant="secondary"
				disabled={ disabled }
				disabledReason={
					disabledReason ||
					__(
						'You can read this draft but not change it.',
						'editorialorbit'
					)
				}
				onClick={ onApply }
				aria-label={ `${ applyLabel }: ${ name }` }
			>
				{ applyLabel }
			</Button>
			{ onShow && (
				<Button size="sm" variant="tertiary" onClick={ onShow }>
					{ __( 'Show in text', 'editorialorbit' ) }
				</Button>
			) }
			<Button
				size="sm"
				variant="tertiary"
				onClick={ onDismiss }
				aria-label={ `${ __(
					'Dismiss',
					'editorialorbit'
				) }: ${ name }` }
			>
				{ __( 'Dismiss', 'editorialorbit' ) }
			</Button>
		</div>
	);
}

/**
 * SEO suggestions.
 *
 * @param {Object}   props              Props.
 * @param {string}   [props.fieldLabel] Apply's label for title ideas (block editor: Copy).
 * @param {Object}   props.data         See AiPanel.
 * @param {Object}   props.gone         See AiPanel.
 * @param {boolean}  props.editable     See AiPanel.
 * @param {Function} props.onTitle      See AiPanel.
 * @param {Function} props.onHeading    See AiPanel.
 * @param {Function} props.onShow       See AiPanel.
 * @param {Function} props.onDismiss    See AiPanel.
 */
function SeoResults( {
	fieldLabel,
	data,
	gone,
	editable,
	onTitle,
	onHeading,
	onShow,
	onDismiss,
} ) {
	const titles = ( data.titles || [] ).filter(
		( title ) => ! gone[ `title-${ title }` ]
	);
	const headings = ( data.headings || [] ).filter(
		( row ) => ! gone[ `heading-${ row.current }` ]
	);
	const empty =
		! titles.length &&
		! headings.length &&
		! data.keyword_gaps?.length &&
		! data.internal_links?.length;
	if ( empty ) {
		return (
			<EmptyState
				size="inline"
				message={ __( 'No suggestions right now.', 'editorialorbit' ) }
			/>
		);
	}
	return (
		<div className="eo-ai-panel__results">
			{ titles.length > 0 && (
				<section>
					<h4 className="eo-ai-panel__subhead">
						{ __( 'Search title ideas', 'editorialorbit' ) }
					</h4>
					<ul className="eo-ai-panel__list">
						{ titles.map( ( title ) => (
							<li key={ title } className="eo-ai-panel__item">
								<p className="eo-ai-panel__text">{ title }</p>
								<ItemActions
									applyLabel={
										fieldLabel ||
										__(
											'Use as search title',
											'editorialorbit'
										)
									}
									name={ title }
									disabled={ ! editable }
									onApply={ () =>
										onTitle( `title-${ title }`, title )
									}
									onDismiss={ () =>
										onDismiss(
											`title-${ title }`,
											'seo',
											title
										)
									}
								/>
							</li>
						) ) }
					</ul>
				</section>
			) }
			{ headings.length > 0 && (
				<section>
					<h4 className="eo-ai-panel__subhead">
						{ __( 'Headings', 'editorialorbit' ) }
					</h4>
					<ul className="eo-ai-panel__list">
						{ headings.map( ( row ) => (
							<li
								key={ row.current }
								className="eo-ai-panel__item"
							>
								<p className="eo-ai-panel__diff">
									<del>{ row.current }</del>{ ' ' }
									<ins>{ row.suggested }</ins>
								</p>
								<ItemActions
									applyLabel={ __(
										'Apply',
										'editorialorbit'
									) }
									name={ row.suggested }
									disabled={ ! editable }
									onShow={ () => onShow( row.current ) }
									onApply={ () =>
										onHeading(
											`heading-${ row.current }`,
											row.current,
											row.suggested
										)
									}
									onDismiss={ () =>
										onDismiss(
											`heading-${ row.current }`,
											'seo',
											row.suggested
										)
									}
								/>
							</li>
						) ) }
					</ul>
				</section>
			) }
			{ data.keyword_gaps?.length > 0 && (
				<section>
					<h4 className="eo-ai-panel__subhead">
						{ __( 'Search terms to cover', 'editorialorbit' ) }
					</h4>
					<p className="eo-ai-panel__chips">
						{ data.keyword_gaps.map( ( gap ) => (
							<Badge key={ gap } variant="tag">
								{ gap }
							</Badge>
						) ) }
					</p>
				</section>
			) }
			{ data.internal_links?.length > 0 && (
				<section>
					<h4 className="eo-ai-panel__subhead">
						{ sprintf(
							/* translators: %d: number of link ideas. */
							_n(
								'%d link to your own post',
								'%d links to your own posts',
								data.internal_links.length,
								'editorialorbit'
							),
							data.internal_links.length
						) }
					</h4>
					<ul className="eo-ai-panel__list">
						{ data.internal_links.map( ( link ) => (
							<li
								key={ link.post_id }
								className="eo-ai-panel__item"
							>
								<p className="eo-ai-panel__text">
									{ sprintf(
										/* translators: %s: the words to link. */
										__( 'Link “%s” to', 'editorialorbit' ),
										link.anchor
									) }{ ' ' }
									<a
										href={ link.url }
										target="_blank"
										rel="noreferrer"
									>
										{ link.title }
									</a>
								</p>
							</li>
						) ) }
					</ul>
				</section>
			) }
		</div>
	);
}

/**
 * Brand and tone issues: Brand rules first, then preferred words, then the AI's notes.
 *
 * @param {Object}   props           Props.
 * @param {Array}    props.issues    See AiPanel.
 * @param {Object}   props.gone      See AiPanel.
 * @param {boolean}  props.editable  See AiPanel.
 * @param {Function} props.onShow    See AiPanel.
 * @param {Function} props.onApply   See AiPanel.
 * @param {Function} props.onDismiss See AiPanel.
 */
function BrandResults( {
	issues,
	gone,
	editable,
	onShow,
	onApply,
	onDismiss,
} ) {
	const shown = ( issues || [] ).filter(
		( issue, index ) => ! gone[ `brand-${ index }-${ issue.quote }` ]
	);
	if ( ! shown.length ) {
		return (
			<p className="eo-ai-panel__ok">
				{ __( 'Sounds like you. Nothing to fix.', 'editorialorbit' ) }
			</p>
		);
	}
	return (
		<ul className="eo-ai-panel__list">
			{ ( issues || [] ).map( ( issue, index ) => {
				const key = `brand-${ index }-${ issue.quote }`;
				if ( gone[ key ] ) {
					return null;
				}
				return (
					<li
						key={ key }
						className={ `eo-ai-panel__item eo-ai-panel__item--${ issue.severity }` }
					>
						<div className="eo-ai-panel__item-head">
							<Badge
								tone={
									issue.source === 'blocked_term'
										? 'warn'
										: 'accent'
								}
								size="sm"
							>
								{ issue.source === 'ai' && (
									<IconAI size={ 12 } aria-hidden="true" />
								) }
								{ issueKind( issue.source ) }
							</Badge>
							<span className="eo-ai-panel__rule">
								{ issue.rule }
							</span>
						</div>
						<p className="eo-ai-panel__diff">
							<del>{ issue.quote }</del>
							{ issue.suggestion && (
								<>
									{ ' ' }
									<ins>{ issue.suggestion }</ins>
								</>
							) }
						</p>
						<ItemActions
							applyLabel={
								issue.source === 'ai'
									? __( 'Apply', 'editorialorbit' )
									: __( 'Replace', 'editorialorbit' )
							}
							name={ issue.quote }
							disabled={ ! editable || ! issue.suggestion }
							disabledReason={
								editable && ! issue.suggestion
									? __(
											'No better word given. Edit the text yourself.',
											'editorialorbit'
									  )
									: undefined
							}
							onShow={ () => onShow( issue.quote ) }
							onApply={ () =>
								onApply( key, issue.quote, issue.suggestion )
							}
							onDismiss={ () =>
								onDismiss( key, 'brand_check', issue.quote )
							}
						/>
					</li>
				);
			} ) }
		</ul>
	);
}
