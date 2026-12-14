/**
 * Labels and custom fields required at a step (EO-WF-020, M1-T98): stored on the step as
 * `required_fields: {labels: [type slug], fields: [field key]}`. The builder picks them in one
 * Combobox whose values are `label:{slug}` and `field:{key}`. Pure helpers, so they're tested
 * without a browser.
 */
import { __ } from '@wordpress/i18n';

/**
 * The step's lists, whatever came from the server (PHP sends an empty object as `[]`).
 *
 * @param {any} required `required_fields`.
 * @return {{labels: string[], fields: string[]}} Lists.
 */
export function requiredLists( required ) {
	const read = ( list ) =>
		Array.isArray( list )
			? [
					...new Set(
						list.filter( ( key ) => typeof key === 'string' )
					),
			  ]
			: [];
	return {
		labels: read( required?.labels ),
		fields: read( required?.fields ),
	};
}

/**
 * Combobox options: label types, then custom fields, each under its group.
 *
 * @param {Object[]} labelTypes `{slug, name}`.
 * @param {Object[]} fields     `{key, label}`.
 * @return {{value: string, label: string, group: string}[]} Options.
 */
export function requiredOptions( labelTypes = [], fields = [] ) {
	return [
		...( labelTypes || [] ).map( ( type ) => ( {
			value: `label:${ type.slug }`,
			label: type.name || type.slug,
			group: __( 'Labels', 'editorialorbit' ),
		} ) ),
		...( fields || [] ).map( ( field ) => ( {
			value: `field:${ field.key }`,
			label: field.label || field.key,
			group: __( 'Custom fields', 'editorialorbit' ),
		} ) ),
	];
}

/**
 * The step's choice as Combobox values.
 *
 * @param {any} required `required_fields`.
 * @return {string[]} Values.
 */
export function requiredToValue( required ) {
	const { labels, fields } = requiredLists( required );
	return [
		...labels.map( ( slug ) => `label:${ slug }` ),
		...fields.map( ( key ) => `field:${ key }` ),
	];
}

/**
 * Combobox values back to `required_fields` (an empty object when nothing is picked).
 *
 * @param {string[]|string} value Values.
 * @return {Object} `{labels?, fields?}`.
 */
export function requiredFromValue( value ) {
	const out = {};
	( Array.isArray( value ) ? value : [ value ] )
		.filter( Boolean )
		.forEach( ( item ) => {
			const at = String( item ).indexOf( ':' );
			const kind = String( item ).slice( 0, at );
			const key = String( item ).slice( at + 1 );
			const list = kind === 'label' ? 'labels' : 'fields';
			if ( at > 0 && key && [ 'label', 'field' ].includes( kind ) ) {
				out[ list ] = [
					...new Set( [ ...( out[ list ] || [] ), key ] ),
				];
			}
		} );
	return out;
}

/**
 * Names of what a step requires, for its summary; ones that no longer exist say so.
 *
 * @param {any}      required   `required_fields`.
 * @param {Object[]} labelTypes `{slug, name}`.
 * @param {Object[]} fields     `{key, label}`.
 * @return {{value: string, name: string, gone: boolean}[]} Names.
 */
export function requiredNames( required, labelTypes = [], fields = [] ) {
	const names = new Map(
		requiredOptions( labelTypes, fields ).map( ( option ) => [
			option.value,
			option.label,
		] )
	);
	return requiredToValue( required ).map( ( value ) => ( {
		value,
		name: names.get( value ) || value.slice( value.indexOf( ':' ) + 1 ),
		gone: ! names.has( value ),
	} ) );
}
