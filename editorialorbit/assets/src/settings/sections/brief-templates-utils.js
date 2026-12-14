/**
 * Pure helpers for Settings › Templates › Brief templates (SCR-BRF-03, EO-BRF-003, M1-T48).
 * No React here, so every rule is unit tested.
 *
 * A template is `{key, name, post_types[], target, sections:[{key, label, help, required,
 * enabled, position, custom}]}` (rest-api.md §5). The whole list is saved at once with
 * `PUT /brief-templates`; the order of `sections` is their order.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** The built-in template's key (BriefTemplates::STANDARD). */
export const STANDARD = 'standard';

/** The section every brief needs (always shown and required). */
export const OBJECTIVE = 'objective';

/** Most characters in a template name and a section label (settings-schema.md §1). */
export const MAX_NAME = 100;

/** Most characters in a section's help text. */
export const MAX_HELP = 255;

/**
 * Whether a section is the locked Objective.
 *
 * @param {Object} section Section.
 * @return {boolean} Locked.
 */
export function isLocked( section ) {
	return section?.key === OBJECTIVE;
}

/**
 * "10", "8 + 2 custom" (the list's Sections column, TC-BRF-003).
 *
 * @param {Object} template Template.
 * @return {string} Count.
 */
export function sectionsSummary( template ) {
	const shown = ( template?.sections || [] ).filter(
		( section ) => section.enabled !== false
	);
	const custom = shown.filter( ( section ) => section.custom ).length;
	const standard = shown.length - custom;
	if ( ! custom ) {
		return String( standard );
	}
	return sprintf(
		/* translators: 1: standard sections shown, 2: custom sections. */
		__( '%1$d + %2$d custom', 'editorialorbit' ),
		standard,
		custom
	);
}

/**
 * "Pages, Case studies"; "Default" for the built-in template; "None" otherwise.
 *
 * @param {Object}                template Template.
 * @param {Object<string,string>} labels   Post type => plural label.
 * @return {string} Content types.
 */
export function typesSummary( template, labels = {} ) {
	if ( template?.key === STANDARD ) {
		return __( 'Default', 'editorialorbit' );
	}
	const types = template?.post_types || [];
	if ( ! types.length ) {
		return __( 'None', 'editorialorbit' );
	}
	return types.map( ( slug ) => labels[ slug ] || slug ).join( ', ' );
}

/**
 * "Landing page brief · Pages · 8 + 2 custom" (one line, for announcements and tests).
 *
 * @param {Object}                template Template.
 * @param {Object<string,string>} labels   Post type => label.
 * @return {string} Line.
 */
export function templateLine( template, labels = {} ) {
	return [
		template.key === STANDARD
			? __( 'Standard brief', 'editorialorbit' )
			: template.name,
		typesSummary( template, labels ),
		sectionsSummary( template ),
	].join( ' · ' );
}

/**
 * A new template: the standard sections as the built-in template has them.
 *
 * @param {Object} standard The built-in template from `GET /brief-templates`.
 * @return {Object} Draft (no key: the server makes one from the name).
 */
export function newTemplate( standard ) {
	return {
		key: '',
		name: '',
		post_types: [],
		target: 'task',
		sections: ( standard?.sections || [] )
			.filter( ( section ) => ! section.custom )
			.map( ( section ) => ( { ...section } ) ),
	};
}

/**
 * Move a section up (-1) or down (+1) (SCR-BRF-03 a11y: Move up / Move down buttons).
 *
 * @param {Array}  sections Sections.
 * @param {number} index    Section to move.
 * @param {number} by       -1 or 1.
 * @return {Array} New order (the same list when it can't move).
 */
export function moveSection( sections, index, by ) {
	const to = index + by;
	if ( to < 0 || to >= sections.length ) {
		return sections;
	}
	const next = [ ...sections ];
	[ next[ index ], next[ to ] ] = [ next[ to ], next[ index ] ];
	return next;
}

/**
 * Change one section; Objective stays shown and required.
 *
 * @param {Array}  sections Sections.
 * @param {number} index    Section.
 * @param {Object} change   `{enabled?, required?, label?, help?}`.
 * @return {Array} Sections.
 */
export function changeSection( sections, index, change ) {
	return sections.map( ( section, at ) => {
		if ( at !== index ) {
			return section;
		}
		if ( isLocked( section ) ) {
			return section;
		}
		const next = { ...section, ...change };
		if ( change.enabled === false ) {
			next.required = false;
		}
		if ( change.required === true ) {
			next.enabled = true;
		}
		return next;
	} );
}

