/**
 * Plain helpers for custom feeds on Settings › Sites & feeds (SCR-HUB-01, SCR-HUB-06, SCR-HUB-07;
 * M4-T31, EO-FEED-005, EO-FEED-008): the page's `feed` URL parameter, the form's draft and the
 * request body, words for formats, sources and visibility. A feed's posts are "posts" in the UI.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

export const FORMATS = [ 'rss', 'atom', 'json' ];

/**
 * The feed view in the URL: `&feed=new`, `&feed={id}` or `&feed={id}&view=preview`.
 *
 * @param {string} search `window.location.search`.
 * @return {{feed: number|'new', preview: boolean}|null} Feed view, or null.
 */
export function readFeedRoute( search ) {
	const params = new URLSearchParams( search || '' );
	const raw = params.get( 'feed' );
	if ( ! raw ) {
		return null;
	}
	if ( raw === 'new' ) {
		return { feed: 'new', preview: false };
	}
	const id = Number( raw );
	if ( ! Number.isInteger( id ) || id <= 0 ) {
		return null;
	}
	return { feed: id, preview: params.get( 'view' ) === 'preview' };
}

/**
 * The URL of a feed view (other parameters kept; `site` and `view` replaced).
 *
 * @param {string}         href    Current address.
 * @param {number|'new'|0} feed    Feed ID, `new`, or 0 for the list.
 * @param {boolean}        preview The preview view.
 * @return {string} Address.
 */
export function feedUrl( href, feed, preview = false ) {
	const url = new URL( href );
	url.searchParams.delete( 'site' );
	url.searchParams.delete( 'view' );
	if ( feed ) {
		url.searchParams.set( 'feed', String( feed ) );
		if ( preview ) {
			url.searchParams.set( 'view', 'preview' );
		}
	} else {
		url.searchParams.delete( 'feed' );
	}
	return url.toString();
}

/**
 * A slug from a name: lower case, a-z 0-9 and hyphens, at most 60 characters.
 *
 * @param {string} name Name.
 * @return {string} Slug.
 */
export function slugify( name ) {
	return String( name || '' )
		.normalize( 'NFKD' )
		.replace( /[̀-ͯ]/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+|-+$/g, '' )
		.slice( 0, 60 )
		.replace( /-+$/g, '' );
}

/**
 * An empty draft for Add feed (SCR-HUB-06 "New": RSS + JSON, private).
 *
 * @return {Object} Draft.
 */
export function emptyDraft() {
	return {
		name: '',
		slug: '',
		slugTouched: false,
		formats: [ 'rss', 'json' ],
		targeted: true,
		useRule: false,
		rule: {
			campaign: [],
			include_sub_campaigns: true,
			label: [],
			category: [],
			site: [],
		},
		item_count: '20',
		content_mode: 'excerpt',
		include_image: true,
		extensions: { labels: [], fields: [] },
		visibility: 'private',
	};
}

/**
 * A draft from a saved feed (`GET /feeds/{id}`).
 *
 * @param {Object} feed Feed.
 * @return {Object} Draft.
 */
export function draftFromFeed( feed ) {
	const base = emptyDraft();
	const rule = feed?.selection?.rule || null;
	const ids = ( list ) => ( Array.isArray( list ) ? list.map( String ) : [] );
	return {
		...base,
		name: feed?.name || '',
		slug: feed?.slug || '',
		slugTouched: true,
		formats: Array.isArray( feed?.formats ) ? [ ...feed.formats ] : [],
		targeted: feed?.selection?.targeted !== false,
		useRule: Boolean( rule ),
		rule: rule
			? {
					campaign: ids( rule.campaign ),
					include_sub_campaigns: rule.include_sub_campaigns !== false,
					label: Array.isArray( rule.label ) ? [ ...rule.label ] : [],
					category: ids( rule.category ),
					site: ids( rule.site ),
			  }
			: base.rule,
		item_count: String( feed?.item_count ?? 20 ),
		content_mode: feed?.content_mode === 'full' ? 'full' : 'excerpt',
		include_image: feed?.include_image !== false,
		extensions: {
			labels: [ ...( feed?.extensions?.labels || [] ) ],
			fields: [ ...( feed?.extensions?.fields || [] ) ],
		},
		visibility: feed?.visibility === 'private' ? 'private' : 'public',
	};
}

