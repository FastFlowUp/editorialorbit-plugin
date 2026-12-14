/**
 * Pure helpers for the vertical builder (SCR-WF-01; EO-WF-008, EO-WF-021; M1-T41): the
 * draft model, reordering, the body for `PUT /workflows/{id}` and the checks the server
 * repeats (WorkflowValidator).
 */
import { checklistToServer } from './checklist';
import {
	copyReviewers,
	reviewerAssignees,
	reviewerProblem,
	reviewersFromServer,
	reviewersToServer,
} from './reviewers';
import {
	approvesEveryTask,
	ruleFromServer,
	ruleProblem,
	ruleToServer,
} from './rules';

/** The Approver role key (the default workflow's approval step). */
export const APPROVER_ROLE = 'eorb_approver';

/** Due modes (data-model.md §3.6). */
export const DUE_AFTER_START = 'after_start';
export const DUE_BEFORE_PLANNED = 'before_planned';

/** Days late before the escalation people hear, when a step doesn't say (data-model.md §3.6). */
export const DEFAULT_ESCALATION_DAYS = 1;

let uidCounter = 0;

/**
 * A key for a step that lives only in the browser (server IDs change with every version).
 *
 * @return {string} Key.
 */
export function newUid() {
	uidCounter += 1;
	return `s${ uidCounter }`;
}

/**
 * The draft step from a `GET /workflows/{id}` step.
 *
 * @param {Object} step Server step.
 * @return {Object} Draft step.
 */
export function fromServer( step ) {
	return {
		uid: newUid(),
		step_key: step.step_key || '',
		name: step.name || '',
		description: step.description || '',
		assignees: ( step.assignees || [] ).map( ( item ) => ( { ...item } ) ),
		assignee_locked: Boolean( step.assignee_locked ),
		actions: [ ...( step.actions || [] ) ],
		required_fields:
			step.required_fields &&
			typeof step.required_fields === 'object' &&
			! Array.isArray( step.required_fields )
				? step.required_fields
				: {},
		is_approval: Boolean( step.is_approval ),
		due_offset_days:
			step.due_offset_days === null || step.due_offset_days === undefined
				? null
				: Number( step.due_offset_days ),
		due_mode:
			step.due_mode === DUE_BEFORE_PLANNED
				? DUE_BEFORE_PLANNED
				: DUE_AFTER_START,
		escalate_to: ( step.escalate_to || [] ).map( ( item ) => ( {
			...item,
		} ) ),
		escalation_delay_days:
			step.escalation_delay_days === null ||
			step.escalation_delay_days === undefined
				? DEFAULT_ESCALATION_DAYS
				: Number( step.escalation_delay_days ),
		require_skip_comment: Boolean( step.require_skip_comment ),
		reviewers: step.is_approval
			? reviewersFromServer( step.reviewers )
			: [],
		review_mode: step.review_mode === 'any' ? 'any' : 'all',
		min_distinct_approvers:
			Number( step.min_distinct_approvers ) === 2 ? 2 : 1,
		condition: ruleFromServer( step.condition ),
	};
}

/**
 * A step body for the server (no browser keys, assignees without display names).
 *
 * @param {Object} step Draft step.
 * @return {Object} Body.
 */
export function toServer( step ) {
	const rows = step.is_approval ? step.reviewers || [] : [];
	const body = {
		name: step.name.trim(),
		description: step.description,
		// With reviewer rows the server makes the assignees from them; send the same.
		assignees: ( rows.length
			? reviewerAssignees( rows )
			: step.assignees
		).map( ( { type, value } ) =>
			value === undefined || value === null ? { type } : { type, value }
		),
		assignee_locked: step.assignee_locked,
		actions: step.actions,
		required_fields: step.required_fields,
		is_approval: step.is_approval,
		due_offset_days: step.due_offset_days,
		due_mode: step.due_mode,
		escalate_to: ( step.escalate_to || [] ).map( ( { type, value } ) => ( {
			type,
			value,
		} ) ),
		escalation_delay_days: step.escalation_delay_days,
		require_skip_comment: step.require_skip_comment,
		reviewers: reviewersToServer( rows ),
		review_mode: step.review_mode === 'any' ? 'any' : 'all',
		min_distinct_approvers:
			rows.length >= 2 && Number( step.min_distinct_approvers ) === 2
				? 2
				: 1,
		condition: ruleToServer( step.condition ),
	};
	if ( step.step_key ) {
		body.step_key = step.step_key;
	}
	return body;
}

