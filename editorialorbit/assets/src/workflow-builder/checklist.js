/**
 * The builder's checklist rules (EO-WF-015, M1-T45): stored on the workflow version as
 * `settings.checklist` = `[{rule, mode: blocking|advisory, when: before_approval|before_publish,
 * args}]` (data-model.md §3.5). Pure helpers, so they're tested without a browser.
 */
import { __, sprintf } from '@wordpress/i18n';

let next = 0;

/**
 * The rules the server offers (`editorialOrbitPro.workflowBuilder.checklist`).
 *
 * @return {{rules: Object[], labelTypes: Object[], fields: Object[], max: number}} Data.
 */
export function checklistData() {
	const data = window.editorialOrbitPro?.workflowBuilder?.checklist || {};
	return {
		rules: Array.isArray( data.rules ) ? data.rules : [],
		labelTypes: Array.isArray( data.labelTypes ) ? data.labelTypes : [],
		fields: Array.isArray( data.fields ) ? data.fields : [],
		max: Number( data.max ) || 30,
	};
}

/**
 * Stored rules → draft rows (with a `uid` for React keys).
 *
 * @param {any} value `settings.checklist`.
 * @return {Object[]} Rows.
 */
export function checklistFromServer( value ) {
	return ( Array.isArray( value ) ? value : [] )
		.filter( ( item ) => item && typeof item.rule === 'string' )
		.map( ( item ) => ( {
			uid: `rule-${ ++next }`,
			rule: item.rule,
			mode: item.mode === 'advisory' ? 'advisory' : 'blocking',
			when:
				item.when === 'before_publish'
					? 'before_publish'
					: 'before_approval',
			args:
				item.args &&
				typeof item.args === 'object' &&
				! Array.isArray( item.args )
					? { ...item.args }
					: {},
		} ) );
}

/**
 * Draft rows → what `PUT /workflows/{id}` takes.
 *
 * @param {Object[]} rows Rows.
 * @return {Object[]} Stored rules.
 */
export function checklistToServer( rows ) {
	return ( rows || [] ).map( ( { rule, mode, when, args } ) => ( {
		rule,
		mode,
		when,
		args: cleanArgs( args ),
	} ) );
}

/**
 * Leave out empty numbers and empty lists.
 *
 * @param {Object} args Arguments.
 * @return {Object} Arguments.
 */
function cleanArgs( args ) {
	const out = {};
	Object.entries( args || {} ).forEach( ( [ key, value ] ) => {
		if ( value === '' || value === null || value === undefined ) {
			return;
		}
		if ( Array.isArray( value ) && ! value.length ) {
			return;
		}
		out[ key ] = value;
	} );
	return out;
}

/**
 * A new row for a rule: blocking, before approval; the word count starts at 300.
 *
 * @param {Object} rule Catalogue entry (`key`, `args`).
 * @return {Object} Row.
 */
export function newRule( rule ) {
	const args = {};
	if ( rule.args === 'range' ) {
		args.min = 300;
	}
	if ( rule.args === 'score' ) {
		args.min = 50;
	}
	return {
		uid: `rule-${ ++next }`,
		rule: rule.key,
		mode: 'blocking',
		when: 'before_approval',
		args,
	};
}

/**
 * What's wrong with a row before it's saved, or ''.
 *
 * @param {Object} row     Row.
 * @param {Object} catalog Catalogue entry.
 * @return {string} Message.
 */
export function ruleProblem( row, catalog ) {
	const args = row.args || {};
	if ( catalog?.args === 'range' ) {
		const min = args.min === '' || args.min === undefined ? null : args.min;
		const max = args.max === '' || args.max === undefined ? null : args.max;
		if ( min === null && max === null ) {
			return __(
				'Set the fewest words, the most words, or both.',
				'editorialorbit'
			);
		}
		if ( min !== null && max !== null && Number( min ) > Number( max ) ) {
			return __(
				'The fewest words must be less than the most words.',
				'editorialorbit'
			);
		}
	}
	if ( catalog?.args === 'score' ) {
		const min = Number( args.min );
		if (
			args.min === '' ||
			args.min === undefined ||
			! Number.isInteger( min ) ||
			min < 0 ||
			min > 100
		) {
			return __( 'Use a whole number from 0 to 100.', 'editorialorbit' );
		}
	}
	if ( catalog?.args === 'label_types' && ! args.types?.length ) {
		return __( 'Choose at least one label type.', 'editorialorbit' );
	}
	if ( catalog?.args === 'fields' && ! args.fields?.length ) {
		return __( 'Choose at least one field.', 'editorialorbit' );
	}
	return '';
}

/**
 * Problems by row uid.
 *
 * @param {Object[]} rows  Rows.
 * @param {Object[]} rules Catalogue.
 * @return {Object} uid → message.
 */
export function checklistProblems( rows, rules ) {
	const out = {};
	( rows || [] ).forEach( ( row ) => {
		const problem = ruleProblem(
			row,
			rules.find( ( rule ) => rule.key === row.rule )
		);
		if ( problem ) {
			out[ row.uid ] = problem;
		}
	} );
	return out;
}

/**
 * A row's line in plain words ("At least 300 words · Blocking · Before approval").
 *
 * @param {Object} row     Row.
 * @param {Object} catalog Catalogue entry (`name`).
 * @return {string} Line.
 */
export function ruleSummary( row, catalog ) {
	const parts = [ catalog?.name || row.rule ];
	if ( catalog?.args === 'range' ) {
		const { min, max } = row.args || {};
		if (
			min !== undefined &&
			min !== '' &&
			max !== undefined &&
			max !== ''
		) {
			parts[ 0 ] = sprintf(
				/* translators: 1: fewest words, 2: most words. */
				__( 'Between %1$d and %2$d words', 'editorialorbit' ),
				Number( min ),
				Number( max )
			);
		} else if ( min !== undefined && min !== '' ) {
			parts[ 0 ] = sprintf(
				/* translators: %d: fewest words. */
				__( 'At least %d words', 'editorialorbit' ),
				Number( min )
			);
		} else if ( max !== undefined && max !== '' ) {
			parts[ 0 ] = sprintf(
				/* translators: %d: most words. */
				__( 'Up to %d words', 'editorialorbit' ),
				Number( max )
			);
		}
	}
	if (
		catalog?.args === 'score' &&
		row.args?.min !== undefined &&
		row.args?.min !== ''
	) {
		parts[ 0 ] = sprintf(
			/* translators: %d: lowest score, 0–100. */
			__( 'AI search readiness at least %d', 'editorialorbit' ),
			Number( row.args.min )
		);
	}
	return parts[ 0 ];
}
