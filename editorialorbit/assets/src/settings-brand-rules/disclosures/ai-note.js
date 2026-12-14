/**
 * Checks of the AI-use note form (EO-AI-016), the same limits as the server.
 */
import { __ } from '@wordpress/i18n';

export const AI_NOTE_MAX = 300;

/**
 * Field errors of the note.
 *
 * @param {Object} note `{text, when, min_share_pct}`.
 * @return {Object<string, string>} Errors by key.
 */
export function aiNoteErrors( note ) {
	const errors = {};
	const text = String( note?.text || '' ).trim();
	if ( ! text || text.length > AI_NOTE_MAX ) {
		errors.text = __(
			'Write the note in 1 to 300 characters.',
			'editorialorbit'
		);
	}
	const share = Number( note?.min_share_pct );
	if (
		( note?.when || 'share' ) === 'share' &&
		( ! Number.isInteger( share ) || share < 1 || share > 100 )
	) {
		errors.min_share_pct = __(
			'Enter a share from 1 to 100%.',
			'editorialorbit'
		);
	}
	return errors;
}
