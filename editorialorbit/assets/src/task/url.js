/**
 * The task page URL (R44, R48, capabilities.md §4): `admin.php?page=eorb-task&id=…&tab=…&rail=…`.
 *
 * `tab` is one of the work tabs (`write`, `details`, `publish`) or a More tab (`related`,
 * `history`, `versions`; Version history keeps its comparison in `versions=13..current`);
 * `rail` is the open right panel section (`steps`, `comments`, `files`), or `brief` for the
 * Brief beside the draft in the Write tab (SCR-BRF-02), with `brief=edit` to open its form
 * (SCR-BRF-01); see briefLink(). Older
 * links keep working: `tab=content|fields|publishing`, `rail=workflow|attachments` and
 * `view=history` (SCR-WF-12) are read as their R48 names.
 */

export const WORK_TABS = [ 'write', 'details', 'publish' ];
export const MORE_TABS = [ 'related', 'history', 'versions' ];
export const RAILS = [ 'steps', 'comments', 'files' ];

const TAB_ALIASES = {
	content: 'write',
	fields: 'details',
	publishing: 'publish',
};

const RAIL_ALIASES = {
	workflow: 'steps',
	attachments: 'files',
};

/**
 * A `tab` value as an R48 tab key, or `write`.
 *
 * @param {string|null} value  The URL value.
 * @param {string[]}    [keys] Tab keys the page has (add-ons may add more).
 * @return {string} Tab key.
 */
export function normalizeTab( value, keys = [ ...WORK_TABS, ...MORE_TABS ] ) {
	const key = TAB_ALIASES[ value ] || value;
	return keys.includes( key ) ? key : 'write';
}

/**
 * A `rail` value as a right panel section, or `steps`.
 *
 * @param {string|null} value The URL value.
 * @return {string} Section key.
 */
export function normalizeRail( value ) {
	const key = RAIL_ALIASES[ value ] || value;
	return RAILS.includes( key ) ? key : 'steps';
}

/**
 * The task page state in a query string.
 *
 * @param {string}   search `location.search`.
 * @param {string[]} [keys] Tab keys the page has.
 * @return {{id: number, tab: string, rail: string}} State; `id` is 0 when missing or bad.
 */
export function readTaskUrl( search, keys ) {
	const params = new URLSearchParams( search || '' );
	const id = Number.parseInt( params.get( 'id' ) || '', 10 );
	let tab =
		params.get( 'view' ) === 'history' && ! params.get( 'tab' )
			? 'history'
			: params.get( 'tab' );
	// SCR-WF-06 links (`view=history&versions=13..14`) open Version history.
	if ( params.get( 'versions' ) && ( ! tab || tab === 'history' ) ) {
		tab = 'versions';
	}
	return {
		id: Number.isFinite( id ) && id > 0 ? id : 0,
		tab: normalizeTab( tab, keys ),
		rail: normalizeRail( params.get( 'rail' ) ),
	};
}

/**
 * The current URL with `tab` and `rail` set (and the retired `view` removed), for
 * `history.replaceState` (SCR-WF-05 a11y: the URL follows the tabs).
 *
 * @param {string} href       Current URL.
 * @param {Object} state      `{tab, rail}`.
 * @param {string} state.tab  Tab key.
 * @param {string} state.rail Right panel section.
 * @return {string} The new URL.
 */
export function taskUrl( href, { tab, rail } ) {
	const url = new URL( href );
	url.searchParams.delete( 'view' );
	if ( tab && tab !== 'versions' ) {
		url.searchParams.delete( 'versions' );
	}
	if ( tab ) {
		url.searchParams.set( 'tab', tab );
	}
	if ( rail ) {
		url.searchParams.set( 'rail', rail );
	}
	return url.toString();
}

/**
 * The Brief links (SCR-BRF-01, SCR-BRF-02): `tab=write&rail=brief` opens the Brief beside
 * the draft, `&brief=edit` also opens its form. `rail=brief` isn't a right panel section, so
 * readTaskUrl() keeps the right panel on its default.
 *
 * @param {string} search `location.search`.
 * @return {{open: boolean, edit: boolean}} What the link asks for.
 */
export function briefLink( search ) {
	const params = new URLSearchParams( search || '' );
	const edit = params.get( 'brief' ) === 'edit';
	return { open: edit || params.get( 'rail' ) === 'brief', edit };
}

/**
 * The current URL without the one-time `brief=edit` (so a reload doesn't reopen the form).
 *
 * @param {string} href Current URL.
 * @return {string} The URL.
 */
export function withoutBriefEdit( href ) {
	const url = new URL( href );
	url.searchParams.delete( 'brief' );
	return url.toString();
}
