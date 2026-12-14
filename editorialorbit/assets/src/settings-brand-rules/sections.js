/**
 * The parts of Settings › Brand rules, shown as tabs (`&section=`).
 *
 *   registerBrandRulesSection( { key, label, order, component } )
 *
 * `component` gets `{ api, boot }`.
 */
const sections = new Map();

/**
 * Add or replace a part.
 *
 * @param {Object}   section
 * @param {string}   section.key       `terms`, `disclosures`.
 * @param {string}   section.label     Tab label.
 * @param {number}   [section.order]   Position.
 * @param {Function} section.component Component.
 * @return {boolean} Whether it was added.
 */
export function registerBrandRulesSection( section ) {
	if (
		! section ||
		typeof section.key !== 'string' ||
		! /^[a-z0-9-]{1,40}$/.test( section.key ) ||
		! section.component
	) {
		return false;
	}
	sections.set( section.key, { order: 50, ...section } );
	return true;
}

/**
 * The parts in order.
 *
 * @return {Array<Object>} Sections.
 */
export function brandRulesSections() {
	return [ ...sections.values() ].sort( ( a, b ) => a.order - b.order );
}

/** Forget every part (tests). */
export function resetBrandRulesSections() {
	sections.clear();
}
