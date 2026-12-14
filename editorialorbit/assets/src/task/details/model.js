/**
 * The Details tab's rules (M1-T71, EO-PLAN-034, EO-WF-020, EO-SET-007), kept free of React
 * so they are easy to test.
 *
 * Rows are the task's label types and its custom fields. Each row has a
 * key: `label:{type slug}` or `field:{field key}`, the keys `eorb_field_order` and
 * `eorb_task_page_prefs.field_order` store.
 */

/** Text-like custom field types, the ones with a character limit. */
export const TEXT_TYPES = [ 'text', 'textarea', 'url' ];

/**
 * The row key of a label type or a custom field.
 *
 * @param {'label'|'field'} kind Kind.
 * @param {string}          key  Label type slug or field key.
 * @return {string} Row key.
 */
export function rowKey( kind, key ) {
	return `${ kind }:${ key }`;
}

/**
 * The DOM id of a row, so a link from a refusal (`missing[]`) can point at it.
 *
 * @param {string} key Row key.
 * @return {string} Element id.
 */
export function rowId( key ) {
	return `eo-detail-${ String( key ).replace( ':', '-' ) }`;
}

/**
 * The current step's required labels and fields (`run.steps[].required_fields`, EO-WF-020).
 *
 * @param {Object} task Task with `run` (`include[]=run`).
 * @return {{name: string, isApproval: boolean, keys: Set<string>}} Step and required row keys.
 */
export function stepRequired( task ) {
	const run = task?.run;
	const steps = Array.isArray( run?.steps ) ? run.steps : [];
	const currentId = run?.current_step_id ?? run?.current_step?.id;
	const step = steps.find( ( item ) => item.id === currentId );
	const keys = new Set();
	const required = step?.required_fields || {};
	( Array.isArray( required.labels ) ? required.labels : [] ).forEach(
		( slug ) => keys.add( rowKey( 'label', slug ) )
	);
	( Array.isArray( required.fields ) ? required.fields : [] ).forEach(
		( key ) => keys.add( rowKey( 'field', key ) )
	);
	return {
		name: step?.name || '',
		isApproval: Boolean( step?.is_approval ),
		keys,
	};
}

/**
 * Whether a label type applies to tasks of a post type. Types without object types apply
 * everywhere; `task` and the post type itself both count.
 *
 * @param {Object} type     Label type from `GET /label-types`.
 * @param {string} postType Task post type.
 * @return {boolean} Applies.
 */
export function labelTypeApplies( type, postType ) {
	const types = Array.isArray( type?.object_types ) ? type.object_types : [];
	return (
		! types.length || types.includes( 'task' ) || types.includes( postType )
	);
}

/**
 * Whether a custom field applies to tasks of a post type (active, targeted at it).
 *
 * @param {Object} field    Field from `GET /fields`.
 * @param {string} postType Task post type.
 * @return {boolean} Applies.
 */
export function fieldApplies( field, postType ) {
	const types = field?.targets?.post_types;
	return (
		field?.is_active !== false &&
		Array.isArray( types ) &&
		types.includes( postType )
	);
}

/**
 * The tab's rows in their default order: label types, then custom fields by position.
 *
 * @param {Object}   input
 * @param {Object[]} input.labelTypes `GET /label-types`.
 * @param {Object[]} input.terms      `GET /tasks/filters` `label_types[{slug, terms[]}]`.
 * @param {Object[]} input.fields     `GET /fields`, or [].
 * @param {string}   input.postType   Task post type.
 * @return {Object[]} Rows `{key, kind, name, label, type, required, showByDefault, helper, limit, choices, single}`.
 */
export function buildRows( {
	labelTypes = [],
	terms = [],
	fields = [],
	postType,
} ) {
	const termsBySlug = new Map(
		( terms || [] ).map( ( type ) => [ type.slug, type.terms || [] ] )
	);
	// `GET /label-types` carries the flag; `/tasks/filters` repeats it (R257).
	const shownBySlug = new Map(
		( terms || [] ).map( ( type ) => [
			type.slug,
			Boolean( type.show_by_default ),
		] )
	);
	const labels = ( labelTypes || [] )
		.filter( ( type ) => labelTypeApplies( type, postType ) )
		.map( ( type ) => ( {
			key: rowKey( 'label', type.slug ),
			kind: 'label',
			name: type.slug,
			label: type.name,
			type: 'label',
			required: Boolean( type.required ),
			showByDefault: Boolean(
				type.show_by_default ?? shownBySlug.get( type.slug )
			),
			single: Boolean( type.single_value ),
			helper: type.helper_text || '',
			limit: null,
			choices: ( termsBySlug.get( type.slug ) || [] ).map( ( term ) => ( {
				value: term.slug,
				label: term.name,
			} ) ),
		} ) );
	const custom = ( fields || [] )
		.filter( ( field ) => fieldApplies( field, postType ) )
		.slice()
		.sort( ( a, b ) => ( a.position || 0 ) - ( b.position || 0 ) )
		.map( ( field ) => ( {
			key: rowKey( 'field', field.key ),
			kind: 'field',
			name: field.key,
			label: field.label,
			type: field.type,
			required: false,
			showByDefault: Boolean( field.show_by_default ),
			single: field.type !== 'multi_select',
			helper: field.helper_text || '',
			limit:
				TEXT_TYPES.includes( field.type ) && field.char_limit
					? Number( field.char_limit )
					: null,
			choices: ( field.choices || [] ).map( ( choice ) => ( {
				value: String( choice ),
				label: String( choice ),
			} ) ),
		} ) );
	return [ ...labels, ...custom ];
}