/**
 * Whether a draft's rule has at least one condition.
 *
 * @param {Object} rule Rule.
 * @return {boolean} Has conditions.
 */
export function ruleHasConditions( rule ) {
	return [ 'campaign', 'label', 'category', 'site' ].some(
		( key ) => Array.isArray( rule?.[ key ] ) && rule[ key ].length > 0
	);
}

/**
 * Check a draft before saving; same rules as the server (rest-api.md §13a).
 *
 * @param {Object} draft Draft.
 * @return {Object<string, string>} Field => message (empty when fine).
 */
export function validateDraft( draft ) {
	const errors = {};
	const name = String( draft?.name || '' ).trim();
	if ( ! name || name.length > 100 ) {
		errors.name = __(
			'Enter a name of 1 to 100 characters.',
			'editorialorbit'
		);
	}
	if ( ! /^[a-z0-9-]{1,60}$/.test( String( draft?.slug || '' ) ) ) {
		errors.slug = __(
			'Use 1 to 60 lower-case letters, numbers and hyphens.',
			'editorialorbit'
		);
	}
	if ( ! ( draft?.formats || [] ).some( ( f ) => FORMATS.includes( f ) ) ) {
		errors.formats = __( 'Choose at least one format.', 'editorialorbit' );
	}
	const rule = Boolean( draft?.useRule ) && ruleHasConditions( draft?.rule );
	if ( ! draft?.targeted && ! rule ) {
		errors.selection = __(
			'Choose tasks that add this feed, a rule, or both.',
			'editorialorbit'
		);
	}
	const count = Number( draft?.item_count );
	if ( ! Number.isInteger( count ) || count < 1 || count > 100 ) {
		errors.item_count = __(
			'Enter a number from 1 to 100.',
			'editorialorbit'
		);
	}
	return errors;
}

/**
 * The request body of a draft (`POST /feeds`, `PATCH /feeds/{id}`).
 *
 * @param {Object} draft Draft.
 * @return {Object} Body.
 */
export function bodyFromDraft( draft ) {
	const ints = ( list ) =>
		( list || [] ).map( Number ).filter( ( id ) => id > 0 );
	const useRule = Boolean( draft.useRule ) && ruleHasConditions( draft.rule );
	return {
		name: String( draft.name || '' ).trim(),
		slug: String( draft.slug || '' ),
		formats: FORMATS.filter( ( f ) =>
			( draft.formats || [] ).includes( f )
		),
		selection: {
			targeted: Boolean( draft.targeted ),
			rule: useRule
				? {
						campaign: ints( draft.rule.campaign ),
						include_sub_campaigns:
							draft.rule.include_sub_campaigns !== false,
						label: [ ...( draft.rule.label || [] ) ],
						category: ints( draft.rule.category ),
						site: ints( draft.rule.site ),
				  }
				: null,
		},
		item_count: Number( draft.item_count ),
		content_mode: draft.content_mode === 'full' ? 'full' : 'excerpt',
		include_image: Boolean( draft.include_image ),
		extensions: {
			labels: [ ...( draft.extensions?.labels || [] ) ],
			fields: [ ...( draft.extensions?.fields || [] ) ],
		},
		visibility: draft.visibility === 'private' ? 'private' : 'public',
	};
}

/**
 * Server field errors mapped to the form's keys (`selection.rule` → `selection`).
 *
 * @param {Object<string, string>|null} params `data.params`.
 * @return {Object<string, string>} Field => message.
 */