/**
 * A new step of a kind.
 *
 * @param {'work'|'approval'} kind   Step kind.
 * @param {Object}            labels `{ work, approval, author, approver }` display words.
 * @return {Object} Draft step.
 */
export function blankStep( kind, labels ) {
	const approval = kind === 'approval';
	return {
		uid: newUid(),
		step_key: '',
		name: approval ? labels.approval : labels.work,
		description: '',
		assignees: approval
			? [ { type: 'role', value: APPROVER_ROLE, name: labels.approver } ]
			: [ { type: 'author', name: labels.author } ],
		assignee_locked: false,
		actions: approval ? [ 'approve' ] : [ 'writeEditContent' ],
		required_fields: {},
		is_approval: approval,
		due_offset_days: null,
		due_mode: DUE_AFTER_START,
		escalate_to: [],
		escalation_delay_days: DEFAULT_ESCALATION_DAYS,
		require_skip_comment: false,
		reviewers: [],
		review_mode: 'all',
		min_distinct_approvers: 1,
		condition: null,
	};
}

/**
 * A copy of a step with a new key (the server gives it its own `step_key`).
 *
 * @param {Object} step Step.
 * @param {string} name Name of the copy, e.g. "Edit (copy)".
 * @return {Object} Copy.
 */
export function copyStep( step, name ) {
	return {
		...step,
		uid: newUid(),
		step_key: '',
		name: name.slice( 0, 100 ),
		assignees: step.assignees.map( ( item ) => ( { ...item } ) ),
		escalate_to: ( step.escalate_to || [] ).map( ( item ) => ( {
			...item,
		} ) ),
		actions: [ ...step.actions ],
		reviewers: copyReviewers( step.reviewers ),
	};
}

/**
 * Move an item to a new index.
 *
 * @param {Array}  list Items.
 * @param {number} from Index.
 * @param {number} to   Index (clamped).
 * @return {Array} New list (the same list when nothing moves).
 */
export function moveItem( list, from, to ) {
	const target = Math.max( 0, Math.min( list.length - 1, to ) );
	if ( from === target || from < 0 || from >= list.length ) {
		return list;
	}
	const next = [ ...list ];
	const [ item ] = next.splice( from, 1 );
	next.splice( target, 0, item );
	return next;
}

/**
 * Insert an item at an index.
 *
 * @param {Array}  list  Items.
 * @param {number} index Position.
 * @param {*}      item  Item.
 * @return {Array} New list.
 */
export function insertAt( list, index, item ) {
	const next = [ ...list ];
	next.splice( Math.max( 0, Math.min( list.length, index ) ), 0, item );
	return next;
}

/**
 * Switch a step between work and approval: an approval step can't go to the task's author
 * (WF rule 6) and lists Approve; a work step doesn't.
 *
 * @param {Object}  step     Step.
 * @param {boolean} approval Whether it approves.
 * @param {Object}  labels   `{ approver }`.
 * @return {Object} Step.
 */
export function setApproval( step, approval, labels ) {
	if ( step.is_approval === approval ) {
		return step;
	}
	let assignees = step.assignees;
	let actions = step.actions;
	if ( approval ) {
		assignees = assignees.filter( ( item ) => item.type !== 'author' );
		if ( ! assignees.length ) {
			assignees = [
				{ type: 'role', value: APPROVER_ROLE, name: labels.approver },
			];
		}
		actions = actions.includes( 'approve' )
			? actions
			: [ ...actions, 'approve' ];
	} else {
		actions = actions.filter( ( key ) => key !== 'approve' );
		// A work step has no reviewer rows: keep who they were as its people.
		if ( step.reviewers?.length ) {
			assignees = reviewerAssignees( step.reviewers ).filter(
				( item ) => item.type !== 'role'
			);
		}
	}
	return {
		...step,
		is_approval: approval,
		assignees,
		actions,
		reviewers: approval ? step.reviewers || [] : [],
		min_distinct_approvers: approval ? step.min_distinct_approvers : 1,
	};
}

