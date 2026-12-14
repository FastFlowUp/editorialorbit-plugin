/**
 * "Only when…" rules on steps and reviewer rows (EO-WF-037, SCR-WF-20, M1-T117). A rule is
 * `{match: all|any, rules: [{field, key, op, value}]}` with up to 5 conditions (RuleShape on
 * the server); the choices come from `GET /workflows/rule-schema`. Pure helpers, so they're
 * tested without a browser.
 */
import { __, sprintf } from '@wordpress/i18n';

/** Most conditions in one rule (RuleShape::MAX_CONDITIONS). */
export const MAX_CONDITIONS = 5;

/** Most values in one "is any of" condition (RuleShape::MAX_VALUES). */
export const MAX_VALUES = 50;

/** Fields whose condition names a key (a label type or a custom field). */
const KEYED = [ 'label', 'field' ];

/** Fields whose values are IDs. */
const NUMERIC = [ 'category', 'campaign', 'site' ];

/** What each operator takes. */
const TAKES = { is: 'one', is_not: 'one', in: 'many', set: 'none' };

/**
 * A rule as the builder keeps it, or null for "always" (no rule, or no conditions).
 *
 * @param {any} value Stored or edited rule.
 * @return {Object|null} `{match, rules}` or null.
 */
export function ruleFromServer( value ) {
	if ( ! value || typeof value !== 'object' || Array.isArray( value ) ) {
		return null;
	}
	const rules = Array.isArray( value.rules ) ? value.rules : [];
	if ( ! rules.length ) {
		return null;
	}
	return {
		match: value.match === 'any' ? 'any' : 'all',
		rules: rules.map( ( rule ) => ( {
			field: String( rule?.field || '' ),
			key: rule?.key ?? null,
			op: String( rule?.op || 'is' ),
			value: Array.isArray( rule?.value )
				? [ ...rule.value ]
				: rule?.value ?? null,
		} ) ),
	};
}

/**
 * The rule for the server: null for "always"; IDs as numbers; no value for "is set".
 *
 * @param {Object|null} rule Rule.
 * @return {Object|null} Body.
 */
export function ruleToServer( rule ) {
	const clean = ruleFromServer( rule );
	if ( ! clean ) {
		return null;
	}
	const one = ( field, value ) =>
		NUMERIC.includes( field ) && value !== '' && ! isNaN( Number( value ) )
			? Number( value )
			: value;
	return {
		match: clean.match,
		rules: clean.rules.map( ( condition ) => {
			let value = null;
			if ( condition.op === 'in' ) {
				value = (
					Array.isArray( condition.value ) ? condition.value : []
				).map( ( item ) => one( condition.field, item ) );
			} else if ( condition.op !== 'set' ) {
				value = one( condition.field, condition.value );
			}
			return {
				field: condition.field,
				key: KEYED.includes( condition.field )
					? condition.key || null
					: null,
				op: condition.op,
				value,
			};
		} ),
	};
}

/**
 * The schema's fields as one list of choices: keyed fields become one choice per key
 * ("Label: Topic", "Custom field: Region"); fields that aren't available are left out.
 *
 * @param {Object|null} schema `GET /workflows/rule-schema`.
 * @return {Array<{id: string, field: string, key: string|null, label: string, subject: string, operators: string[], values: Array}>} Choices.
 */
export function fieldChoices( schema ) {
	const out = [];
	( schema?.fields || [] ).forEach( ( field ) => {
		if ( ! field.available ) {
			return;
		}
		const operators = Array.isArray( field.operators )
			? field.operators
			: Object.keys( TAKES );
		if ( field.keyed ) {
			( field.keys || [] ).forEach( ( key ) =>
				out.push( {
					id: `${ field.field }:${ key.key }`,
					field: field.field,
					key: key.key,
					label: sprintf(
						/* translators: 1: kind of field, e.g. "Label", 2: its name, e.g. "Topic". */
						__( '%1$s: %2$s', 'editorialorbit' ),
						field.label,
						key.label
					),
					subject: key.label,
					operators,
					values: valueList( key.values ),
				} )
			);
			return;
		}
		out.push( {
			id: field.field,
			field: field.field,
			key: null,
			label: field.label,
			subject: field.label,
			operators,
			values: valueList( field.values, field.field === 'campaign' ),
		} );
	} );
	return out;
}

/**
 * Values as `{value, label}` strings (campaigns indented by depth).
 *
 * @param {Array}   list   Schema values.
 * @param {boolean} indent Whether to indent by depth.
 * @return {Array<{value: string, label: string}>} Values.
 */
