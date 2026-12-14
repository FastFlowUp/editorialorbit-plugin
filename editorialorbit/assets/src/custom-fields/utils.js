/**
 * Custom fields helpers (EO-SET-007, SCR-SET-03, SCR-SET-11): words, summaries, the draft
 * and its checks. No React here, so it is easy to test.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Types that take a character limit. */
export const LIMITED_TYPES = [ 'text', 'textarea', 'url' ];

/** Types that take choices. */
export const CHOICE_TYPES = [ 'dropdown', 'multi_select' ];

/** Types that can't be a filter or List column. */
export const UNFILTERABLE_TYPES = [ 'textarea', 'image' ];

/**
 * Key of a new field: lower-case letters, numbers and underscores, starting with a letter
 * or number (EO-SET-007). It is also the custom field's name on the post (EO-SET-019).
 */
export const KEY_PATTERN = /^[a-z0-9][a-z0-9_]{0,63}$/;

/** Key of an adopted custom field: may start with an underscore (R890). */
export const ADOPT_KEY_PATTERN = /^_?[a-z0-9][a-z0-9_]{0,62}$/;

/**
 * Every type, as the editor offers them, in plain words (ux-guidelines §3).
 *
 * @return {Array<{value: string, label: string}>} Options.
 */
export function typeOptions() {
	return [
		{ value: 'text', label: __( 'Text', 'editorialorbit' ) },
		{ value: 'textarea', label: __( 'Long text', 'editorialorbit' ) },
		{ value: 'number', label: __( 'Number', 'editorialorbit' ) },
		{ value: 'checkbox', label: __( 'Yes / no', 'editorialorbit' ) },
		{ value: 'date', label: __( 'Date', 'editorialorbit' ) },
		{
			value: 'dropdown',
			label: __( 'List, pick one', 'editorialorbit' ),
		},
		{
			value: 'multi_select',
			label: __( 'List, pick several', 'editorialorbit' ),
		},
		{ value: 'image', label: __( 'Image', 'editorialorbit' ) },
		{ value: 'url', label: __( 'Link', 'editorialorbit' ) },
	];
}

/**
 * The type options a field may switch to: any while it has no values, else only
 * "pick one" → "pick several" (SCR-SET-11).
 *
 * @param {Object|null} field The field, or null when adding.
 * @return {Array<{value: string, label: string}>} Options.
 */
export function allowedTypeOptions( field ) {
	const all = typeOptions();
	if ( ! field || ! field.value_count ) {
		return all;
	}
	const allowed =
		field.type === 'dropdown'
			? [ 'dropdown', 'multi_select' ]
			: [ field.type ];
	return all.filter( ( option ) => allowed.includes( option.value ) );
}

/**
 * A type in words.
 *
 * @param {string} type Type.
 * @return {string} Word.
 */
export function typeLabel( type ) {
	return (
		typeOptions().find( ( option ) => option.value === type )?.label || type
	);
}

/**
 * Filter scopes in words (SCR-SET-11 "Show as a filter in").
 *
 * @return {Array<{value: string, label: string}>} Scopes.
 */
export function filterScopes() {
	return [
		{ value: 'plan', label: __( 'Plan', 'editorialorbit' ) },
		{ value: 'reports', label: __( 'Reports', 'editorialorbit' ) },
		{ value: 'library', label: __( 'Library', 'editorialorbit' ) },
		{ value: 'campaigns', label: __( 'Campaigns', 'editorialorbit' ) },
	];
}

/**
 * The first choices and how many more: "EMEA, APAC, Americas +2".
 *
 * @param {string[]} choices Choices.
 * @param {number}   [shown] How many to name.
 * @return {string} Summary ('' when none).
 */
export function choicesText( choices, shown = 3 ) {
	const list = Array.isArray( choices ) ? choices : [];
	if ( ! list.length ) {
		return '';
	}
	const head = list.slice( 0, shown ).join( ', ' );
	return list.length > shown
		? sprintf(
				/* translators: 1: first choices, 2: how many more. */
				__( '%1$s +%2$d', 'editorialorbit' ),
				head,
				list.length - shown
		  )
		: head;
}

