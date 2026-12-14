/**
 * Disclosure rules in the browser (EO-SET-018): the same text matching as the server's
 * `DisclosureRules::normalise()` / `present()`, the rule summary lines and the dialog's
 * validation. Used by Settings › Brand rules › Disclosures and by the task page.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

export const MAX_VALUES = 5;
export const MAX_NAME = 100;
export const MAX_TEXT = 1000;

/**
 * Text without tags and entities.
 *
 * @param {string} html HTML.
 * @return {string} Text.
 */
export function stripTags( html ) {
	const text = String( html || '' ).replace( /<[^>]*>/g, ' ' );
	return text
		.replace( /&nbsp;/g, ' ' )
		.replace( /&amp;/g, '&' )
		.replace( /&lt;/g, '<' )
		.replace( /&gt;/g, '>' )
		.replace( /&quot;/g, '"' )
		.replace( /&#0?39;|&apos;/g, "'" );
}

/**
 * Lower case, letters and digits only, single spaces.
 *
 * @param {string} text Text or HTML.
 * @return {string} Normalised text.
 */
export function normalise( text ) {
	return stripTags( text )
		.toLowerCase()
		.replace( /[^\p{L}\p{N}]+/gu, ' ' )
		.replace( /\s+/g, ' ' )
		.trim();
}

/**
 * Whether a rule's note is in a text.
 *
 * @param {Object} rule `{text}`.
 * @param {string} text The post's text.
 * @return {boolean} Present.
 */
export function present( rule, text ) {
	const needle = normalise( rule?.text );
	return (
		needle !== '' && ` ${ normalise( text ) } `.includes( ` ${ needle } ` )
	);
}

/**
 * The plain text of an editor doc.
 *
 * @param {Object} doc ProseMirror JSON.
 * @return {string} Text, one line per block.
 */
export function docText( doc ) {
	const lines = [];
	const walk = ( node, block ) => {
		if ( ! node || typeof node !== 'object' ) {
			return;
		}
		if ( node.type === 'text' ) {
			const pending = ( node.marks || [] ).some(
				( mark ) => mark?.type === 'eoInsertion'
			);
			if ( ! pending ) {
				lines[ lines.length - 1 ] =
					( lines[ lines.length - 1 ] || '' ) + ( node.text || '' );
			}
			return;
		}
		if ( block ) {
			lines.push( '' );
		}
		( node.content || [] ).forEach( ( child ) => walk( child, true ) );
	};
	walk( doc, false );
	return lines
		.map( ( line ) => line.trim() )
		.filter( Boolean )
		.join( '\n' );
}

/**
 * The value count of a `when`.
 *
 * @param {Object} when `{rules: [{value: []}]}`.
 * @return {number} Values.
 */
export function valueCount( when ) {
	return ( when?.rules || [] ).reduce(
		( sum, rule ) => sum + ( rule.value || [] ).length,
		0
	);
}

/**
 * Field errors of a rule draft, by field.
 *
 * @param {Object} draft `{name, when, text, mode, position}`.
 * @return {Object<string, string>} Errors.
 */
export function ruleErrors( draft ) {
	const errors = {};
	const name = String( draft?.name || '' ).trim();
	if ( ! name || name.length > MAX_NAME ) {
		errors.name = __(
			'Give the rule a name of up to 100 characters.',
			'editorialorbit'
		);
	}
	const count = valueCount( draft?.when );
	if ( count === 0 ) {
		errors.when = __(
			'Choose at least one label, category or campaign.',
			'editorialorbit'
		);
	} else if ( count > MAX_VALUES ) {
		errors.when = __( 'Choose up to 5 values.', 'editorialorbit' );
	}
	const text = String( draft?.text || '' );
	if ( ! stripTags( text ).trim() || text.length > MAX_TEXT ) {
		errors.text = __(
			'Write the note in 1 to 1,000 characters.',
			'editorialorbit'
		);
	}
	return errors;
}

/**
 * "Label: Sponsored, Partner" lines for the rule table.
 *
 * @param {Object} when  `{rules}`.
 * @param {Object} names `{label: {type: name}, values: {field:key:value → name}}` lookups.
 * @return {string} Summary.
 */
export function whenSummary( when, names = {} ) {
	return ( when?.rules || [] )
		.map( ( rule ) => {
			const fixed = {
				category: __( 'Category', 'editorialorbit' ),
				campaign: __( 'Campaign', 'editorialorbit' ),
			};
			const field =
				rule.field === 'label'
					? names.labelTypes?.[ rule.key ] ||
					  __( 'Label', 'editorialorbit' )
					: fixed[ rule.field ] || rule.field;
			const values = ( rule.value || [] ).map(
				( value ) =>
					names.values?.[
						`${ rule.field }:${ rule.key || '' }:${ value }`
					] || value
			);
			return `${ field }: ${ values.join( ', ' ) }`;
		} )
		.join( ' · ' );
}

/**
 * "Check it's in the post" / "Add it for me · end".
 *
 * @param {Object} rule `{mode, position}`.
 * @return {string} Text.
 */
export function howText( rule ) {
	if ( rule?.mode === 'insert' ) {
		return rule.position === 'start'
			? __( 'Add it for me · start', 'editorialorbit' )
			: __( 'Add it for me · end', 'editorialorbit' );
	}
	return __( 'Check it’s in the post', 'editorialorbit' );
}

/**
 * "4 open tasks".
 *
 * @param {number} count Count.
 * @return {string} Text.
 */
export function openTasksText( count ) {
	return sprintf(
		/* translators: %d: number of open tasks. */
		_n( '%d open task', '%d open tasks', count || 0, 'editorialorbit' ),
		count || 0
	);
}

/**
 * Each rule that applies to a task, with whether it is satisfied now.
 *
 * @param {Array}  rules Rules that apply (`GET /brand-rules/disclosures?task_id=`).
 * @param {string} text  The live text (title, body, excerpt).
 * @return {Array<{rule: Object, present: boolean, added: boolean}>} Lines.
 */
export function needs( rules, text ) {
	return ( rules || [] ).map( ( rule ) => ( {
		rule,
		added: rule.mode === 'insert',
		present: rule.mode === 'insert' || present( rule, text ),
	} ) );
}

/**
 * A list of IDs with one moved up (-1) or down (+1).
 *
 * @param {number[]} ids   IDs in order.
 * @param {number}   id    The one to move.
 * @param {number}   delta -1 or +1.
 * @return {number[]} New order.
 */
export function move( ids, id, delta ) {
	const index = ids.indexOf( id );
	const to = index + delta;
	if ( index < 0 || to < 0 || to >= ids.length ) {
		return ids;
	}
	const next = [ ...ids ];
	next.splice( index, 1 );
	next.splice( to, 0, id );
	return next;
}
