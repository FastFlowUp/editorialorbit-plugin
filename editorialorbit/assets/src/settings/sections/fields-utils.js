/**
 * Pure helpers for Settings › Fields & labels (SCR-SET-03, EO-SET-006, M1-T20). The rules
 * match Core/Labels/LabelTypeRegistry so most mistakes show before saving.
 */
import { __, sprintf } from '@wordpress/i18n';

export const KEY_MAX = 23;
export const NAME_MAX = 100;
export const HELP_MAX = 255;
export const KEY_PATTERN = /^[a-z0-9_]{1,23}$/;

/** EditorialOrbit's own taxonomies (LabelType::TAXONOMY_PREFIX). */
export const OWN_TAXONOMY_PREFIX = 'eorb_lbl_';

/** Taxonomies that can't be a field: menus, formats and block-editor internals. */
const HIDDEN_TAXONOMIES = [ 'nav_menu', 'link_category', 'post_format' ];

/**
 * A key from a name: "Content pillar" → `content_pillar`.
 *
 * @param {string} name Typed name.
 * @return {string} Key, at most 23 characters.
 */
export function keyFromName( name ) {
	return String( name || '' )
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '_' )
		.replace( /^_+/, '' )
		.slice( 0, KEY_MAX )
		.replace( /_+$/, '' );
}

/**
 * Check a field before it is sent.
 *
 * @param {Object}        draft    `{name, slug, helper_text, object_types, map_taxonomy, mapping}`.
 * @param {Array<Object>} types    Every label type.
 * @param {boolean}       creating Adding a new one.
 * @return {Object<string, string>} Field => message; empty when fine.
 */
export function validateField( draft, types, creating ) {
	const errors = {};
	const name = String( draft.name || '' ).trim();
	if ( ! name || name.length > NAME_MAX ) {
		errors.name = __(
			'Enter a name of up to 100 characters.',
			'editorialorbit'
		);
	}

	if ( creating ) {
		const slug = String( draft.slug || '' );
		if ( ! KEY_PATTERN.test( slug ) ) {
			errors.slug = __(
				'Use 1 to 23 lower-case letters, numbers or underscores.',
				'editorialorbit'
			);
		} else if ( types.some( ( type ) => type.slug === slug ) ) {
			errors.slug = __(
				'Another field already uses this key.',
				'editorialorbit'
			);
		}
		if ( draft.mapping && ! draft.map_taxonomy ) {
			errors.map_taxonomy = __(
				'Choose the labels to use.',
				'editorialorbit'
			);
		}
	}

	if ( String( draft.helper_text || '' ).length > HELP_MAX ) {
		errors.helper_text = __(
			'Keep the helper text to 255 characters.',
			'editorialorbit'
		);
	}

	if (
		! Array.isArray( draft.object_types ) ||
		! draft.object_types.length
	) {
		errors.object_types = __(
			'Choose at least one place to use it.',
			'editorialorbit'
		);
	}

	return errors;
}

/**
 * The type in plain words (R48): "Label, pick one".
 *
 * @param {Object} type Label type.
 * @return {string} Type.
 */
export function typeWord( type ) {
	return type.single_value
		? __( 'Label, pick one', 'editorialorbit' )
		: __( 'Label, pick several', 'editorialorbit' );
}

/**
 * The first choices and how many more: "Product, How-to, Ideas +3".
 *
 * @param {string[]} names Choice names (first page).
 * @param {number}   total Every choice.
 * @param {number}   shown How many to name.
 * @return {string} Summary, or '–' when there are none.
 */
export function choicesSummary( names, total, shown = 3 ) {
	const list = Array.isArray( names ) ? names : [];
	const count = Math.max( Number( total ) || 0, list.length );
	if ( ! count ) {
		return '–';
	}
	const first = list.slice( 0, shown ).join( ', ' );
	const more = count - Math.min( shown, list.length );
	return more > 0
		? sprintf(
				/* translators: 1: first few choices, 2: how many more. */
				__( '%1$s +%2$d', 'editorialorbit' ),
				first,
				more
		  )
		: first;
}

/**
 * Where a field can be used: post types with a screen (Media included, EO-LIB-003),
 * tasks without a post, and campaigns (LabelTypeRegistry::allowed_object_types()).
 *
 * @param {Object<string, Object>} postTypes `wp/v2/types?context=edit`.
 * @return {Array<{value: string, label: string}>} Options.
 */
export function objectTypeOptions( postTypes ) {
	const options = Object.values( postTypes || {} )
		.filter(
			( type ) =>
				type &&
				typeof type.slug === 'string' &&
				! type.slug.startsWith( 'wp_' ) &&
				! type.slug.startsWith( 'eorb_' ) &&
				type.slug !== 'nav_menu_item' &&
				( type.slug === 'attachment' ||
					type.visibility?.show_ui !== false )
		)
		.map( ( type ) => ( {
			value: type.slug,
			label:
				type.slug === 'attachment'
					? __( 'Media', 'editorialorbit' )
					: type.name,
		} ) );

	options.push( {
		value: 'task',
		label: __( 'Tasks without a post', 'editorialorbit' ),
	} );
	options.push( {
		value: 'campaign',
		label: __( 'Campaigns', 'editorialorbit' ),
	} );
	return options;
}