export function formErrors( params ) {
	const out = {};
	for ( const [ key, message ] of Object.entries( params || {} ) ) {
		out[ key.split( '.' )[ 0 ] ] = message;
	}
	return out;
}

/**
 * The name of a format.
 *
 * @param {string} format `rss`, `atom` or `json`.
 * @return {string} Name.
 */
export function formatName( format ) {
	switch ( format ) {
		case 'rss':
			return __( 'RSS 2.0', 'editorialorbit' );
		case 'atom':
			return __( 'Atom 1.0', 'editorialorbit' );
		case 'json':
			return __( 'JSON Feed 1.1', 'editorialorbit' );
		default:
			return format;
	}
}

/**
 * The short chip text of a format.
 *
 * @param {string} format Format.
 * @return {string} Text.
 */
export function formatChip( format ) {
	switch ( format ) {
		case 'rss':
			return __( 'RSS', 'editorialorbit' );
		case 'atom':
			return __( 'Atom', 'editorialorbit' );
		case 'json':
			return __( 'JSON', 'editorialorbit' );
		default:
			return format;
	}
}

/**
 * What goes in a feed, in a few words (the list's Source column).
 *
 * @param {Object} feed Feed from `GET /feeds` (`source: {targeted, rule}`).
 * @return {string} Summary.
 */
export function sourceSummary( feed ) {
	const targeted = Boolean( feed?.source?.targeted );
	const rule = Boolean( feed?.source?.rule );
	if ( targeted && rule ) {
		return __( 'Tasks that add it and a rule', 'editorialorbit' );
	}
	if ( rule ) {
		return __( 'Posts that match a rule', 'editorialorbit' );
	}
	return __( 'Tasks that add it', 'editorialorbit' );
}

/**
 * "12 posts now".
 *
 * @param {number} count Items now.
 * @return {string} Text.
 */
export function postsNow( count ) {
	const n = Number( count || 0 );
	return sprintf(
		/* translators: %d: number of posts in the feed now. */
		_n( '%d post now', '%d posts now', n, 'editorialorbit' ),
		n
	);
}

/**
 * Visibility words.
 *
 * @param {Object} feed Feed.
 * @return {string} Words.
 */
export function visibilityLabel( feed ) {
	if ( feed?.visibility !== 'private' ) {
		return __( 'Anyone with the link', 'editorialorbit' );
	}
	return feed.token_last4
		? sprintf(
				/* translators: %s: last 4 characters of the private link's key. */
				__( 'Private link …%s', 'editorialorbit' ),
				feed.token_last4
		  )
		: __( 'Private link', 'editorialorbit' );
}

/**
 * The path part of a feed URL, for the list ("/feed/eo/partner-newsletter").
 *
 * @param {Object} feed Feed with `urls`.
 * @return {string} Path.
 */
export function feedPath( feed ) {
	const first = Object.values( feed?.urls || {} )[ 0 ];
	if ( ! first ) {
		return '';
	}
	try {
		const url = new URL( first );
		const slug = url.searchParams.get( 'eorb_feed' );
		return slug
			? `/?eorb_feed=${ slug }`
			: url.pathname.replace( /\.(rss|atom|json)$/, '' );
	} catch {
		return '';
	}
}

/**
 * The confirm sentence of Delete feed.
 *
 * @param {Object} feed Feed (`targets` = task destinations).
 * @return {string} Sentence.
 */
export function deleteSentence( feed ) {
	const targets = Number( feed?.targets || 0 );
	const gone = __(
		'Its addresses stop working for readers.',
		'editorialorbit'
	);
	if ( ! targets ) {
		return gone;
	}
	return (
		gone +
		' ' +
		sprintf(
			/* translators: %d: number of tasks. */
			_n(
				'%d task will show it as Removed.',
				'%d tasks will show it as Removed.',
				targets,
				'editorialorbit'
			),
			targets
		)
	);
}
