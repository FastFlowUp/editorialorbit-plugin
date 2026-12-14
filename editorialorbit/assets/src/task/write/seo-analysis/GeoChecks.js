/**
 * AI search readiness in the SEO panel (M4-T37, EO-AI-012, SCR-AI-04 inside SCR-WF-13, R621):
 * the 0–100 score with Good / OK / Needs work, then each rule check with its advice. Failing
 * and improvable checks are listed, passing ones folded; **Show** highlights the passages a
 * check is about and moves there. The checks run on the server after each save
 * (`GET /tasks/{id}/geo-score`), with no AI module and no outside request, so the section
 * reloads a few seconds after the text changes. **✦ Get AI tips** (M4-T38) is drawn by the AI
 * bundle (`window.editorialOrbit.geoTips`) when it is loaded.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Fold, StatusPill } from '@editorialorbit/ui';
import { ratingWords } from './SeoChecks';

/** Highlight group in the editor. */
export const GEO_HIGHLIGHT_GROUP = 'geo';

/** How long after the last change the score is read again (autosave runs first). */
export const GEO_RELOAD_MS = 4000;

/**
 * The words for a band.
 *
 * @param {string|null} band `good`, `ok`, `needs_work`.
 * @return {{label: string, health: string}} Label and pill.
 */
export function geoBandWords( band ) {
	switch ( band ) {
		case 'good':
			return {
				label: __( 'Good', 'editorialorbit' ),
				health: 'on-track',
			};
		case 'ok':
			return { label: __( 'OK', 'editorialorbit' ), health: 'at-risk' };
		case 'needs_work':
			return {
				label: __( 'Needs work', 'editorialorbit' ),
				health: 'off-track',
			};
		default:
			return { label: __( 'Not checked', 'editorialorbit' ), health: '' };
	}
}

/**
 * A server rating in the SEO panel's words (`fail` → problem, `pass` → good).
 *
 * @param {string} rating `pass`, `improve`, `fail`.
 * @return {string} `problem`, `improve` or `good`.
 */
export function panelRating( rating ) {
	if ( rating === 'fail' ) {
		return 'problem';
	}
	return rating === 'improve' ? 'improve' : 'good';
}

/**
 * Load the score for a task and reload it after the text changes.
 *
 * @param {Function} api    REST client.
 * @param {number}   taskId Task.
 * @param {*}        doc    The live doc (a change schedules a reload).
 * @return {{result: Object|null, error: boolean, reload: Function}} State.
 */
export function useGeoScore( api, taskId, doc ) {
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( false );
	const first = useRef( true );
	const load = useRef( () => {} );

	load.current = () => {
		if ( ! api || ! taskId ) {
			return;
		}
		api( `/tasks/${ taskId }/geo-score` )
			.then( ( data ) => {
				setResult( data && typeof data === 'object' ? data : null );
				setError( false );
			} )
			.catch( () => setError( true ) );
	};

	useEffect( () => {
		if ( first.current ) {
			first.current = false;
			load.current();
			return undefined;
		}
		const timer = setTimeout( () => load.current(), GEO_RELOAD_MS );
		return () => clearTimeout( timer );
	}, [ doc ] );

	return { result, error, reload: () => load.current() };
}

/**
 * One check.
 *
 * @param {Object}   props
 * @param {Object}   props.check  Check from the route.
 * @param {Function} props.onShow Show its passages.
 */