/**
 * The checks the server makes again, so mistakes show before saving.
 *
 * @param {string} name     Set name.
 * @param {Array}  steps    Draft steps.
 * @param {Object} messages Words: `{ name, stepName, stepNameLong, who, approves, needsApproval, needsUnruledApproval, firstStepRule, tooMany }`.
 * @param {number} maxSteps Most steps.
 * @return {{name?: string, banner?: string, steps: Object<string, Object<string, string>>}} Errors.
 */
export function checkDraft( name, steps, messages, maxSteps = 20 ) {
	const errors = { steps: {} };
	if ( ! name.trim() || name.trim().length > 100 ) {
		errors.name = messages.name;
	}
	steps.forEach( ( step, index ) => {
		const own = {};
		if ( ! step.name.trim() ) {
			own.name = messages.stepName;
		} else if ( step.name.trim().length > 100 ) {
			own.name = messages.stepNameLong;
		}
		const reviewers = step.is_approval ? reviewerProblem( step ) : '';
		if ( reviewers ) {
			own.reviewers = reviewers;
		} else if ( ! step.reviewers?.length && ! step.assignees.length ) {
			own.assignees = step.is_approval ? messages.approves : messages.who;
		}
		// "Only when…" (EO-WF-037): the run always starts on the first step (R239).
		const stepRule = ruleProblem( step.condition );
		if ( stepRule ) {
			own.condition = stepRule;
		} else if ( index === 0 && ruleFromServer( step.condition ) ) {
			own.condition = messages.firstStepRule;
		}
		const rowRule = step.is_approval
			? ( step.reviewers || [] )
					.map( ( row ) => ruleProblem( row.condition ) )
					.find( Boolean )
			: '';
		if ( rowRule && ! own.reviewers ) {
			own.reviewers = rowRule;
		}
		if ( Object.keys( own ).length ) {
			errors.steps[ step.uid ] = own;
		}
	} );
	if ( steps.length > maxSteps ) {
		errors.banner = messages.tooMany;
	} else if ( ! steps.some( ( step ) => step.is_approval ) ) {
		errors.banner = messages.needsApproval;
	} else if ( ! steps.some( approvesEveryTask ) ) {
		errors.banner = messages.needsUnruledApproval;
	}
	return errors;
}

/**
 * Whether a checkDraft() result has anything to fix.
 *
 * @param {Object} errors Errors.
 * @return {boolean} Whether there are errors.
 */
export function hasErrors( errors ) {
	return Boolean(
		errors.name || errors.banner || Object.keys( errors.steps || {} ).length
	);
}

/**
 * Server field errors (`data.steps` by index, `data.params.name`) keyed by draft step.
 *
 * @param {any}   error What apiFetch rejected with.
 * @param {Array} steps Draft steps that were sent, in order.
 * @return {{name?: string, steps: Object}} Errors.
 */
export function serverErrors( error, steps ) {
	const result = { steps: {} };
	const byIndex = error?.data?.steps;
	if ( byIndex && typeof byIndex === 'object' ) {
		Object.entries( byIndex ).forEach( ( [ index, fields ] ) => {
			const step = steps[ Number( index ) ];
			if ( step && fields && typeof fields === 'object' ) {
				result.steps[ step.uid ] = { ...fields };
			}
		} );
	}
	if ( error?.data?.params?.name ) {
		result.name = String( error.data.params.name );
	}
	if ( error?.data?.params?.assignees && steps.length ) {
		// The free controller names only the field; mark the first approval step.
		const step = steps.find( ( item ) => item.is_approval ) || steps[ 0 ];
		result.steps[ step.uid ] = {
			...( result.steps[ step.uid ] || {} ),
			assignees: String( error.data.params.assignees ),
		};
	}
	return result;
}