/**
 * A new custom section (its key is made by the server from the label).
 *
 * @return {Object} Section.
 */
export function newCustomSection() {
	return {
		key: '',
		label: '',
		help: '',
		required: false,
		enabled: true,
		custom: true,
	};
}

/**
 * Problems found before sending (the server checks again): the name, custom labels and the
 * lengths.
 *
 * @param {Object} template Template being edited.
 * @return {Object<string, string>} Field (`name`, `sections.3.label`) => message.
 */
export function validateTemplate( template ) {
	const errors = {};
	const name = String( template.name || '' ).trim();
	if ( template.key !== STANDARD ) {
		if ( ! name ) {
			errors.name = __( 'Give the template a name.', 'editorialorbit' );
		} else if ( name.length > MAX_NAME ) {
			errors.name = sprintf(
				/* translators: %d: most characters. */
				__( 'Keep it under %d characters.', 'editorialorbit' ),
				MAX_NAME
			);
		}
	}
	( template.sections || [] ).forEach( ( section, index ) => {
		if ( ! section.custom ) {
			return;
		}
		const label = String( section.label || '' ).trim();
		if ( ! label ) {
			errors[ `sections.${ index }.label` ] = __(
				'Give the section a label.',
				'editorialorbit'
			);
		} else if ( label.length > MAX_NAME ) {
			errors[ `sections.${ index }.label` ] = sprintf(
				/* translators: %d: most characters. */
				__( 'Keep it under %d characters.', 'editorialorbit' ),
				MAX_NAME
			);
		}
		if ( String( section.help || '' ).length > MAX_HELP ) {
			errors[ `sections.${ index }.help` ] = sprintf(
				/* translators: %d: most characters. */
				__( 'Keep it under %d characters.', 'editorialorbit' ),
				MAX_HELP
			);
		}
	} );
	return errors;
}

/**
 * The list to send with one template added, replaced or removed.
 *
 * @param {Array}       list    Saved templates.
 * @param {Object|null} edited  The template being saved (null to only remove).
 * @param {number}      [index] Its place in the list; -1 or absent to add it.
 * @return {Array} Templates for `PUT /brief-templates`.
 */
export function listWith( list, edited, index = -1 ) {
	const clean = ( template ) => ( {
		key: template.key || undefined,
		name: String( template.name || '' ).trim(),
		post_types: template.post_types || [],
		target: template.target || 'task',
		sections: ( template.sections || [] ).map( ( section ) => ( {
			key: section.key || undefined,
			label: section.custom
				? String( section.label || '' ).trim()
				: section.label,
			help: section.custom
				? String( section.help || '' ).trim()
				: section.help,
			required: Boolean( section.required ),
			enabled: section.enabled !== false,
		} ) ),
	} );
	const next = list.map( clean );
	if ( edited === null ) {
		return next.filter( ( _, at ) => at !== index );
	}
	if ( index >= 0 && index < next.length ) {
		next[ index ] = clean( edited );
	} else {
		next.push( clean( edited ) );
	}
	return next;
}

/**
 * Field errors of one template from a `400 rest_invalid_param` answer
 * (`templates.{index}.name`, `templates.{index}.sections.3.label`); errors about the list
 * (`templates`) come back under `form`.
 *
 * @param {Object} error Rejected apiFetch error.
 * @param {number} index The template's place in the list sent.
 * @return {Object<string, string>} Field => message.
 */
export function templateErrors( error, index ) {
	const params = error?.data?.params;
	if ( ! params || typeof params !== 'object' ) {
		return {};
	}
	const out = {};
	const prefix = `templates.${ index }.`;
	for ( const [ field, message ] of Object.entries( params ) ) {
		if ( field.startsWith( prefix ) ) {
			out[ field.slice( prefix.length ) ] = String( message );
		} else if (
			field === 'templates' ||
			field === `templates.${ index }`
		) {
			out.form = String( message );
		}
	}
	return out;
}

/**
 * "2 sections hidden".
 *
 * @param {Object} template Template.
 * @return {string} Text, empty when none are.
 */
export function hiddenText( template ) {
	const hidden = ( template?.sections || [] ).filter(
		( section ) => section.enabled === false
	).length;
	return hidden
		? sprintf(
				/* translators: %d: number of sections. */
				_n(
					'%d section hidden',
					'%d sections hidden',
					hidden,
					'editorialorbit'
				),
				hidden
		  )
		: '';
}