function valueList( list, indent = false ) {
	return ( Array.isArray( list ) ? list : [] ).map( ( item ) => ( {
		value: String( item.value ),
		label:
			( indent && item.depth ? '— '.repeat( item.depth ) : '' ) +
			String( item.label ),
	} ) );
}

/**
 * The choice a condition uses (also for something that was deleted: then a stand-in that
 * says so).
 *
 * @param {Object} condition Condition.
 * @param {Array}  choices   fieldChoices().
 * @return {Object} Choice.
 */
export function choiceOf( condition, choices ) {
	const id = KEYED.includes( condition.field )
		? `${ condition.field }:${ condition.key }`
		: condition.field;
	return (
		choices.find( ( choice ) => choice.id === id ) || {
			id,
			field: condition.field,
			key: condition.key,
			label: sprintf(
				/* translators: %s: key or field that no longer exists. */
				__( '%s (deleted)', 'editorialorbit' ),
				condition.key || condition.field
			),
			subject: condition.key || condition.field,
			operators: Object.keys( TAKES ),
			values: [],
			gone: true,
		}
	);
}

/**
 * Operator words in the UI. "Where to publish" reads "includes".
 *
 * @param {string} op    Operator.
 * @param {string} field Field.
 * @return {string} Words.
 */
export function opLabel( op, field ) {
	if ( field === 'site' ) {
		return (
			{
				is: __( 'includes', 'editorialorbit' ),
				is_not: __( 'doesn’t include', 'editorialorbit' ),
				in: __( 'includes any of', 'editorialorbit' ),
				set: __( 'is set', 'editorialorbit' ),
			}[ op ] || op
		);
	}
	return (
		{
			is: __( 'is', 'editorialorbit' ),
			is_not: __( 'is not', 'editorialorbit' ),
			in: __( 'is any of', 'editorialorbit' ),
			set: __( 'is set', 'editorialorbit' ),
		}[ op ] || op
	);
}

/**
 * What an operator takes: `one`, `many` or `none`.
 *
 * @param {string} op Operator.
 * @return {string} Kind.
 */
export function opTakes( op ) {
	return TAKES[ op ] || 'one';
}

/**
 * A value's name ("Pricing"), or the value itself.
 *
 * @param {Object} choice Choice.
 * @param {any}    value  Value.
 * @return {string} Name.
 */
function valueName( choice, value ) {
	const found = choice.values.find(
		( item ) => item.value === String( value )
	);
	return found ? found.label.replace( /^(— )+/, '' ) : String( value ?? '' );
}

/**
 * A condition's value names.
 *
 * @param {Object} condition Condition.
 * @param {Object} choice    Choice.
 * @return {string[]} Names.
 */
function valueNames( condition, choice ) {
	if ( condition.op === 'set' ) {
		return [];
	}
	let list = [ condition.value ];
	if ( condition.op === 'in' ) {
		list = Array.isArray( condition.value ) ? condition.value : [];
	}
	return list.map( ( value ) => valueName( choice, value ) );
}

/**
 * One condition in words: "Topic is Pricing".
 *
 * @param {Object} condition Condition.
 * @param {Array}  choices   fieldChoices().
 * @return {string} Words.
 */
export function conditionText( condition, choices ) {
	const choice = choiceOf( condition, choices );
	const names = valueNames( condition, choice );
	return [
		choice.subject,
		opLabel( condition.op, condition.field ),
		names.join( ', ' ),
	]
		.filter( Boolean )
		.join( ' ' );
}

/**
 * The rule as one plain sentence: "Only when Topic is Pricing", "Only when Topic is Pricing
 * or Category is News".
 *
 * @param {Object|null} rule    Rule.
 * @param {Array}       choices fieldChoices().
 * @return {string} Sentence, or '' without a rule.
 */
export function ruleSentence( rule, choices ) {
	const clean = ruleFromServer( rule );
	if ( ! clean ) {
		return '';
	}
	const joiner =
		clean.match === 'any'
			? __( 'or', 'editorialorbit' )
			: __( 'and', 'editorialorbit' );
	return sprintf(
		/* translators: %s: the conditions, e.g. "Topic is Pricing". */
		__( 'Only when %s', 'editorialorbit' ),
		clean.rules
			.map( ( condition ) => conditionText( condition, choices ) )
			.join( ` ${ joiner } ` )
	);
}

