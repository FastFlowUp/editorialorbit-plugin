/**
 * Pure helpers for Settings › Branding (SCR-SET-08; EO-ADM-001…008).
 *
 * Grids store what each role *hides* (menus, admin bar items) or *allows* (dashboard widgets),
 * per role, as `eorb_settings_branding` keeps them (settings-schema.md §11). The screen shows a
 * tick for "this role sees it", so these helpers turn one into the other.
 */

/** The colours WordPress's login button uses when none is chosen (the Sign-in page's violet). */
export const DEFAULT_BUTTON = '#6D3FD6';
export const DEFAULT_BUTTON_TEXT = '#FFFFFF';
export const DEFAULT_BACKGROUND = '#F9FAFB';

/** Landing screen keys (settings-schema.md §11). */
export const SCREENS = [ 'home', 'calendar', 'board', 'dashboard' ];

/**
 * The context the PHP screen prints, with safe defaults.
 *
 * @param {Object} [raw] `window.eorbBrandingSettings`.
 * @return {Object} Context.
 */
export function readContext( raw ) {
	const value = raw && typeof raw === 'object' ? raw : {};
	return {
		roles: Array.isArray( value.roles )
			? value.roles.filter(
					( role ) => role && typeof role.key === 'string'
			  )
			: [],
		planOn: value.planOn !== false,
		siteName: typeof value.siteName === 'string' ? value.siteName : '',
		siteIconUrl:
			typeof value.siteIconUrl === 'string' ? value.siteIconUrl : '',
		homeUrl: typeof value.homeUrl === 'string' ? value.homeUrl : '',
		senderDefault:
			typeof value.senderDefault === 'string' ? value.senderDefault : '',
		logo: value.logo && value.logo.id ? value.logo : null,
		favicon: value.favicon && value.favicon.id ? value.favicon : null,
		lockedBar: Array.isArray( value.lockedBar ) ? value.lockedBar : [],
	};
}

/**
 * Whether a role sees an item in a "hidden per role" list.
 *
 * @param {Object} lists Hidden items per role.
 * @param {string} role  Role key.
 * @param {string} item  Item key.
 * @return {boolean} Shown.
 */
export function shows( lists, role, item ) {
	const hidden = ( lists && lists[ role ] ) || [];
	return ! hidden.includes( item );
}

/**
 * A copy of a "hidden per role" list with one cell changed.
 *
 * @param {Object}  lists   Hidden items per role.
 * @param {string}  role    Role key.
 * @param {string}  item    Item key.
 * @param {boolean} visible Whether the role should see it.
 * @return {Object} New lists.
 */
export function setShown( lists, role, item, visible ) {
	const current = ( ( lists && lists[ role ] ) || [] ).filter(
		( key ) => key !== item
	);
	return {
		...( lists || {} ),
		[ role ]: visible ? current : [ ...current, item ],
	};
}

/**
 * A copy of an "allowed per role" list with one cell changed.
 *
 * @param {Object}  lists   Allowed items per role.
 * @param {string}  role    Role key.
 * @param {string}  item    Item key.
 * @param {boolean} allowed Whether the role should see it.
 * @return {Object} New lists.
 */
export function setAllowed( lists, role, item, allowed ) {
	const current = ( ( lists && lists[ role ] ) || [] ).filter(
		( key ) => key !== item
	);
	return {
		...( lists || {} ),
		[ role ]: allowed ? [ ...current, item ] : current,
	};
}

/**
 * Whether a dashboard widget is EditorialOrbit's own (always kept, never offered).
 *
 * @param {string} id Widget ID.
 * @return {boolean} Own.
 */
export function isOwnWidget( id ) {
	return /^(eorb|eo-|eo_|editorialorbit)/.test( id );
}

/**
 * Landing rows for every role: the saved order first, then roles with no row (WordPress's
 * default, value '').
 *
 * @param {Array} landing Saved rows `{role, screen}`.
 * @param {Array} roles   `{key, name}`.
 * @return {Array} `{role, name, screen}`.
 */
