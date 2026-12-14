/**
 * Pure helpers for General › Statuses (EO-SET-002, SCR-SET-01, M1-T17). The rules match
 * Core/Statuses/StatusRegistry and StatusService so most mistakes show before saving.
 */
import { __ } from '@wordpress/i18n';

/** The six built-ins in their default order (R51a). */
export const BUILTINS = [
	'draft',
	'in-review',
	'needs-changes',
	'approved',
	'scheduled',
	'published',
];

/** Statuses reached only through the approval check or the post (Plan rule 4). */
export const GATED = [ 'approved', 'scheduled', 'published' ];

/** Set only by Ask for changes. */
export const DERIVED = 'needs-changes';

/** Keys a custom status can't use (StatusRegistry::RESERVED). */
export const RESERVED = [
	'publish',
	'future',
	'pending',
	'private',
	'trash',
	'auto-draft',
	'inherit',
	'preview',
	'pitch',
	'brief',
];

/** StatusRegistry::DEFAULT_COLORS, so the built-ins keep their token look until recoloured. */
export const DEFAULT_COLORS = {
	draft: '#7F8A9C',
	'in-review': '#B97A14',
	'needs-changes': '#C2402F',
	approved: '#2F80D0',
	scheduled: '#5E7396',
	published: '#0F8A5C',
};

export const KEY_MAX = 15;
export const NAME_MAX = 40;
export const KEY_PATTERN = /^[a-z0-9-]{1,15}$/;
export const COLOR_PATTERN = /^#[0-9a-fA-F]{6}$/;

/**
 * What a built-in means, in one line (ux-guidelines §3.1).
 *
 * @param {string} slug Status key.
 * @return {string} The meaning, or '' for a custom status.
 */
export function meaningOf( slug ) {
	const meanings = {
		draft: __( 'Someone is writing it.', 'editorialorbit' ),
		'in-review': __( 'Waiting for an approver.', 'editorialorbit' ),
		'needs-changes': __(
			'An approver asked for changes.',
			'editorialorbit'
		),
		approved: __( 'Approved, not yet scheduled.', 'editorialorbit' ),
		scheduled: __( 'Will publish at a set time.', 'editorialorbit' ),
		published: __( 'Live on at least one site.', 'editorialorbit' ),
	};
	return meanings[ slug ] || '';
}

/**
 * Whether a status shows its token colours (a built-in that hasn't been recoloured).
 *
 * @param {{slug: string, color: string}} row Status.
 * @return {boolean} True for the token look.
 */
export function usesTokenColor( row ) {
	const fallback = DEFAULT_COLORS[ row.slug ];
	return (
		Boolean( fallback ) &&
		String( row.color || '' ).toLowerCase() === fallback.toLowerCase()
	);
}

/**
 * A key from a name: "Legal check" → `legal-check`.
 *
 * @param {string} name Typed name.
 * @return {string} Key, at most 15 characters.
 */
export function keyFromName( name ) {
	return String( name || '' )
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+/, '' )
		.slice( 0, KEY_MAX )
		.replace( /-+$/, '' );
}

/**
 * Check a status before it goes into the list.
 *
 * @param {{slug: string, label: string, color: string}} draft    The status.
 * @param {Array<{slug: string}>}                        rows     The other statuses.
 * @param {boolean}                                      checkKey Check the key (new statuses).
 * @return {Object<string, string>} Field => message; empty when fine.
 */