function GeoCheck( { check, onShow } ) {
	const rating = panelRating( check.rating );
	const words = ratingWords( rating );
	return (
		<li
			className={ `eo-seo-checks__check eo-seo-checks__check--${ rating }` }
		>
			<words.Icon
				className="eo-seo-checks__glyph"
				size={ 16 }
				aria-hidden="true"
			/>
			<span className="eo-seo-checks__body">
				<span className="screen-reader-text">{ words.prefix } </span>
				<strong className="eo-seo-checks__label">
					{ check.label }
				</strong>{ ' ' }
				<span className="eo-seo-checks__text">{ check.advice }</span>
			</span>
			{ check.highlights?.length > 0 && onShow && (
				<Button
					size="sm"
					variant="tertiary"
					onClick={ () => onShow( check ) }
					aria-label={ sprintf(
						/* translators: %s: check name. */
						__( 'Show in the text: %s', 'editorialorbit' ),
						check.label
					) }
				>
					{ __( 'Show', 'editorialorbit' ) }
				</Button>
			) }
		</li>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.task     Task (`id`).
 * @param {Function} props.api      REST client.
 * @param {*}        [props.doc]    Live doc.
 * @param {Object}   [props.editor] Editor API (highlights, reveal).
 */
export function GeoChecks( { task, api, doc, editor } ) {
	const { result, error, reload } = useGeoScore( api, task?.id, doc );

	useEffect(
		() => () => editor?.setHighlights?.( GEO_HIGHLIGHT_GROUP, [] ),
		[ editor ]
	);

	if ( ! task?.id || ! api ) {
		return null;
	}

	const show = editor
		? ( check ) => {
				// One check's passages at a time: the SEO checks' highlights go.
				editor.setHighlights?.( 'seo', [] );
				editor.setHighlights?.(
					GEO_HIGHLIGHT_GROUP,
					check.highlights.map( ( text ) => ( {
						text,
						title: check.label,
					} ) )
				);
				editor.revealText?.( check.highlights[ 0 ] );
		  }
		: null;

	const checks = Array.isArray( result?.checks ) ? result.checks : [];
	const open = checks.filter( ( check ) => check.rating !== 'pass' );
	const good = checks.filter( ( check ) => check.rating === 'pass' );
	const band = geoBandWords( result?.band ?? null );
	// ✦ Get AI tips (M4-T38), added by the AI bundle when the module is on and the person may use it.
	const Tips =
		typeof window !== 'undefined' ? window.editorialOrbit?.geoTips : null;

	return (
		<section
			className="eo-seo-checks__group eo-seo-checks__group--geo"
			data-group="geo"
			aria-labelledby="eo-geo-title"
		>
			<div className="eo-seo-checks__score">
				<h3 id="eo-geo-title" className="eo-seo-checks__group-title">
					{ __( 'AI search readiness', 'editorialorbit' ) }
				</h3>
				{ band.health && typeof result?.score === 'number' ? (
					<StatusPill
						variant="health"
						status={ band.health }
						label={ sprintf(
							/* translators: 1: score from 0 to 100, 2: Good, OK or Needs work. */
							__( '%1$d · %2$s', 'editorialorbit' ),
							result.score,
							band.label
						) }
					/>
				) : (
					<span className="eo-seo-checks__score-none">
						{ error
							? __( 'Couldn’t check', 'editorialorbit' )
							: __( 'Checking…', 'editorialorbit' ) }
					</span>
				) }
			</div>
			<p className="eo-seo-checks__summary">
				{ __(
					'How easily AI assistants and answer boxes can quote this post. Checked when you save.',
					'editorialorbit'
				) }
			</p>
			{ Tips && (
				<Tips
					task={ task }
					api={ api }
					editor={ editor }
					doc={ doc }
					checks={ checks }
				/>
			) }
			{ error && (
				<Button size="sm" variant="tertiary" onClick={ reload }>
					{ __( 'Try again', 'editorialorbit' ) }
				</Button>
			) }
			{ open.length > 0 && (
				<ul className="eo-seo-checks__list">
					{ open.map( ( check ) => (
						<GeoCheck
							key={ check.id }
							check={ check }
							onShow={ show }
						/>
					) ) }
				</ul>
			) }
			{ good.length > 0 && (
				<Fold
					variant="plain"
					headingLevel={ 4 }
					persistKey="task-seo-good-geo"
					title={ sprintf(
						/* translators: %d: number of checks that pass. */
						__( 'Good results (%d)', 'editorialorbit' ),
						good.length
					) }
				>
					<ul className="eo-seo-checks__list">
						{ good.map( ( check ) => (
							<GeoCheck
								key={ check.id }
								check={ check }
								onShow={ show }
							/>
						) ) }
					</ul>
				</Fold>
			) }
		</section>
	);
}