export function landingRows( landing, roles ) {
	const names = Object.fromEntries(
		roles.map( ( role ) => [ role.key, role.name ] )
	);
	const rows = ( Array.isArray( landing ) ? landing : [] )
		.filter( ( row ) => row && names[ row.role ] !== undefined )
		.map( ( row ) => ( {
			role: row.role,
			name: names[ row.role ],
			screen: row.screen,
		} ) );
	const listed = new Set( rows.map( ( row ) => row.role ) );
	roles.forEach( ( role ) => {
		if ( ! listed.has( role.key ) ) {
			rows.push( { role: role.key, name: role.name, screen: '' } );
		}
	} );
	return rows;
}

/**
 * The value to save from landing rows: rows with a screen, in order.
 *
 * @param {Array} rows `{role, screen}`.
 * @return {Array} `{role, screen}`.
 */
export function landingValue( rows ) {
	return rows
		.filter( ( row ) => row.screen )
		.map( ( row ) => ( { role: row.role, screen: row.screen } ) );
}

/**
 * Move a row up (-1) or down (+1).
 *
 * @param {Array}  rows  Rows.
 * @param {number} index Row.
 * @param {number} step  -1 or 1.
 * @return {Array} New rows.
 */
export function moveRow( rows, index, step ) {
	const target = index + step;
	if ( target < 0 || target >= rows.length ) {
		return rows;
	}
	const next = [ ...rows ];
	[ next[ index ], next[ target ] ] = [ next[ target ], next[ index ] ];
	return next;
}

/**
 * Whether a value is `#rrggbb`.
 *
 * @param {string} value Value.
 * @return {boolean} Valid.
 */
export function isHex( value ) {
	return typeof value === 'string' && /^#[0-9a-f]{6}$/i.test( value );
}

/**
 * WCAG relative luminance.
 *
 * @param {string} hex `#rrggbb`.
 * @return {number} 0–1.
 */
function luminance( hex ) {
	const channels = [ 1, 3, 5 ].map( ( at ) => {
		const value = parseInt( hex.slice( at, at + 2 ), 16 ) / 255;
		return value <= 0.03928
			? value / 12.92
			: Math.pow( ( value + 0.055 ) / 1.055, 2.4 );
	} );
	return (
		0.2126 * channels[ 0 ] + 0.7152 * channels[ 1 ] + 0.0722 * channels[ 2 ]
	);
}

/**
 * Contrast ratio of two `#rrggbb` colours (1–21).
 *
 * @param {string} first  Colour.
 * @param {string} second Colour.
 * @return {number} Ratio.
 */
export function contrastRatio( first, second ) {
	const a = luminance( first );
	const b = luminance( second );
	return ( Math.max( a, b ) + 0.05 ) / ( Math.min( a, b ) + 0.05 );
}

/**
 * The button's colours in effect (chosen, else the defaults) and their contrast.
 *
 * @param {Object} values Form values.
 * @return {{button: string, text: string, ratio: number, passes: boolean, label: string}} Result.
 */
export function buttonContrast( values ) {
	const button = isHex( values.login_button_color )
		? values.login_button_color
		: DEFAULT_BUTTON;
	const text = isHex( values.login_button_text_color )
		? values.login_button_text_color
		: DEFAULT_BUTTON_TEXT;
	const ratio = contrastRatio( button, text );
	const rounded = Math.floor( ratio * 10 ) / 10;
	return {
		button,
		text,
		ratio: rounded,
		passes: ratio >= 4.5,
	};
}

/**
 * The admin bar greeting with a name, as WordPress will show it.
 *
 * @param {string} greeting Greeting (`%s` = name); empty for WordPress's.
 * @param {string} name     Display name.
 * @return {string} Preview.
 */
export function greetingPreview( greeting, name ) {
	const text = greeting || 'Howdy, %s';
	const at = text.indexOf( '%s' );
	return at === -1
		? text
		: text.slice( 0, at ) +
				name +
				text.slice( at + 2 ).replace( /%s/g, '' );
}

/**
 * Items of a snapshot list in the screen's order, with the locked ones left out.
 *
 * @param {Array}         items  `{id|slug, title}`.
 * @param {Array<string>} locked Keys never offered.
 * @return {Array} `{key, title}`.
 */
export function gridItems( items, locked = [] ) {
	return ( Array.isArray( items ) ? items : [] )
		.map( ( item ) => ( {
			key: item.slug || item.id,
			title: item.title || item.slug || item.id,
		} ) )
		.filter( ( item ) => item.key && ! locked.includes( item.key ) );
}
