/**
 * Words for the task page's governance parts (EO-AI-014, EO-AI-015).
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * The brand-voice line of the Steps panel.
 *
 * @param {Object|null} row Latest `brand_voice` check (`GET /tasks/{id}/checks`).
 * @return {{tone: string, text: string}|null} Line, or null for none.
 */
export function brandVoiceLine( row ) {
	if ( ! row ) {
		return null;
	}
	switch ( row.status ) {
		case 'queued':
			return {
				tone: 'busy',
				text: __( 'Checking the brand voice…', 'editorialorbit' ),
			};
		case 'failed':
			return {
				tone: 'warn',
				text: __( 'Brand voice check didn’t run', 'editorialorbit' ),
			};
		case 'issues':
			return {
				tone: 'warn',
				text: sprintf(
					/* translators: %d: number of things to look at. */
					_n(
						'Brand voice: %d thing to look at',
						'Brand voice: %d things to look at',
						row.issues,
						'editorialorbit'
					),
					row.issues
				),
			};
		default:
			return {
				tone: 'ok',
				text: __( 'Brand voice: looks right', 'editorialorbit' ),
			};
	}
}

/**
 * A provenance record's part, in words.
 *
 * @param {string} part Stored part.
 * @return {string} Words.
 */
export function partLabel( part ) {
	const labels = {
		body: __( 'Text', 'editorialorbit' ),
		title: __( 'Title', 'editorialorbit' ),
		excerpt: __( 'Excerpt', 'editorialorbit' ),
		seo_title: __( 'Search title', 'editorialorbit' ),
		seo_description: __( 'Search description', 'editorialorbit' ),
		brief: __( 'Brief', 'editorialorbit' ),
		alt_text: __( 'Image description', 'editorialorbit' ),
		featured_image: __( 'Featured image', 'editorialorbit' ),
	};
	return labels[ part ] || part;
}
