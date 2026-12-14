/**
 * The SEO and readability scores and checks at the top of the SEO panel (SCR-WF-13,
 * EO-WF-033, M3-T38). Each check is a list item whose name starts with "Problem:",
 * "Improve:" or "Good:" (not colour alone); **Show** highlights the passages it refers to
 * in the draft and moves there. Score changes aren't announced on every keystroke.
 */
import { useEffect } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Fold,
	IconAlert,
	IconError,
	IconSuccess,
	StatusPill,
} from '@editorialorbit/ui';
import { countRatings } from './results';
import './seo-checks.scss';

/** Highlight group in the editor. */
export const HIGHLIGHT_GROUP = 'seo';

/**
 * The words for a band.
 *
 * @param {string|null} value `good`, `ok`, `needs_improvement`.
 * @return {{label: string, health: string}} Label and pill.
 */
export function bandWords( value ) {
	switch ( value ) {
		case 'good':
			return {
				label: __( 'Good', 'editorialorbit' ),
				health: 'on-track',
			};
		case 'ok':
			return { label: __( 'OK', 'editorialorbit' ), health: 'at-risk' };
		case 'needs_improvement':
			return {
				label: __( 'Needs improvement', 'editorialorbit' ),
				health: 'off-track',
			};
		default:
			return { label: __( 'Not checked', 'editorialorbit' ), health: '' };
	}
}

/**
 * The words for a check's rating.
 *
 * @param {string} rating `problem`, `improve`, `good`.
 * @return {{prefix: string, Icon: Function}} Words and the Lucide icon beside them.
 */
export function ratingWords( rating ) {
	if ( rating === 'problem' ) {
		return { prefix: __( 'Problem:', 'editorialorbit' ), Icon: IconError };
	}
	if ( rating === 'improve' ) {
		return { prefix: __( 'Improve:', 'editorialorbit' ), Icon: IconAlert };
	}
	return { prefix: __( 'Good:', 'editorialorbit' ), Icon: IconSuccess };
}

/**
 * "1 to fix · 2 to improve · 6 good".
 *
 * @param {Array} checks Checks.
 * @return {string} Summary.
 */
export function checksSummary( checks ) {
	const counts = countRatings( checks );
	return [
		sprintf(
			/* translators: %d: number of checks that fail. */
			_n( '%d to fix', '%d to fix', counts.problem, 'editorialorbit' ),
			counts.problem
		),
		sprintf(
			/* translators: %d: number of checks that could be better. */
			_n(
				'%d to improve',
				'%d to improve',
				counts.improve,
				'editorialorbit'
			),
			counts.improve
		),
		sprintf(
			/* translators: %d: number of checks that pass. */
			_n( '%d good', '%d good', counts.good, 'editorialorbit' ),
			counts.good
		),
	].join( ' · ' );
}

/**
 * One score.
 *
 * @param {Object}      props
 * @param {string}      props.name  "SEO" or "Readability".
 * @param {string|null} props.band  Band.
 * @param {number|null} props.value 0–100.
 */
function Score( { name, band, value } ) {
	const words = bandWords( band );
	return (
		<div className="eo-seo-checks__score">
			<span className="eo-seo-checks__score-name">{ name }</span>
			{ words.health ? (
				<StatusPill
					variant="health"
					status={ words.health }
					label={
						typeof value === 'number'
							? sprintf(
									/* translators: 1: score from 0 to 100, 2: Good, OK or Needs improvement. */
									__( '%1$d · %2$s', 'editorialorbit' ),
									value,
									words.label
							  )
							: words.label
					}
				/>
			) : (
				<span className="eo-seo-checks__score-none">
					{ words.label }
				</span>
			) }
		</div>
	);
}

/**
 * One check.
 *
 * @param {Object}   props
 * @param {Object}   props.check  Check.
 * @param {Function} props.onShow Show its passages.
 */
function Check( { check, onShow } ) {
	const words = ratingWords( check.rating );
	return (
		<li
			className={ `eo-seo-checks__check eo-seo-checks__check--${ check.rating }` }
		>
			<words.Icon
				className="eo-seo-checks__glyph"
				size={ 16 }
				aria-hidden="true"
			/>
			<span className="eo-seo-checks__body">
				<span className="screen-reader-text">{ words.prefix } </span>
				{ check.label && (
					<strong className="eo-seo-checks__label">
						{ check.label }
					</strong>
				) }{ ' ' }
				<span className="eo-seo-checks__text">{ check.text }</span>
			</span>
			{ check.highlights?.length > 0 && onShow && (
				<Button
					size="sm"
					variant="tertiary"
					onClick={ () => onShow( check ) }
					aria-label={ sprintf(
						/* translators: %s: check name. */
						__( 'Show in the text: %s', 'editorialorbit' ),
						check.label || check.text
					) }
				>
					{ __( 'Show', 'editorialorbit' ) }
				</Button>
			) }
		</li>
	);
}