/**
 * Where a field appears: post type names, then Campaigns.
 *
 * @param {Object} targets   `{post_types[], campaigns}`.
 * @param {Array}  postTypes `[{value, label}]` from the boot data.
 * @return {string} "Posts, Campaigns".
 */
export function placesText( targets, postTypes ) {
	const names = ( targets?.post_types || [] ).map(
		( name ) =>
			( postTypes || [] ).find( ( type ) => type.value === name )
				?.label || name
	);
	if ( targets?.campaigns ) {
		names.push( __( 'Campaigns', 'editorialorbit' ) );
	}
	return names.join( ', ' );
}

/**
 * Filter scopes in words: "Plan, Reports".
 *
 * @param {string[]} scopes Scopes.
 * @return {string} Words ('' when none).
 */
export function filtersText( scopes ) {
	return filterScopes()
		.filter( ( scope ) => ( scopes || [] ).includes( scope.value ) )
		.map( ( scope ) => scope.label )
		.join( ', ' );
}

/**
 * A key from a name: "Target market" → `target_market`.
 *
 * @param {string} name Name.
 * @return {string} Key.
 */
export function keyFromName( name ) {
	return String( name || '' )
		.normalize( 'NFKD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '_' )
		.replace( /^_+|_+$/g, '' )
		.slice( 0, 64 );
}

/**
 * The editor's starting draft.
 *
 * @param {Object|null} field     The field, or null when adding.
 * @param {Array}       postTypes `[{value, label}]`.
 * @param {Object|null} [preset]  An existing custom field or ACF field being adopted
 *                                (presetFromCustomField(), presetFromAcf()).
 * @return {Object} Draft.
 */
export function draftFrom( field, postTypes, preset = null ) {
	if ( field ) {
		return {
			label: field.label || '',
			key: field.key || '',
			type: field.type || 'text',
			helper_text: field.helper_text || '',
			char_limit:
				field.char_limit === null || field.char_limit === undefined
					? ''
					: String( field.char_limit ),
			choices: [ ...( field.choices || [] ) ],
			post_types: [ ...( field.targets?.post_types || [] ) ],
			campaigns: Boolean( field.targets?.campaigns ),
			show_in_filters: [ ...( field.show_in_filters || [] ) ],
			group_label: field.group_label || '',
			use_acf: Boolean( field.acf_field_key ),
			acf_field_key: field.acf_field_key || '',
			include_in_feeds: Boolean( field.include_in_feeds ),
			is_active: field.is_active !== false,
			show_by_default: Boolean( field.show_by_default ),
			source: field.source || 'new',
		};
	}
	if ( preset ) {
		return {
			...draftFrom( null, postTypes ),
			label: preset.label || '',
			key: preset.key || '',
			type: preset.type || 'text',
			choices: [ ...( preset.choices || [] ) ],
			post_types: [ ...( preset.post_types || [] ) ],
			use_acf: preset.source === 'acf',
			acf_field_key: preset.acf_field_key || '',
			source: preset.source,
		};
	}
	const hasPosts = ( postTypes || [] ).some(
		( type ) => type.value === 'post'
	);
	return {
		label: '',
		key: '',
		type: 'text',
		helper_text: '',
		char_limit: '',
		choices: [],
		post_types: hasPosts ? [ 'post' ] : [],
		campaigns: false,
		show_in_filters: [],
		group_label: '',
		use_acf: false,
		acf_field_key: '',
		include_in_feeds: false,
		is_active: true,
		show_by_default: false,
		source: 'new',
	};
}

/**
 * Check a draft before it is sent; the server checks again.
 *
 * @param {Object}        draft    Draft.
 * @param {Array<Object>} fields   Every field (for the unique key).
 * @param {boolean}       creating Whether the field is new.
 * @return {Object<string, string>} Field → message.
 */
export function validateDraft( draft, fields, creating ) {
	const errors = {};
	const label = draft.label.trim();
	if ( ! label || label.length > 100 ) {
		errors.label = __(
			'Enter a name of up to 100 characters.',
			'editorialorbit'
		);
	}
	const adopted = draft.source === 'meta' || draft.source === 'acf';
	if ( creating && draft.source !== 'acf' ) {
		if (
			! ( adopted ? ADOPT_KEY_PATTERN : KEY_PATTERN ).test( draft.key )
		) {
			errors.key = adopted
				? __(
						'This custom field’s name has capitals, dashes or other characters EditorialOrbit can’t use.',
						'editorialorbit'
				  )
				: __(
						'Use 1 to 64 lower-case letters, numbers or underscores. Start with a letter or number.',
						'editorialorbit'
				  );
		} else if (
			( fields || [] ).some( ( field ) => field.key === draft.key )
		) {
			errors.key = __(
				'A field with this key already exists.',
				'editorialorbit'
			);
		}
	}
	if ( draft.helper_text.length > 255 ) {
		errors.helper_text = __(
			'Keep the helper text to 255 characters.',
			'editorialorbit'
		);
	}
	if ( LIMITED_TYPES.includes( draft.type ) && draft.char_limit !== '' ) {
		const limit = Number( draft.char_limit );
		if ( ! Number.isInteger( limit ) || limit < 1 || limit > 10000 ) {
			errors.char_limit = __(
				'Use a whole number from 1 to 10,000, or leave it empty.',
				'editorialorbit'
			);
		}
	}
	if ( CHOICE_TYPES.includes( draft.type ) && ! draft.choices.length ) {
		errors.choices = __( 'Add at least one choice.', 'editorialorbit' );
	}
	if ( ! draft.post_types.length && ! draft.campaigns ) {
		errors.targets = __(
			'Choose where the field appears: tasks of a post type, campaigns or both.',
			'editorialorbit'
		);
	}
	if (
		draft.use_acf &&
		draft.source !== 'acf' &&
		! /^[A-Za-z0-9_-]{1,64}$/.test( draft.acf_field_key )
	) {
		errors.acf_field_key = __(
			'Enter the ACF field name or key, for example target_market or field_64a1b2.',
			'editorialorbit'
		);
	}
	return errors;
}

/**
 * The `POST|PATCH /fields` body from a draft.
 *
 * @param {Object}  draft    Draft.
 * @param {boolean} creating Whether the field is new.
 * @return {Object} Body.
 */
export function bodyFrom( draft, creating ) {
	const body = {
		label: draft.label.trim(),
		type: draft.type,
		helper_text: draft.helper_text.trim(),
		char_limit:
			LIMITED_TYPES.includes( draft.type ) && draft.char_limit !== ''
				? Number( draft.char_limit )
				: null,
		choices: CHOICE_TYPES.includes( draft.type ) ? draft.choices : [],
		targets: {
			post_types: draft.post_types,
			campaigns: draft.campaigns,
		},
		show_in_filters: UNFILTERABLE_TYPES.includes( draft.type )
			? []
			: draft.show_in_filters,
		group_label: draft.group_label.trim(),
		acf_field_key: draft.use_acf ? draft.acf_field_key.trim() : null,
		include_in_feeds: draft.include_in_feeds,
		is_active: draft.is_active,
		show_by_default: draft.show_by_default,
	};
	if ( creating ) {
		body.key = draft.key;
		if ( draft.source === 'meta' || draft.source === 'acf' ) {
			body.source = draft.source;
		}
	}
	return body;
}

/**
 * A name from a custom field's key: `_legacy_price` → "Legacy price".
 *
 * @param {string} key Key.
 * @return {string} Name.
 */
export function labelFromKey( key ) {
	const words = String( key || '' )
		.replace( /^_+/, '' )
		.replace( /[_-]+/g, ' ' )
		.trim();
	return words ? words.charAt( 0 ).toUpperCase() + words.slice( 1 ) : '';
}

/**
 * The editor's preset for a custom field already on the posts.
 *
 * @param {Object}   candidate `{key, type, choices[]}` from `GET /fields/existing`.
 * @param {string[]} postTypes Where it was found.
 * @return {Object} Preset.
 */
export function presetFromCustomField( candidate, postTypes ) {
	return {
		source: 'meta',
		key: candidate.key,
		label: labelFromKey( candidate.key ),
		type: candidate.type || 'text',
		choices: candidate.choices || [],
		post_types: postTypes,
	};
}

/**
 * The editor's preset for an ACF field.
 *
 * @param {Object}   acf       `{key, name, label, type, choices[]}`.
 * @param {string[]} postTypes Where its group shows.
 * @return {Object} Preset.
 */
export function presetFromAcf( acf, postTypes ) {
	return {
		source: 'acf',
		key: acf.name,
		label: acf.label || labelFromKey( acf.name ),
		type: acf.type,
		choices: acf.choices || [],
		acf_field_key: acf.key,
		post_types: postTypes,
	};
}

/**
 * Custom fields whose key or example matches a search.
 *
 * @param {Array}  list   `[{key, example}]`.
 * @param {string} search Text.
 * @return {Array} Matches.
 */
export function matchCandidates( list, search ) {
	const needle = String( search || '' )
		.trim()
		.toLowerCase();
	if ( ! needle ) {
		return list || [];
	}
	return ( list || [] ).filter( ( item ) =>
		[ item.key, item.name, item.label, item.example ]
			.filter( Boolean )
			.some( ( text ) => String( text ).toLowerCase().includes( needle ) )
	);
}

/**
 * How many posts have a custom field, in words.
 *
 * @param {number} posts Posts.
 * @return {string} "On 12 posts".
 */
export function postsText( posts ) {
	const count = Number( posts || 0 );
	return sprintf(
		/* translators: %s: number of posts. */
		_n( 'On %s post', 'On %s posts', count, 'editorialorbit' ),
		count.toLocaleString()
	);
}

/**
 * What the Fields screen says about the one-off move of values onto posts, or null.
 *
 * @param {Object} move `{state, moved, kept, left}` from the boot data.
 * @return {{kind: string, title: string, text: string}|null} Banner.
 */
export function moveNotice( move ) {
	if ( ! move ) {
		return null;
	}
	if ( move.state === 'queued' || move.state === 'running' ) {
		return {
			kind: 'info',
			title: __(
				'Moving custom field values onto your posts',
				'editorialorbit'
			),
			text: sprintf(
				/* translators: 1: values moved, 2: values left. */
				__(
					'%1$s moved, %2$s left. It runs in the background, and tasks show every value meanwhile.',
					'editorialorbit'
				),
				Number( move.moved || 0 ).toLocaleString(),
				Number( move.left || 0 ).toLocaleString()
			),
		};
	}
	if ( move.state === 'done' && Number( move.kept ) > 0 ) {
		return {
			kind: 'warning',
			title: __( 'Some values stayed on their tasks', 'editorialorbit' ),
			text: sprintf(
				/* translators: %s: number of values. */
				_n(
					'%s value wasn’t moved because its post already had a different value in that custom field. The post’s value is the one shown; the older one is kept, not deleted.',
					'%s values weren’t moved because their posts already had a different value in those custom fields. The posts’ values are the ones shown; the older ones are kept, not deleted.',
					Number( move.kept ),
					'editorialorbit'
				),
				Number( move.kept ).toLocaleString()
			),
		};
	}
	return null;
}

/**
 * A REST path with query parameters, for pretty and plain permalinks alike.
 *
 * @param {string} restRoot Boot `restRoot`.
 * @param {string} path     Path, e.g. `/fields`.
 * @param {Object} query    Parameters.
 * @return {string} Path to hand to the settings `api()`.
 */
export function withQuery( restRoot, path, query ) {
	const params = new URLSearchParams( query ).toString();
	if ( ! params ) {
		return path;
	}
	return `${ path }${
		String( restRoot || '' ).includes( '?' ) ? '&' : '?'
	}${ params }`;
}

/**
 * Per-field messages from a REST error (`data.params`), or null.
 *
 * @param {Object} error apiFetch error.
 * @return {Object<string, string>|null} Messages.
 */
export function paramErrors( error ) {
	const params = error?.data?.params;
	if ( ! params || typeof params !== 'object' ) {
		return null;
	}
	const out = {};
	Object.entries( params ).forEach( ( [ key, message ] ) => {
		out[ key ] = String( message );
	} );
	return Object.keys( out ).length ? out : null;
}

/**
 * A plain message from a REST error.
 *
 * @param {Object} error apiFetch error.
 * @return {string} Message.
 */
export function errorText( error ) {
	if ( error?.code === 'fetch_error' ) {
		return __(
			'Couldn’t reach the site. Check your connection and try again.',
			'editorialorbit'
		);
	}
	return typeof error?.message === 'string' && error.message
		? error.message
		: __( 'Something went wrong. Try again.', 'editorialorbit' );
}
