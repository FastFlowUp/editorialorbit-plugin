/**
 * **✦ Get AI tips** in the SEO panel's AI search readiness section (SCR-AI-04, EO-AI-012,
 * M4-T38). Shown only with the AI module on and `eorb_use_ai` (this bundle loads only then);
 * the rule checks above it never need AI. `POST /ai/geo-tips` sends the title, headings, text
 * and the failing check IDs (feature `geo_tips`) and answers with a short answer-first
 * paragraph, question subheadings and up to 5 question-and-answer pairs from the post's own
 * text. Each tip has **Add** (one undoable edit, or a suggestion in Suggesting mode, carrying
 * the invisible AI mark) and **Dismiss**; nothing is saved or published by the tips themselves
 * (EO-AI-009). Accepted tips become provenance records (`POST /ai/decisions`, EO-AI-015).
 *
 * Registered as `window.editorialOrbit.geoTips` for `task/write/seo-analysis/GeoChecks.js`.
 */
import { useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	IconAI,
	SkeletonText,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { costLine, docToHtml, provenanceId } from './model';

/**
 * The blocks one tip adds.
 *
 * @param {string} kind `summary`, `heading` or `faq`.
 * @param {*}      tip  The tip.
 * @return {Array<Object>} `[{type, level?, text}]`.
 */
export function tipBlocks( kind, tip ) {
	if ( kind === 'summary' ) {
		return [ { type: 'paragraph', text: String( tip ) } ];
	}
	if ( kind === 'heading' ) {
		return [ { type: 'heading', level: 2, text: String( tip ) } ];
	}
	return [
		{ type: 'heading', level: 3, text: String( tip?.q || '' ) },
		{ type: 'paragraph', text: String( tip?.a || '' ) },
	];
}

/**
 * Characters a tip adds (for the provenance record).
 *
 * @param {Array<Object>} blocks Blocks.
 * @return {number} Characters.
 */
export function tipChars( blocks ) {
	return blocks.reduce( ( sum, block ) => sum + block.text.length, 0 );
}

/**
 * @param {Object}   props
 * @param {Object}   props.task     Task (`id`, `title`, `can`).
 * @param {Function} props.api      REST client.
 * @param {Object}   [props.editor] Editor API (insertAiBlocks).
 * @param {*}        [props.doc]    Live doc.
 * @param {Array}    [props.checks] Readiness checks (`id`, `rating`).
 */
export function GeoTips( { task, api, editor, doc, checks = [] } ) {
	const ai = window.eorbAi || {};
	const toast = useToast();
	const [ state, setState ] = useState( {
		busy: false,
		data: null,
		error: '',
	} );
	const [ gone, setGone ] = useState( {} );
	const live = useRef( null );

	const blocked = ! ai.ready || ai.capReached;
	const reason = ai.capReached
		? __( 'This month’s AI limit has been reached', 'editorialorbit' )
		: __( 'AI isn’t set up yet', 'editorialorbit' );
	const cost = costLine( ai, 'geo_tips' );
	const canAdd =
		Boolean( editor?.insertAiBlocks ) && task?.can?.edit !== false;

	const ask = async () => {
		setState( { busy: true, data: null, error: '' } );
		setGone( {} );
		try {
			const data = await api( '/ai/geo-tips', {
				method: 'POST',
				data: {
					task_id: task.id,
					title: task.title || '',
					...( doc ? { content: docToHtml( doc ) } : {} ),
					failed_checks: checks
						.filter( ( check ) => check.rating !== 'pass' )
						.map( ( check ) => String( check.id ) ),
				},
			} );
			setState( { busy: false, data, error: '' } );
		} catch ( failure ) {
			setState( {
				busy: false,
				data: null,
				error:
					failure?.code === 'eorb_ai_failed'
						? __( 'Couldn’t get tips.', 'editorialorbit' )
						: errorMessage( failure ),
			} );
		}
	};

	const decide = ( decision, extra ) =>
		api( '/ai/decisions', {
			method: 'POST',
			data: { feature: 'geo_tips', decision, task_id: task.id, ...extra },
		} ).catch( () => {} );

	const add = ( key, kind, tip ) => {
		const blocks = tipBlocks( kind, tip );
		let at = '';
		if ( kind === 'summary' ) {
			at = 'start';
		} else if ( kind === 'faq' ) {
			at = 'end';
		}
		if (
			! editor?.insertAiBlocks?.( blocks, { ai: provenanceId(), at } )
		) {
			return;
		}
		setGone( ( current ) => ( { ...current, [ key ]: true } ) );
		decide( 'accepted', { part: 'body', chars: tipChars( blocks ) } );
		if ( live.current ) {
			live.current.textContent = __(
				'Added. Undo with Ctrl+Z.',
				'editorialorbit'
			);
		}
		toast.show( {
			variant: 'success',
			message: __( 'Added. Undo with Ctrl+Z.', 'editorialorbit' ),
		} );
	};

	const dismiss = ( key, text ) => {
		setGone( ( current ) => ( { ...current, [ key ]: true } ) );
		decide( 'rejected', { detail: String( text ).slice( 0, 200 ) } );
	};

	const tip = ( key, kind, value, label, addLabel ) =>
		gone[ key ] ? null : (
			<li key={ key } className="eo-ai-panel__item">
				<span className="eo-ai-geo__kind">{ label }</span>
				{ kind === 'faq' ? (
					<>
						<p className="eo-ai-panel__text">
							<strong>{ value.q }</strong>
						</p>
						<p className="eo-ai-panel__text">{ value.a }</p>
					</>
				) : (
					<p className="eo-ai-panel__text">{ value }</p>
				) }
				<div className="eo-ai-panel__actions">
					<Button
						size="sm"
						variant="secondary"
						disabled={ ! canAdd }
						disabledReason={ __(
							'Open the draft in the Write tab to add it.',
							'editorialorbit'
						) }
						onClick={ () => add( key, kind, value ) }
					>
						{ addLabel }
					</Button>
					<Button
						size="sm"
						variant="tertiary"
						onClick={ () =>
							dismiss( key, kind === 'faq' ? value.q : value )
						}
					>
						{ __( 'Dismiss', 'editorialorbit' ) }
					</Button>
				</div>
			</li>
		);

	const data = state.data;
	return (
		<div className="eo-ai-geo">
			<div
				className="eo-visually-hidden"
				aria-live="polite"
				ref={ live }
			/>
			<Button
				size="sm"
				variant="secondary"
				loading={ state.busy }
				disabled={ blocked }
				disabledReason={ reason }
				icon={ data ? undefined : IconAI }
				onClick={ ask }
			>
				{ data
					? __( 'Ask again', 'editorialorbit' )
					: __( 'Get AI tips', 'editorialorbit' ) }
			</Button>
			<p className="eo-ai-panel__help">
				{ __(
					'No AI is used for these checks. “Get AI tips” uses your AI account and only suggests; nothing changes until you click Add.',
					'editorialorbit'
				) }
				{ cost && (
					<span className="eo-ai-panel__cost"> { cost }.</span>
				) }
			</p>
			{ state.busy && (
				<div aria-live="polite">
					<p className="eo-ai-panel__working">
						{ __( 'Working… up to 30 seconds', 'editorialorbit' ) }
					</p>
					<SkeletonText lines={ 3 } />
				</div>
			) }
			{ state.error && (
				<Banner
					kind="error"
					actions={
						<Button size="sm" variant="secondary" onClick={ ask }>
							{ __( 'Retry', 'editorialorbit' ) }
						</Button>
					}
				>
					{ state.error }
				</Banner>
			) }
			{ data && (
				<Card padding="sm" className="eo-ai-panel__card">
					<ul className="eo-ai-panel__list" aria-live="polite">
						{ data.summary &&
							tip(
								'summary',
								'summary',
								data.summary,
								__( 'Short answer first', 'editorialorbit' ),
								__( 'Add at the top', 'editorialorbit' )
							) }
						{ ( data.question_headings || [] ).map(
							( heading, i ) =>
								tip(
									`heading-${ i }`,
									'heading',
									heading,
									__(
										'Question subheading',
										'editorialorbit'
									),
									__( 'Add', 'editorialorbit' )
								)
						) }
						{ ( data.faq || [] ).map( ( pair, i ) =>
							tip(
								`faq-${ i }`,
								'faq',
								pair,
								__( 'Questions and answers', 'editorialorbit' ),
								__( 'Add as a section', 'editorialorbit' )
							)
						) }
					</ul>
				</Card>
			) }
		</div>
	);
}
