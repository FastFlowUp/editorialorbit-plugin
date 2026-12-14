/**
 * "Still needed" under the current step in the Steps panel (EO-WF-020, M1-T98): each label,
 * custom field or other thing the step needs before it can be submitted, completed or
 * approved, linked to where it's filled in.
 */
import { __ } from '@wordpress/i18n';
import { followMissing, missingHref, runMissing } from './required';

/**
 * @param {Object} props
 * @param {Object} props.task Task with `run.missing`.
 */
export function NeededList( { task } ) {
	const missing = runMissing( task );
	if ( ! missing.length ) {
		return null;
	}
	const here = typeof window === 'undefined' ? '' : window.location.href;

	return (
		<div
			className="eo-task-steps__needed"
			role="group"
			aria-labelledby="eo-task-steps-needed"
		>
			<p id="eo-task-steps-needed" className="eo-task-steps__label">
				{ __( 'Still needed at this step', 'editorialorbit' ) }
			</p>
			<ul className="eo-task-steps__needed-list">
				{ missing.map( ( item ) => {
					const href = missingHref( item, here );
					const name = item.label || item.key;
					return (
						<li key={ `${ item.type }:${ item.key }` }>
							{ href ? (
								<a
									href={ href }
									onClick={ ( event ) =>
										followMissing( event, href )
									}
								>
									{ name }
								</a>
							) : (
								name
							) }
						</li>
					);
				} ) }
			</ul>
		</div>
	);
}