/**
 * Rows in a saved order; rows the order doesn't name keep their default order after it.
 *
 * @param {Object[]} rows  Rows in default order.
 * @param {string[]} order Row keys.
 * @return {Object[]} Ordered rows.
 */
export function orderRows( rows, order ) {
	const position = new Map(
		( Array.isArray( order ) ? order : [] ).map( ( key, index ) => [
			key,
			index,
		] )
	);
	return rows
		.map( ( row, index ) => ( { row, index } ) )
		.sort( ( a, b ) => {
			const pa = position.has( a.row.key )
				? position.get( a.row.key )
				: Infinity;
			const pb = position.has( b.row.key )
				? position.get( b.row.key )
				: Infinity;
			return pa === pb ? a.index - b.index : pa - pb;
		} )
		.map( ( item ) => item.row );
}

/**
 * The order this person sees: their own, else the shared one (EO-PLAN-034 AC4).
 *
 * @param {Object}   prefs    `eorb_task_page_prefs` (boot `task.prefs`).
 * @param {string[]} shared   `GET /field-order` `order`.
 * @param {string}   postType Task post type.
 * @return {string[]} Row keys.
 */
export function effectiveOrder( prefs, shared, postType ) {
	const mine = prefs?.field_order?.[ postType ];
	if ( Array.isArray( mine ) && mine.length ) {
		return mine;
	}
	return Array.isArray( shared ) ? shared : [];
}

/**
 * A row's value on the task: label term slugs, or the custom field value.
 *
 * @param {Object} row  Row.
 * @param {Object} task Task.
 * @return {any} Value.
 */
export function rowValue( row, task ) {
	if ( row.kind === 'label' ) {
		const list = task?.labels?.[ row.name ];
		return Array.isArray( list ) ? list : [];
	}
	const value = task?.fields?.[ row.name ];
	return value === undefined ? null : value;
}

/**
 * Whether a value counts as filled in (an unticked checkbox doesn't).
 *
 * @param {any} value Value.
 * @return {boolean} Filled.
 */
export function isFilled( value ) {
	if ( Array.isArray( value ) ) {
		return value.length > 0;
	}
	if ( typeof value === 'string' ) {
		return value.trim() !== '';
	}
	if ( typeof value === 'boolean' ) {
		return value;
	}
	return value !== null && value !== undefined;
}

/**
 * Split rows into those shown and those offered under "Add field" (EO-PLAN-034 AC3, R257).
 * Shown: set to "Show by default" in Settings › Fields & labels, filled, required (label
 * type or current step), or added in this visit. The rest are optional fields that
 * aren't shown until someone adds them.
 *
 * @param {Object[]}    rows     Ordered rows.
 * @param {Object}      values   Row key → value.
 * @param {Set<string>} stepKeys Rows the current step requires.
 * @param {Set<string>} added    Rows added with "Add field".
 * @return {{shown: Object[], hidden: Object[]}} Split.
 */
export function splitRows( rows, values, stepKeys, added ) {
	const shown = [];
	const hidden = [];
	rows.forEach( ( row ) => {
		if (
			row.showByDefault ||
			isFilled( values[ row.key ] ) ||
			row.required ||
			stepKeys.has( row.key ) ||
			added.has( row.key )
		) {
			shown.push( row );
		} else {
			hidden.push( row );
		}
	} );
	return { shown, hidden };
}

/**
 * Move one key in a list.
 *
 * @param {string[]} keys List.
 * @param {number}   from Index.
 * @param {number}   to   New index.
 * @return {string[]} New list (the same one when nothing moves).
 */