/**
 * Names for the places a field is used: "Posts, Media".
 *
 * @param {string[]}      objectTypes Field's object types.
 * @param {Array<Object>} options     objectTypeOptions().
 * @return {string} Names, or '–'.
 */
export function placesSummary( objectTypes, options ) {
	const names = ( objectTypes || [] ).map(
		( slug ) =>
			options.find( ( option ) => option.value === slug )?.label || slug
	);
	return names.length ? names.join( ', ' ) : '–';
}

/**
 * Label lists the site already has that a field can use as they are: public or with a
 * screen, not EditorialOrbit's own and not used by another field.
 *
 * @param {Object<string, Object>} taxonomies `wp/v2/taxonomies?context=edit`.
 * @param {Array<Object>}          types      Every label type.
 * @return {Array<{value: string, label: string}>} Options.
 */
export function mappableOptions( taxonomies, types ) {
	const used = ( types || [] ).map( ( type ) => type.taxonomy );
	return Object.values( taxonomies || {} )
		.filter(
			( tax ) =>
				tax &&
				typeof tax.slug === 'string' &&
				! tax.slug.startsWith( OWN_TAXONOMY_PREFIX ) &&
				! tax.slug.startsWith( 'wp_' ) &&
				! HIDDEN_TAXONOMIES.includes( tax.slug ) &&
				! used.includes( tax.slug ) &&
				( tax.visibility?.public !== false ||
					tax.visibility?.show_ui !== false )
		)
		.map( ( tax ) => ( { value: tax.slug, label: tax.name } ) );
}

/**
 * What to send for the choices: names to add and terms to remove.
 *
 * @param {Array<{id: number, name: string}>}  before Terms when the dialog opened.
 * @param {Array<{id?: number, name: string}>} after  Choices now.
 * @return {{add: string[], remove: Array<{id: number, name: string}>}} The changes.
 */
export function choicesDiff( before, after ) {
	const keptIds = after
		.filter( ( item ) => item.id )
		.map( ( item ) => item.id );
	const existing = before.map( ( term ) => term.name.toLowerCase() );
	return {
		add: after
			.filter(
				( item ) =>
					! item.id && ! existing.includes( item.name.toLowerCase() )
			)
			.map( ( item ) => item.name ),
		remove: before.filter( ( term ) => ! keptIds.includes( term.id ) ),
	};
}

/**
 * Whether a field matches the search: name, key or a choice.
 *
 * @param {Object}   type    Label type.
 * @param {string[]} choices Its choice names.
 * @param {string}   query   Typed search.
 * @return {boolean} True when it matches.
 */
export function matchesSearch( type, choices, query ) {
	const needle = String( query || '' )
		.trim()
		.toLowerCase();
	if ( ! needle ) {
		return true;
	}
	return [ type.name, type.slug, ...( choices || [] ) ].some( ( text ) =>
		String( text ).toLowerCase().includes( needle )
	);
}

/**
 * The `wp/v2` root next to `editorialorbit/v1` (pretty or plain permalinks).
 *
 * @param {string} restRoot Boot `restRoot`.
 * @return {string} The `wp/v2` root, without a trailing slash.
 */
export function wpRoot( restRoot ) {
	return String( restRoot || '' )
		.replace( /\/+$/, '' )
		.replace( /editorialorbit\/v1$/, 'wp/v2' );
}

/**
 * A URL with query arguments, whether or not it already has a query (`?rest_route=`).
 *
 * @param {string}                 url  URL.
 * @param {Object<string, string>} args Arguments.
 * @return {string} URL.
 */
export function withQuery( url, args ) {
	const query = new URLSearchParams( args ).toString();
	if ( ! query ) {
		return url;
	}
	return url + ( url.includes( '?' ) ? '&' : '?' ) + query;
}

/**
 * Whether to offer "Use WordPress categories" (R954): no field uses the site's Categories yet.
 *
 * @param {Array<Object>} types Every label type (`taxonomy`).
 * @return {boolean} True when none maps `category`.
 */
export function offersCategories( types ) {
	return ! ( types || [] ).some( ( type ) => type?.taxonomy === 'category' );
}

/**
 * The label field that uses the site's Categories as they are (R954): several choices, on
 * posts and on tasks without a post, shown on tasks by default. A key that's taken gets a
 * number (`categories_2`).
 *
 * @param {Array<Object>} types Every label type (`slug`).
 * @param {string}        name  The taxonomy's name (default "Categories").
 * @return {Object} `POST /label-types` body.
 */
export function categoriesLabelType( types, name = '' ) {
	const taken = ( types || [] ).map( ( type ) => type?.slug );
	let slug = 'categories';
	for ( let n = 2; taken.includes( slug ); n++ ) {
		slug = `categories_${ n }`;
	}
	return {
		name: name || __( 'Categories', 'editorialorbit' ),
		slug,
		helper_text: '',
		single_value: false,
		required: false,
		required_at_upload: false,
		show_by_default: true,
		include_in_feeds: false,
		object_types: [ 'post', 'task' ],
		map_taxonomy: 'category',
	};
}