/**
 * Whether two drafts hold the same set.
 *
 * @param {Object} a `{ name, steps }`.
 * @param {Object} b `{ name, steps }`.
 * @return {boolean} Same.
 */
export function sameDraft( a, b ) {
	if ( ! a || ! b ) {
		return a === b;
	}
	return (
		a.name === b.name &&
		a.resetOnEdit === b.resetOnEdit &&
		Boolean( a.businessDays ) === Boolean( b.businessDays ) &&
		JSON.stringify( checklistToServer( a.checklist ) ) ===
			JSON.stringify( checklistToServer( b.checklist ) ) &&
		JSON.stringify( [ ...( a.postTypes || [] ) ].sort() ) ===
			JSON.stringify( [ ...( b.postTypes || [] ) ].sort() ) &&
		JSON.stringify( a.steps.map( toServer ) ) ===
			JSON.stringify( b.steps.map( toServer ) )
	);
}

const SKIPPED_TYPES = new Set( [ 'attachment', 'nav_menu_item' ] );

/**
 * Content types that can go through steps (from `GET /wp/v2/types?context=edit`), plus any
 * type the set already has, Posts and Pages first (EO-WF-014).
 *
 * @param {Object}   types WordPress types, keyed by slug.
 * @param {string[]} keep  Types the set already has.
 * @return {Array<{slug: string, label: string}>} Rows.
 */
export function typeOptions( types, keep = [] ) {
	const rows = [];
	const seen = new Set();
	const list = types && typeof types === 'object' ? types : {};
	for ( const [ slug, type ] of Object.entries( list ) ) {
		if ( SKIPPED_TYPES.has( slug ) || slug.startsWith( 'wp_' ) ) {
			continue;
		}
		rows.push( { slug, label: String( type?.name || slug ) } );
		seen.add( slug );
	}
	for ( const slug of keep ) {
		if ( ! seen.has( slug ) ) {
			rows.push( { slug, label: slug } );
		}
	}
	const rank = ( slug ) => {
		const index = [ 'post', 'page' ].indexOf( slug );
		return index < 0 ? 2 : index;
	};
	return rows.sort(
		( a, b ) =>
			rank( a.slug ) - rank( b.slug ) || a.label.localeCompare( b.label )
	);
}

/**
 * The `PUT /settings/workflows` values that give a set exactly these content types. A type
 * added starts going through steps with this set; a type removed goes back to the default set
 * (the default set's own types can't be removed here).
 *
 * @param {number}   id        This set.
 * @param {number}   defaultId The default set.
 * @param {string[]} before    The set's types now.
 * @param {string[]} after     The types chosen.
 * @param {Object}   values    Current `eorb_settings_workflows` values.
 * @return {{gated_post_types: string[], post_type_workflows: Object}} Values to save.
 */
export function typesChange( id, defaultId, before, after, values ) {
	const gated = Array.isArray( values?.gated_post_types )
		? [ ...values.gated_post_types ]
		: [];
	const stored = values?.post_type_workflows;
	const map =
		stored && typeof stored === 'object' && ! Array.isArray( stored )
			? { ...stored }
			: {};
	const isDefault = Number( id ) === Number( defaultId );

	for ( const slug of after ) {
		if ( ! gated.includes( slug ) ) {
			gated.push( slug );
		}
		if ( isDefault ) {
			delete map[ slug ];
		} else {
			map[ slug ] = Number( id );
		}
	}
	for ( const slug of before ) {
		if ( ! after.includes( slug ) && ! isDefault ) {
			delete map[ slug ];
		}
	}
	return { gated_post_types: gated, post_type_workflows: map };
}

/**
 * Initials for an avatar-like chip.
 *
 * @param {string} name Name.
 * @return {string} Up to two letters.
 */
export function initials( name ) {
	return String( name || '' )
		.split( /\s+/ )
		.filter( Boolean )
		.slice( 0, 2 )
		.map( ( word ) => word[ 0 ].toUpperCase() )
		.join( '' );
}