export function moveKey( keys, from, to ) {
	if ( from === to || to < 0 || to >= keys.length || from < 0 ) {
		return keys;
	}
	const next = keys.slice();
	const [ item ] = next.splice( from, 1 );
	next.splice( to, 0, item );
	return next;
}

/**
 * Put a reordered part of a list back in the slots that part held, so rows outside it
 * (the step group, rows under "Add field") keep their places.
 *
 * @param {string[]} all    Every key, in order.
 * @param {string[]} before The part, in its old order.
 * @param {string[]} after  The part, in its new order.
 * @return {string[]} Every key, in the new order.
 */
export function reorderWithin( all, before, after ) {
	const part = new Set( before );
	let next = 0;
	return all.map( ( key ) => ( part.has( key ) ? after[ next++ ] : key ) );
}

/**
 * Text cut at a character limit (EO-SET-007 AC2: input stops at the limit). Counts code
 * points, as the server does with `mb_strlen`.
 *
 * @param {string}      text  Text.
 * @param {number|null} limit Limit.
 * @return {string} Text within the limit.
 */
export function clampText( text, limit ) {
	const value = String( text ?? '' );
	if ( ! limit ) {
		return value;
	}
	const chars = Array.from( value );
	return chars.length > limit ? chars.slice( 0, limit ).join( '' ) : value;
}

/**
 * Characters in a text, counted like clampText().
 *
 * @param {string} text Text.
 * @return {number} Count.
 */
export function charCount( text ) {
	return Array.from( String( text ?? '' ) ).length;
}

/**
 * The `PATCH /tasks/{id}` body for one row.
 *
 * @param {Object} row   Row.
 * @param {any}    value New value.
 * @return {Object} Body.
 */
export function rowPayload( row, value ) {
	if ( row.kind === 'label' ) {
		let list = [];
		if ( Array.isArray( value ) ) {
			list = value;
		} else if ( value ) {
			list = [ value ];
		}
		return { labels: { [ row.name ]: list } };
	}
	let next = value;
	if ( typeof next === 'string' && next.trim() === '' ) {
		next = null;
	} else if ( Array.isArray( next ) && ! next.length ) {
		next = null;
	} else if ( row.type === 'number' && typeof next === 'string' ) {
		next = Number( next );
	}
	return { fields: { [ row.name ]: next } };
}

/**
 * The error message for a row from a `400 rest_invalid_param` refusal.
 *
 * @param {Object} row    Row.
 * @param {Object} params `data.params`.
 * @return {string} Message, or ''.
 */
export function rowError( row, params ) {
	if ( ! params ) {
		return '';
	}
	const key =
		row.kind === 'label' ? `labels.${ row.name }` : `fields.${ row.name }`;
	return params[ key ] ? String( params[ key ] ) : '';
}

/**
 * The Basics summary line: "Daniel Okafor · due 12 Nov".
 *
 * @param {Object}   task    Task.
 * @param {Function} dueText `( iso ) => string`.
 * @param {Object}   copy    `{unassigned, due}` strings; `due` has `%s`.
 * @return {string} Summary.
 */
export function basicsSummary( task, dueText, copy ) {
	const parts = [ task?.assignee?.name || copy.unassigned ];
	if ( task?.due_at ) {
		parts.push( copy.due.replace( '%s', dueText( task.due_at ) ) );
	}
	return parts.join( ' · ' );
}

/**
 * Campaign options with sub-campaigns under their parents, for a Select.
 *
 * @param {Object[]} campaigns `GET /tasks/filters` `campaigns[{id, title, parent_id, depth}]`.
 * @return {{value: string, label: string}[]} Options.
 */
export function campaignOptions( campaigns ) {
	const list = Array.isArray( campaigns ) ? campaigns : [];
	const byParent = new Map();
	list.forEach( ( item ) => {
		const parent = item.parent_id || 0;
		if ( ! byParent.has( parent ) ) {
			byParent.set( parent, [] );
		}
		byParent.get( parent ).push( item );
	} );
	const ids = new Set( list.map( ( item ) => item.id ) );
	const out = [];
	const walk = ( parent, trail ) => {
		( byParent.get( parent ) || [] ).forEach( ( item ) => {
			const label = trail ? `${ trail } / ${ item.title }` : item.title;
			out.push( { value: String( item.id ), label } );
			walk( item.id, label );
		} );
	};
	walk( 0, '' );
	// Sub-campaigns whose parent isn't listed still show.
	list.filter(
		( item ) => item.parent_id && ! ids.has( item.parent_id )
	).forEach( ( item ) => {
		out.push( { value: String( item.id ), label: item.title } );
		walk( item.id, item.title );
	} );
	return out;
}