export function validateStatus( draft, rows, checkKey ) {
	const errors = {};
	const label = String( draft.label || '' ).trim();
	if ( ! label || label.length > NAME_MAX ) {
		errors.label = __(
			'Use a name of 1 to 40 characters.',
			'editorialorbit'
		);
	} else if (
		rows.some(
			( row ) =>
				row.slug !== draft.slug &&
				String( row.label ).trim().toLowerCase() === label.toLowerCase()
		)
	) {
		errors.label = __(
			'Another status already has this name.',
			'editorialorbit'
		);
	}

	if ( checkKey ) {
		const slug = String( draft.slug || '' );
		if ( ! KEY_PATTERN.test( slug ) ) {
			errors.slug = __(
				'Use 1 to 15 lower-case letters, numbers or hyphens.',
				'editorialorbit'
			);
		} else if (
			BUILTINS.includes( slug ) ||
			rows.some( ( row ) => row.slug === slug )
		) {
			errors.slug = __(
				'Another status already uses this key.',
				'editorialorbit'
			);
		} else if ( RESERVED.includes( slug ) ) {
			errors.slug = __(
				'This key is reserved by WordPress or EditorialOrbit.',
				'editorialorbit'
			);
		}
	}

	if ( ! COLOR_PATTERN.test( String( draft.color || '' ) ) ) {
		errors.color = __( 'Use a colour like #2F80D0.', 'editorialorbit' );
	}

	return errors;
}

/**
 * Move one row (drag or arrow keys).
 *
 * @param {Array}  rows Rows.
 * @param {number} from Index now.
 * @param {number} to   Index after.
 * @return {Array} New rows; the same array when nothing moves.
 */
export function moveRow( rows, from, to ) {
	if (
		from === to ||
		from < 0 ||
		to < 0 ||
		from >= rows.length ||
		to >= rows.length
	) {
		return rows;
	}
	const next = [ ...rows ];
	const [ row ] = next.splice( from, 1 );
	next.splice( to, 0, row );
	return next;
}

/**
 * The `PUT /statuses` body.
 *
 * @param {Array<Object>} rows Rows in order.
 * @return {Array<{slug: string, label: string, color: string, position: number}>} Statuses.
 */
export function toPayload( rows ) {
	return rows.map( ( row, position ) => ( {
		slug: row.slug,
		label: String( row.label ).trim(),
		color: row.color,
		position,
	} ) );
}

/**
 * Whether the list differs from the saved one (names, colours, order, added).
 *
 * @param {Array<Object>} rows  Current rows.
 * @param {Array<Object>} saved Saved rows.
 * @return {boolean} True when there is something to save.
 */
export function statusesChanged( rows, saved ) {
	const a = toPayload( rows );
	const b = toPayload( saved );
	return (
		a.length !== b.length ||
		a.some(
			( row, index ) =>
				row.slug !== b[ index ].slug ||
				row.label !== b[ index ].label ||
				row.color.toLowerCase() !== b[ index ].color.toLowerCase()
		)
	);
}

/**
 * Statuses the tasks of a deleted status may move to: saved, not itself, not Needs
 * changes (derived) and not the ones only the approval check reaches (StatusService::delete()).
 *
 * @param {Array<Object>} saved Saved rows.
 * @param {string}        slug  Status being deleted.
 * @return {Array<{value: string, label: string}>} Select options.
 */
export function replacementOptions( saved, slug ) {
	return saved
		.filter(
			( row ) =>
				row.slug !== slug &&
				row.slug !== DERIVED &&
				! GATED.includes( row.slug )
		)
		.map( ( row ) => ( { value: row.slug, label: row.label } ) );
}

/**
 * Per-status messages from a `400 rest_invalid_param` on `PUT /statuses`.
 *
 * @param {Object<string, string>|null} params Field => message (`statuses[2].label`).
 * @param {Array<Object>}               sent   The rows that were sent, in order.
 * @return {{rows: Object<string, string[]>, general: string[]}} Messages by status key.
 */
export function errorsByStatus( params, sent ) {
	const result = { rows: {}, general: [] };
	for ( const [ key, message ] of Object.entries( params || {} ) ) {
		const match = /^statuses\[(\d+)\]/.exec( key );
		const row = match ? sent[ Number( match[ 1 ] ) ] : undefined;
		if ( row ) {
			result.rows[ row.slug ] = [
				...( result.rows[ row.slug ] || [] ),
				String( message ),
			];
		} else {
			result.general.push( String( message ) );
		}
	}
	return result;
}
