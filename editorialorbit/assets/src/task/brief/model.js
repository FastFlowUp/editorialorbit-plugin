/**
 * Pure helpers for the Brief panel and the brief form (M1-T47; EO-BRF-001, EO-BRF-007;
 * SCR-BRF-01, SCR-BRF-02, SCR-BRF-04). No React here, so every rule is unit tested.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** The section a brief can't be saved without (BriefService::OBJECTIVE). */
export const OBJECTIVE = 'objective';

/** The section holding a number (BriefTemplates::WORD_COUNT). */
export const WORD_COUNT = 'target_word_count';

/** The reference links "section" (BriefTemplates::LINKS): the brief's `links`, not a value. */
export const LINKS = 'links';

/** Most characters in a text section (BRF rule 4). */
export const MAX_SECTION_LENGTH = 10000;

/** Most reference links (BRF rule 4). */
export const MAX_LINKS = 20;

/** Most characters in a link label (BriefService). */
export const MAX_LABEL_LENGTH = 200;

/** Highest target word count the server accepts. */
export const MAX_WORD_COUNT = 100000;

/**
 * Whether the Briefs module is on for this task: the Task shape carries `brief_summary`
 * (null without a brief) only when the module is on and the person can read the brief
 * (rest-api.md §2, BRF rule 5).
 *
 * @param {Object|null} task Task.
 * @return {boolean} On.
 */
export function briefsOn( task ) {
	return Boolean(
		task && Object.prototype.hasOwnProperty.call( task, 'brief_summary' )
	);
}

/**
 * The "no brief yet" answer of `GET /tasks/{id}/brief` (`404 eorb_no_brief`), with the
 * template a new brief follows and whether this person may add one; null for other errors.
 *
 * @param {Object} error Rejected apiFetch error.
 * @return {{template: Object|null, canEdit: boolean}|null} Empty-brief data.
 */
export function noBrief( error ) {
	if ( error?.code !== 'eorb_no_brief' ) {
		return null;
	}
	return {
		template: error.data?.template || null,
		canEdit: Boolean( error.data?.can_edit ),
	};
}

/**
 * A section's label: from the template, else from its key ("key_messages" → "Key
 * messages", "custom_legal_notes" → "Legal notes").
 *
 * @param {string}      key      Section key.
 * @param {Object|null} template Template.
 * @return {string} Label.
 */
export function sectionLabel( key, template ) {
	if ( key === 'links' ) {
		return __( 'Reference links', 'editorialorbit' );
	}
	const found = ( template?.sections || [] ).find(
		( section ) => section.key === key
	);
	if ( found?.label ) {
		return found.label;
	}
	const words = String( key )
		.replace( /^custom_/, '' )
		.replace( /_/g, ' ' )
		.trim();
	return words ? words.charAt( 0 ).toUpperCase() + words.slice( 1 ) : key;
}

/**
 * The form's starting values: every template section (empty when the brief has no answer)
 * and the links, with one empty row to type in.
 *
 * @param {Object|null} template Template (`{sections[]}`).
 * @param {Object|null} brief    Brief, or null for a new one.
 * @return {{sections: Object<string, string>, links: Array<{url: string, label: string}>}} Values.
 */
export function formValues( template, brief ) {
	const sections = {};
	for ( const section of template?.sections || [] ) {
		if ( section.key === LINKS ) {
			continue;
		}
		const value = brief?.sections?.[ section.key ];
		sections[ section.key ] =
			value === undefined || value === null ? '' : String( value );
	}
	const links = ( brief?.links || [] ).map( ( link ) => ( {
		url: String( link.url || '' ),
		label: String( link.label || '' ),
	} ) );
	return { sections, links: links.length ? links : [ emptyLink() ] };
}

/**
 * An empty link row.
 *
 * @return {{url: string, label: string}} Row.
 */
export function emptyLink() {
	return { url: '', label: '' };
}

/**
 * The links worth sending: rows with a URL or a label, trimmed.
 *
 * @param {Array<{url: string, label: string}>} links Rows.
 * @return {Array<{url: string, label: string}>} Links.
 */
function filledLinks( links ) {
	return ( links || [] )
		.map( ( link ) => ( {
			url: String( link.url || '' ).trim(),
			label: String( link.label || '' ).trim(),
		} ) )
		.filter( ( link ) => link.url || link.label );
}

/**
 * `PUT /tasks/{id}/brief` body: every template section (an empty one clears it; sections
 * not in the template are left alone, so answers to removed sections are kept) and the
 * whole link list.
 *
 * @param {Object} values Form values.
 * @return {{sections: Object, links: Array}} Body.
 */
export function toPayload( values ) {
	const sections = {};
	for ( const [ key, raw ] of Object.entries( values.sections || {} ) ) {
		if ( key === LINKS ) {
			continue;
		}
		const value = String( raw ?? '' ).trim();
		if ( key === WORD_COUNT ) {
			sections[ key ] = value === '' ? '' : Number( value );
			continue;
		}
		sections[ key ] = value;
	}
	return { sections, links: filledLinks( values.links ) };
}

