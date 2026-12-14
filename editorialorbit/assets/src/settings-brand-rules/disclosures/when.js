/**
 * A rule's `when` as one field and its values, as the dialog edits it.
 */

/**
 * The field key of a stored `when` (`label:{type}`, `category`, `campaign`).
 *
 * @param {Object} when `{rules}`.
 * @return {string} Key.
 */
export function fieldOf( when ) {
	const rule = when?.rules?.[ 0 ];
	if ( ! rule ) {
		return '';
	}
	return rule.field === 'label' ? `label:${ rule.key }` : rule.field;
}

/**
 * A `when` from a field key and values.
 *
 * @param {string}   field  Field key.
 * @param {string[]} values Values.
 * @return {Object} When.
 */
export function whenOf( field, values ) {
	if ( ! field ) {
		return { match: 'any', rules: [] };
	}
	const [ kind, key = '' ] = field.split( ':' );
	return {
		match: 'any',
		rules: [ { field: kind, key, op: 'in', value: values } ],
	};
}
