/**
 * Campaign brief helpers (EO-BRF-008): file checks, the "no brief yet" answer, words for the
 * brief's source and for its History entries (`campaign.brief_updated`).
 */
import { __, sprintf } from '@wordpress/i18n';

export const PDF = 'application/pdf';
export const DOCX =
	'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

/** What the upload accepts (FileDrop `accept`). */
export const ACCEPT = [ PDF, DOCX, '.pdf', '.docx' ];

/** The three ways to add a brief, in the order the dialog offers them. */
export const SOURCES = [ 'template', 'written', 'upload' ];

/**
 * "20 MB".
 *
 * @param {number} bytes Bytes.
 * @return {string} Size.
 */
export function formatSize( bytes ) {
	const value = Number( bytes ) || 0;
	if ( value >= 1024 * 1024 ) {
		const mb = value / ( 1024 * 1024 );
		return `${
			mb >= 10 ? Math.round( mb ) : Math.round( mb * 10 ) / 10
		} MB`;
	}
	if ( value >= 1024 ) {
		return `${ Math.round( value / 1024 ) } KB`;
	}
	return `${ value } B`;
}

/**
 * SCR-PLAN-08's error: "This file can't be used as a brief. Upload a PDF or DOCX under 20 MB."
 *
 * @param {number} maxSize The site's upload size in bytes.
 * @return {string} Message.
 */
export function fileMessage( maxSize ) {
	return sprintf(
		/* translators: %s: the site's upload size, e.g. "20 MB". */
		__(
			'This file can’t be used as a brief. Upload a PDF or DOCX under %s.',
			'editorialorbit'
		),
		formatSize( maxSize )
	);
}

/**
 * Whether a file is a PDF or DOCX (by type, else by name).
 *
 * @param {File} file File.
 * @return {boolean} Usable.
 */
export function isBriefFile( file ) {
	if ( ! file ) {
		return false;
	}
	if ( file.type === PDF || file.type === DOCX ) {
		return true;
	}
	return /\.(pdf|docx)$/i.test( String( file.name || '' ) );
}

/**
 * The problem with a file, or '' when it can be uploaded.
 *
 * @param {File}   file    File.
 * @param {number} maxSize Bytes (0 = no check here; the server checks).
 * @return {string} Message, or ''.
 */
export function fileProblem( file, maxSize ) {
	if ( ! isBriefFile( file ) || ( maxSize > 0 && file.size > maxSize ) ) {
		return fileMessage( maxSize );
	}
	return '';
}

/**
 * `GET /campaigns/{id}/brief` answered `404 eorb_no_brief`: what Add brief needs.
 *
 * @param {Object} error Rejected call.
 * @return {{templates: Array, canEdit: boolean}|null} Details, or null for other errors.
 */
export function noBrief( error ) {
	if ( error?.code !== 'eorb_no_brief' ) {
		return null;
	}
	return {
		templates: Array.isArray( error.data?.templates )
			? error.data.templates
			: [],
		canEdit: Boolean( error.data?.can_edit ),
	};
}

/**
 * The campaign payload already says there is no brief (`has_brief: false`, R565): what Add
 * brief needs, without asking `GET /campaigns/{id}/brief` for its 404.
 *
 * @param {Object}  [start]          `{hasBrief, templates, canEdit}` from the campaign.
 * @param {boolean} [start.hasBrief] `has_brief`; anything but `false` means "ask".
 * @return {{templates: Array, canEdit: boolean}|null} Details, or null to ask the server.
 */
export function emptyFromCampaign( start ) {
	if ( start?.hasBrief !== false ) {
		return null;
	}
	return {
		templates: Array.isArray( start.templates ) ? start.templates : [],
		canEdit: Boolean( start.canEdit ),
	};
}

/**
 * Whether the brief is an uploaded PDF.
 *
 * @param {Object} brief Brief.
 * @return {boolean} PDF.
 */
export function isPdf( brief ) {
	return brief?.source === 'upload' && brief.document?.mime === PDF;
}

/**
 * Whether the brief is an uploaded DOCX.
 *
 * @param {Object} brief Brief.
 * @return {boolean} DOCX.
 */
export function isDocx( brief ) {
	return brief?.source === 'upload' && brief.document?.mime === DOCX;
}

/**
 * Where the brief came from, for its byline.
 *
 * @param {Object} brief Brief.
 * @return {string} Text.
 */
export function sourceText( brief ) {
	if ( brief?.source === 'template' ) {
		return brief.template?.name
			? sprintf(
					/* translators: %s: brief template name. */
					__( 'From the template “%s”', 'editorialorbit' ),
					brief.template.name
			  )
			: __( 'From a template', 'editorialorbit' );
	}
	if ( brief?.source === 'upload' ) {
		return __( 'Uploaded document', 'editorialorbit' );
	}
	return __( 'Written brief', 'editorialorbit' );
}

/**
 * Words for a `campaign.brief_updated` History entry: "Added the campaign brief" or the
 * server's label, then how it was made, the file and the version.
 *
 * @param {Object} entry Activity entry.
 * @return {{label?: string, detail: string}} Words.
 */
export function describeBriefEntry( entry ) {
	const after = entry?.after || {};
	const meta = entry?.meta || {};
	const source = meta.source || after.source;
	const parts = [];
	if ( source === 'template' ) {
		parts.push( __( 'From a template', 'editorialorbit' ) );
	} else if ( source === 'upload' ) {
		parts.push(
			meta.filename
				? sprintf(
						/* translators: %s: file name. */
						__( 'Uploaded %s', 'editorialorbit' ),
						meta.filename
				  )
				: __( 'Uploaded a document', 'editorialorbit' )
		);
	} else if ( source === 'written' ) {
		parts.push( __( 'Written', 'editorialorbit' ) );
	}
	if ( meta.origin === 'template' ) {
		parts.push( __( 'from the campaign template', 'editorialorbit' ) );
	}
	if ( meta.version ) {
		parts.push(
			/* translators: %d: brief version number. */
			sprintf( __( 'Version %d', 'editorialorbit' ), meta.version )
		);
	}
	const words = { detail: parts.join( ' · ' ) };
	if ( meta.created ) {
		words.label = __( 'Added the campaign brief', 'editorialorbit' );
	} else if ( entry?.before?.source && entry.before.source !== source ) {
		words.label = __( 'Replaced the campaign brief', 'editorialorbit' );
	}
	return words;
}

/**
 * The templates a campaign brief can start from, as the server offers them: brief templates
 * whose target is `campaign`, then the built-in Standard brief, each with its shown sections
 * in order (`GET /brief-templates` items).
 *
 * @param {Array} list Brief templates.
 * @return {Array<{key: string, name: string, sections: Array}>} Templates.
 */
export function campaignTemplates( list ) {
	const shown = ( template ) => ( {
		key: template.key,
		name: template.name,
		sections: ( template.sections || [] )
			.filter( ( section ) => section.enabled !== false )
			.sort( ( a, b ) => ( a.position || 0 ) - ( b.position || 0 ) ),
	} );
	const all = Array.isArray( list ) ? list : [];
	const standard = all.find( ( template ) => template.key === 'standard' );
	return [
		...all
			.filter(
				( template ) =>
					template.target === 'campaign' &&
					template.key !== 'standard'
			)
			.map( shown ),
		...( standard ? [ shown( standard ) ] : [] ),
	];
}

/**
 * "Objective · Audience · Key messages".
 *
 * @param {Object} template Template.
 * @return {string} Section names.
 */
export function sectionNames( template ) {
	return ( template?.sections || [] )
		.map( ( section ) => section.label )
		.filter( Boolean )
		.join( ' · ' );
}