/**
 * Whether a URL is http or https with a host (BriefService::clean_links()).
 *
 * @param {string} url URL.
 * @return {boolean} Valid.
 */
export function isWebUrl( url ) {
	try {
		const parsed = new URL( String( url ) );
		return (
			[ 'http:', 'https:' ].includes( parsed.protocol ) &&
			Boolean( parsed.hostname )
		);
	} catch {
		return false;
	}
}

/**
 * The control ID of a field, for FormField and the error summary.
 *
 * @param {string} field `sections.objective`, `links.0.url`, `links`.
 * @return {string} DOM ID.
 */
export function fieldId( field ) {
	return `eo-brief-${ String( field ).replace( /[^a-z0-9_-]+/gi, '-' ) }`;
}

/**
 * Problems found before sending (the server checks again): the objective, the URLs, the
 * lengths and the word count.
 *
 * @param {Object} values Form values.
 * @return {Object<string, string>} Field (`sections.objective`, `links.0.url`) => message.
 */
export function validate( values ) {
	const errors = {};
	const sections = values.sections || {};
	if ( ! String( sections[ OBJECTIVE ] ?? '' ).trim() ) {
		errors[ `sections.${ OBJECTIVE }` ] = __(
			'Add the objective.',
			'editorialorbit'
		);
	}
	for ( const [ key, raw ] of Object.entries( sections ) ) {
		const value = String( raw ?? '' ).trim();
		if ( key === WORD_COUNT ) {
			if (
				value !== '' &&
				( ! /^\d+$/.test( value ) || Number( value ) > MAX_WORD_COUNT )
			) {
				errors[ `sections.${ key }` ] = __(
					'Enter a whole number of words.',
					'editorialorbit'
				);
			}
			continue;
		}
		if ( value.length > MAX_SECTION_LENGTH ) {
			errors[ `sections.${ key }` ] = sprintf(
				/* translators: %s: maximum number of characters. */
				__( 'Keep it under %s characters.', 'editorialorbit' ),
				MAX_SECTION_LENGTH.toLocaleString()
			);
		}
	}
	const rows = values.links || [];
	if ( filledLinks( rows ).length > MAX_LINKS ) {
		errors.links = sprintf(
			/* translators: %d: maximum number of links. */
			__( 'Add up to %d links.', 'editorialorbit' ),
			MAX_LINKS
		);
	}
	rows.forEach( ( link, index ) => {
		const url = String( link.url || '' ).trim();
		const label = String( link.label || '' ).trim();
		if ( ( url || label ) && ! isWebUrl( url ) ) {
			errors[ `links.${ index }.url` ] = __(
				'Enter a valid URL.',
				'editorialorbit'
			);
		}
		if ( label.length > MAX_LABEL_LENGTH ) {
			errors[ `links.${ index }.label` ] = sprintf(
				/* translators: %d: maximum number of characters. */
				__( 'Keep it under %d characters.', 'editorialorbit' ),
				MAX_LABEL_LENGTH
			);
		}
	} );
	return errors;
}

/**
 * Field errors from a `400 rest_invalid_param` answer (`data.params`). Link indexes are
 * those of the links sent, so they're mapped back to the form's rows.
 *
 * @param {Object} error  Rejected apiFetch error.
 * @param {Object} values The values that were sent.
 * @return {Object<string, string>} Field => message (empty when it isn't a field error).
 */
export function serverErrors( error, values ) {
	const params = error?.data?.params;
	if ( ! params || typeof params !== 'object' ) {
		return {};
	}
	// Row index in the form of each link that was sent.
	const rows = [];
	( values?.links || [] ).forEach( ( link, index ) => {
		if (
			String( link.url || '' ).trim() ||
			String( link.label || '' ).trim()
		) {
			rows.push( index );
		}
	} );
	const out = {};
	for ( const [ field, message ] of Object.entries( params ) ) {
		const match = /^links\.(\d+)\.(url|label)$/.exec( field );
		const key = match
			? `links.${ rows[ Number( match[ 1 ] ) ] ?? match[ 1 ] }.${
					match[ 2 ]
			  }`
			: field;
		out[ key ] = String( message );
	}
	return out;
}

/**
 * Errors as the error summary's list, in the order of the form.
 *
 * @param {Object<string, string>} errors   Field => message.
 * @param {Object|null}            template Template, for the section order.
 * @return {Array<{fieldId: string, message: string}>} Summary items.
 */
export function errorSummary( errors, template ) {
	const order = ( template?.sections || [] ).map(
		( section ) => `sections.${ section.key }`
	);
	const rank = ( field ) => {
		const index = order.indexOf( field );
		return index === -1 ? order.length : index;
	};
	return Object.keys( errors )
		.sort( ( a, b ) => rank( a ) - rank( b ) )
		.map( ( field ) => ( {
			fieldId: fieldId( field ),
			message: errors[ field ],
		} ) );
}

