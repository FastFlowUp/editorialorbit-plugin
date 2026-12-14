/**
 * The blocked-terms warning after Submit for review, Complete or Approve (EO-SET-015 AC2,
 * TC-SET-015d): the run answer's `warnings.blocked_terms[]`, read through an apiFetch
 * middleware so the step dialogs need no change. It warns; it never blocks.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Dialog } from '@editorialorbit/ui';

const listeners = new Set();

/**
 * Show the warning.
 *
 * @param {Array}  lines  `warnings.blocked_terms`.
 * @param {string} action `submit`, `complete` or `approve`.
 */
export function showBlockedTerms( lines, action ) {
	listeners.forEach( ( listener ) => listener( { lines, action } ) );
}

/**
 * Field names in words.
 *
 * @param {string} field Field key.
 * @return {string} Words.
 */
function fieldName( field ) {
	return (
		{
			title: __( 'title', 'editorialorbit' ),
			body: __( 'text', 'editorialorbit' ),
			excerpt: __( 'excerpt', 'editorialorbit' ),
			seo_title: __( 'search title', 'editorialorbit' ),
			seo_description: __( 'search description', 'editorialorbit' ),
		}[ field ] || field
	);
}

export function WarningHost() {
	const [ state, setState ] = useState( null );
	useEffect( () => {
		listeners.add( setState );
		return () => listeners.delete( setState );
	}, [] );
	if ( ! state ) {
		return null;
	}
	const count = state.lines.length;
	return (
		<Dialog
			open
			onOpenChange={ ( open ) => ! open && setState( null ) }
			size="md"
			title={ sprintf(
				/* translators: %d: number of words. */
				_n(
					'%d word to avoid',
					'%d words to avoid',
					count,
					'editorialorbit'
				),
				count
			) }
			description={
				state.action === 'approve'
					? __(
							'Approved. These words are on the Brand rules list:',
							'editorialorbit'
					  )
					: __(
							'Sent on. These words are on the Brand rules list:',
							'editorialorbit'
					  )
			}
			cancelLabel={ __( 'Close', 'editorialorbit' ) }
		>
			<ul className="eo-brand-warning">
				{ state.lines.map( ( line ) => (
					<li key={ line.term } className="eo-brand-warning__item">
						<strong>“{ line.quote }”</strong>
						{ line.reason && <span> · { line.reason }</span> }
						{ line.replacement && (
							<span>
								{ ' · ' }
								{ sprintf(
									/* translators: %s: the better word. */
									__( 'write “%s”', 'editorialorbit' ),
									line.replacement
								) }
							</span>
						) }
						<span className="eo-brand-warning__where">
							{ sprintf(
								/* translators: 1: times found, 2: where (title, text…). */
								_n(
									'%1$d time, in the %2$s',
									'%1$d times, in the %2$s',
									line.count,
									'editorialorbit'
								),
								line.count,
								( line.fields || [] )
									.map( fieldName )
									.join( ', ' )
							) }
						</span>
					</li>
				) ) }
			</ul>
		</Dialog>
	);
}