/**
 * Why a task that doesn't match was skipped, as the Steps panel says it: "Topic isn't
 * Pricing" (the first condition for "all of", every one for "any of"). The server writes the
 * real reason (ConditionEvaluator); this is the preview's example.
 *
 * @param {Object|null} rule    Rule.
 * @param {Array}       choices fieldChoices().
 * @return {string} Reason.
 */
export function mismatchText( rule, choices ) {
	const clean = ruleFromServer( rule );
	if ( ! clean ) {
		return '';
	}
	const parts = (
		clean.match === 'any' ? clean.rules : [ clean.rules[ 0 ] ]
	).map( ( condition ) => {
		const choice = choiceOf( condition, choices );
		if ( condition.op === 'set' ) {
			return sprintf(
				/* translators: %s: what the condition checks, e.g. "Topic". */
				__( '%s isn’t set', 'editorialorbit' ),
				choice.subject
			);
		}
		const names = valueNames( condition, choice ).join( ', ' );
		switch ( condition.op ) {
			case 'in':
				return sprintf(
					/* translators: 1: what the condition checks, 2: the values. */
					__( '%1$s isn’t any of %2$s', 'editorialorbit' ),
					choice.subject,
					names
				);
			case 'is_not':
				return sprintf(
					/* translators: 1: what the condition checks, 2: the value. */
					__( '%1$s is %2$s', 'editorialorbit' ),
					choice.subject,
					names
				);
		}
		return sprintf(
			/* translators: 1: what the condition checks, 2: the value. */
			__( '%1$s isn’t %2$s', 'editorialorbit' ),
			choice.subject,
			names
		);
	} );
	/* translators: joins two reasons: "Topic isn't Pricing and Category isn't News". */
	return parts.join( ` ${ __( 'and', 'editorialorbit' ) } ` );
}

/**
 * A new condition on the first field the schema offers.
 *
 * @param {Array} choices fieldChoices().
 * @return {Object} Condition.
 */
export function blankCondition( choices ) {
	const first = choices[ 0 ];
	return {
		field: first?.field || 'label',
		key: first?.key ?? null,
		op: 'is',
		value: null,
	};
}

/**
 * The condition after choosing another field: keeps the operator when the field allows it and
 * clears the value.
 *
 * @param {Object} condition Condition.
 * @param {Object} choice    New choice.
 * @return {Object} Condition.
 */
export function changeField( condition, choice ) {
	return {
		field: choice.field,
		key: choice.key,
		op: choice.operators.includes( condition.op )
			? condition.op
			: choice.operators[ 0 ],
		value: null,
	};
}

/**
 * The condition after choosing another operator: a single value becomes a list for "is any
 * of" and back; "is set" has no value.
 *
 * @param {Object} condition Condition.
 * @param {string} op        Operator.
 * @return {Object} Condition.
 */
export function changeOp( condition, op ) {
	let value = condition.value;
	if ( op === 'set' ) {
		value = null;
	} else if ( op === 'in' ) {
		if ( ! Array.isArray( value ) ) {
			value = value === null || value === '' ? [] : [ value ];
		}
	} else if ( Array.isArray( value ) ) {
		value = value.length ? value[ 0 ] : null;
	}
	return { ...condition, op, value };
}

/**
 * What's wrong with each condition, by index (empty when the rule can be saved).
 *
 * @param {Object|null} rule Rule.
 * @return {Object<number, string>} Index => message.
 */
export function conditionProblems( rule ) {
	const out = {};
	( rule?.rules || [] ).forEach( ( condition, index ) => {
		const takes = opTakes( condition.op );
		if ( KEYED.includes( condition.field ) && ! condition.key ) {
			out[ index ] = __(
				'Choose what this condition checks.',
				'editorialorbit'
			);
		} else if (
			takes === 'many' &&
			( ! Array.isArray( condition.value ) || ! condition.value.length )
		) {
			out[ index ] = __( 'Choose at least one value.', 'editorialorbit' );
		} else if ( takes === 'many' && condition.value.length > MAX_VALUES ) {
			out[ index ] = sprintf(
				/* translators: %d: most values in one condition. */
				__( 'Choose up to %d values.', 'editorialorbit' ),
				MAX_VALUES
			);
		} else if (
			takes === 'one' &&
			( condition.value === null ||
				condition.value === undefined ||
				String( condition.value ).trim() === '' )
		) {
			out[ index ] = __( 'Choose a value.', 'editorialorbit' );
		}
	} );
	return out;
}

/**
 * What's wrong with a whole rule as the server says it, or ''.
 *
 * @param {Object|null} rule Rule.
 * @return {string} Message.
 */