/**
 * The template's sections that have an answer, in order, ready to show.
 *
 * @param {Object} brief Brief.
 * @return {Array<{key: string, label: string, value: string}>} Filled sections.
 */
export function filledSections( brief ) {
	const out = [];
	for ( const section of brief?.template?.sections || [] ) {
		if ( section.key === LINKS ) {
			continue;
		}
		const value = brief.sections?.[ section.key ];
		if ( value === undefined || value === null || value === '' ) {
			continue;
		}
		out.push( {
			key: section.key,
			label: section.label || sectionLabel( section.key, null ),
			value:
				section.key === WORD_COUNT
					? wordsText( Number( value ) )
					: String( value ),
		} );
	}
	return out;
}

/**
 * Answers to sections no longer in the template ("Other (removed from template)").
 *
 * @param {Object} brief Brief.
 * @return {Array<{key: string, label: string, value: string}>} Sections.
 */
export function otherSections( brief ) {
	return Object.entries( brief?.other_sections || {} )
		.filter( ( [ , value ] ) => value !== '' && value !== null )
		.map( ( [ key, value ] ) => ( {
			key,
			label: sectionLabel( key, null ),
			value: String( value ),
		} ) );
}

/**
 * "1,200 words".
 *
 * @param {number} count Words.
 * @return {string} Text.
 */
export function wordsText( count ) {
	return sprintf(
		/* translators: %s: number of words. */
		_n( '%s word', '%s words', count, 'editorialorbit' ),
		Number( count ).toLocaleString()
	);
}

/**
 * The length meter against the target word count (SCR-BRF-02 "Length"), or null without a
 * target.
 *
 * @param {Object} brief Brief.
 * @param {number} words Words in the draft now.
 * @return {{value: number, max: number, text: string, over: boolean}|null} Meter.
 */
export function wordMeter( brief, words ) {
	const max = Number( brief?.sections?.[ WORD_COUNT ] || 0 );
	if ( ! max ) {
		return null;
	}
	const value = Math.max( 0, Number( words ) || 0 );
	return {
		value,
		max,
		over: value > max,
		text: sprintf(
			/* translators: 1: words in the draft, 2: target words. */
			__( '%1$s / %2$s words', 'editorialorbit' ),
			value.toLocaleString(),
			max.toLocaleString()
		),
	};
}

/**
 * Whether this person should see "Updated since you started": the server's flag, until
 * they open the brief (EO-BRF-007).
 *
 * @param {Object|null} brief Brief.
 * @return {boolean} Show it.
 */
export function showUpdatedNotice( brief ) {
	return Boolean( brief?.updated_since_start );
}

/**
 * Whether opening the brief should record it as seen (`POST …/brief/seen`).
 *
 * @param {Object|null} brief Brief.
 * @return {boolean} Mark seen.
 */
export function needsSeen( brief ) {
	return Boolean(
		brief && Number( brief.seen_version || 0 ) < Number( brief.version )
	);
}

/**
 * Where the reference links go in the form or the brief: the place of the `links` section
 * in the template, or -1 when the template hides them (EO-BRF-003).
 *
 * @param {Object|null} template Template (`{sections[]}`, enabled sections only).
 * @return {number} Index in `template.sections`, or -1.
 */
export function linksIndex( template ) {
	return ( template?.sections || [] ).findIndex(
		( section ) => section.key === LINKS
	);
}

/**
 * The sections a brief still needs before drafting starts, as "Legal notes, Audience"
 * (`missing_required` of the Brief, or `data.missing` of a `409 eorb_brief_incomplete`).
 *
 * @param {Array<{label?: string, key?: string}>} missing Missing items.
 * @return {string} Comma-separated labels.
 */
export function missingText( missing ) {
	return ( Array.isArray( missing ) ? missing : [] )
		.map( ( item ) => String( item?.label || item?.key || '' ) )
		.filter( Boolean )
		.join( ', ' );
}

/**
 * Whether the Brief opens beside the draft when the Write tab loads (EO-BRF-002 AC1,
 * TC-BRF-002j): a `rail=brief` link always opens it; otherwise it opens when the task has a
 * brief, unless the person closed it last time (`eorb_task_page_prefs.brief_panel_open`,
 * R151; true until they do).
 *
 * @param {Object}  args
 * @param {Object}  args.task     Task (`has_brief`, `brief_summary`).
 * @param {Object}  [args.prefs]  `task.prefs` from the boot data.
 * @param {boolean} [args.linked] The URL asks for the Brief (`briefLink().open`).
 * @return {boolean} Open it.
 */
export function briefOpenAtStart( { task, prefs, linked = false } ) {
	if ( ! briefsOn( task ) ) {
		return false;
	}
	if ( linked ) {
		return true;
	}
	return Boolean( task.has_brief ) && prefs?.brief_panel_open !== false;
}