/**
 * A group's checks: problems and improvements listed, good results folded.
 *
 * @param {Object}   props
 * @param {string}   props.title  Group name.
 * @param {Array}    props.checks Checks.
 * @param {Function} props.onShow Show passages.
 * @param {string}   props.group  Group key.
 */
function CheckGroup( { title, checks, onShow, group } ) {
	if ( ! checks.length ) {
		return null;
	}
	const open = checks.filter( ( check ) => check.rating !== 'good' );
	const good = checks.filter( ( check ) => check.rating === 'good' );
	return (
		<section className="eo-seo-checks__group" data-group={ group }>
			<h3 className="eo-seo-checks__group-title">{ title }</h3>
			<p className="eo-seo-checks__summary">
				{ checksSummary( checks ) }
			</p>
			{ open.length > 0 && (
				<ul className="eo-seo-checks__list">
					{ open.map( ( check ) => (
						<Check
							key={ `${ check.group }-${ check.id }` }
							check={ check }
							onShow={ onShow }
						/>
					) ) }
				</ul>
			) }
			{ good.length > 0 && (
				<Fold
					variant="plain"
					headingLevel={ 4 }
					persistKey={ `task-seo-good-${ group }` }
					title={ sprintf(
						/* translators: %d: number of checks that pass. */
						__( 'Good results (%d)', 'editorialorbit' ),
						good.length
					) }
				>
					<ul className="eo-seo-checks__list">
						{ good.map( ( check ) => (
							<Check
								key={ `${ check.group }-${ check.id }` }
								check={ check }
								onShow={ onShow }
							/>
						) ) }
					</ul>
				</Fold>
			) }
		</section>
	);
}

/**
 * @param {Object} props
 * @param {Object} props.state    `useSeoAnalysis()` state: `{status, analysis, retry}`.
 * @param {Object} [props.editor] The editor API (text tools).
 */
export function SeoChecks( { state, editor } ) {
	const analysis = state?.analysis || null;
	const checks = analysis?.checks || [];

	// Clear the passages when the panel closes.
	useEffect(
		() => () => editor?.setHighlights?.( HIGHLIGHT_GROUP, [] ),
		[ editor ]
	);

	const show = editor
		? ( check ) => {
				// One check's passages at a time: AI search readiness highlights go.
				editor.setHighlights?.( 'geo', [] );
				editor.setHighlights?.(
					HIGHLIGHT_GROUP,
					check.highlights.map( ( text ) => ( {
						text,
						title: check.label || check.text,
					} ) )
				);
				editor.revealText?.( check.highlights[ 0 ] );
		  }
		: null;

	if ( state?.status === 'error' && ! analysis ) {
		return (
			<Banner
				kind="error"
				title={ __( 'Analysis unavailable', 'editorialorbit' ) }
				actions={
					<Button size="sm" onClick={ state.retry }>
						{ __( 'Retry', 'editorialorbit' ) }
					</Button>
				}
			>
				{ __(
					'The SEO and readability checks couldn’t run in this browser.',
					'editorialorbit'
				) }
			</Banner>
		);
	}

	if ( ! analysis ) {
		return (
			<p className="eo-seo-checks__waiting" aria-busy="true">
				{ __( 'Checking SEO and readability…', 'editorialorbit' ) }
			</p>
		);
	}

	const seoChecks = checks.filter( ( check ) => check.group === 'seo' );
	const readChecks = checks.filter(
		( check ) => check.group === 'readability'
	);

	return (
		<div
			className="eo-seo-checks"
			aria-busy={ state?.status === 'running' ? 'true' : undefined }
		>
			<div className="eo-seo-checks__scores">
				<Score
					name={ __( 'SEO', 'editorialorbit' ) }
					band={ analysis.seo_score }
					value={ analysis.seo_score_value }
				/>
				<Score
					name={ __( 'Readability', 'editorialorbit' ) }
					band={ analysis.readability_score }
					value={ analysis.readability_score_value }
				/>
			</div>
			{ state?.status === 'error' && (
				<p className="eo-seo-checks__stale">
					{ __(
						'These results are from the last check.',
						'editorialorbit'
					) }{ ' ' }
					<Button
						size="sm"
						variant="tertiary"
						onClick={ state.retry }
					>
						{ __( 'Retry', 'editorialorbit' ) }
					</Button>
				</p>
			) }
			{ ! analysis.supported && (
				<Banner kind="info">
					{ __(
						'This language isn’t fully supported, so only the checks that work in every language run.',
						'editorialorbit'
					) }
				</Banner>
			) }
			{ ! analysis.keyphrase && (
				<p className="eo-seo-checks__empty">
					{ __(
						'Add a focus keyphrase to run the SEO checks.',
						'editorialorbit'
					) }
				</p>
			) }
			<CheckGroup
				title={ __( 'SEO checks', 'editorialorbit' ) }
				group="seo"
				checks={ seoChecks }
				onShow={ show }
			/>
			<CheckGroup
				title={ __( 'Readability checks', 'editorialorbit' ) }
				group="readability"
				checks={ readChecks }
				onShow={ show }
			/>
		</div>
	);
}