export function ruleProblem( rule ) {
	const clean = ruleFromServer( rule );
	if ( ! clean ) {
		return '';
	}
	if ( clean.rules.length > MAX_CONDITIONS ) {
		return sprintf(
			/* translators: %d: most conditions in one rule. */
			__( 'A rule can have up to %d conditions.', 'editorialorbit' ),
			MAX_CONDITIONS
		);
	}
	return Object.keys( conditionProblems( clean ) ).length
		? __(
				'Each condition needs a field, an operator and a value.',
				'editorialorbit'
		  )
		: '';
}

/**
 * Whether an approval step asks for approval on every task (WorkflowValidator::
 * approves_every_task): no rule of its own, and no reviewer rows or one without a rule.
 *
 * @param {Object} step Draft step.
 * @return {boolean} Whether it does.
 */
export function approvesEveryTask( step ) {
	if ( ! step.is_approval || ruleFromServer( step.condition ) ) {
		return false;
	}
	const rows = step.reviewers || [];
	return (
		! rows.length ||
		rows.some( ( row ) => ! ruleFromServer( row.condition ) )
	);
}

/**
 * The rule-schema warnings for one workflow, by step key and reviewer key.
 *
 * @param {Array}  problems   `problems[]` from the rule schema.
 * @param {number} workflowId Workflow.
 * @return {Array} This workflow's problems.
 */
export function problemsFor( problems, workflowId ) {
	return ( Array.isArray( problems ) ? problems : [] ).filter(
		( problem ) => Number( problem.workflow_id ) === Number( workflowId )
	);
}

/**
 * The warning for a step's own rule (reviewer null) or one reviewer row, or ''.
 *
 * @param {Array}       problems problemsFor().
 * @param {string}      stepKey  Step key.
 * @param {string|null} reviewer Reviewer key, null for the step's own rule.
 * @return {string} Message.
 */
export function problemMessage( problems, stepKey, reviewer = null ) {
	if ( ! stepKey ) {
		return '';
	}
	const found = problems.find(
		( problem ) =>
			problem.step_key === stepKey &&
			( problem.reviewer_key ?? null ) === ( reviewer || null )
	);
	return found ? String( found.message || '' ) : '';
}

/**
 * The "How it looks on a task" example for an approval step: each reviewer row (or the
 * step's people) with a state. Rows with a rule show what a task that doesn't match sees.
 *
 * @param {Object} step    Draft step.
 * @param {Array}  choices fieldChoices().
 * @return {{rows: Array<{name: string, state: string, reason: string}>, stepReason: string}} Example.
 */
export function previewRows( step, choices ) {
	const rows = step.reviewers || [];
	const list = rows.length
		? rows.map( ( row ) => ( {
				name: row.assignee?.name
					? sprintf(
							/* translators: 1: reviewer name, e.g. "Legal", 2: who reviews. */
							__( '%1$s · %2$s', 'editorialorbit' ),
							row.name || __( 'Reviewer', 'editorialorbit' ),
							row.assignee.name
					  )
					: row.name || __( 'Reviewer', 'editorialorbit' ),
				rule: ruleFromServer( row.condition ),
				label: row.name || __( 'Reviewer', 'editorialorbit' ),
		  } ) )
		: ( step.assignees || [] ).map( ( assignee ) => ( {
				name: assignee.name || __( 'Approver', 'editorialorbit' ),
				rule: null,
				label: assignee.name || '',
		  } ) );

	let approvedOne = false;
	return {
		rows: list.map( ( row ) => {
			if ( row.rule ) {
				return {
					name: row.label,
					state: 'not_needed',
					reason: sprintf(
						/* translators: 1: reviewer name, 2: why, e.g. "Topic isn't Pricing". */
						__(
							'%1$s: rule didn’t match, %2$s.',
							'editorialorbit'
						),
						row.label,
						mismatchText( row.rule, choices )
					),
				};
			}
			// One approved row, the rest waiting, like a review halfway through.
			const state =
				! approvedOne && list.length > 1 ? 'approved' : 'waiting';
			approvedOne = approvedOne || state === 'approved';
			return { name: row.name, state, reason: '' };
		} ),
		stepReason: ruleFromServer( step.condition )
			? sprintf(
					/* translators: %s: why, e.g. "Topic isn't Pricing". */
					__(
						'Skipped when the task doesn’t match. Rule didn’t match: %s.',
						'editorialorbit'
					),
					mismatchText( step.condition, choices )
			  )
			: '',
	};
}
