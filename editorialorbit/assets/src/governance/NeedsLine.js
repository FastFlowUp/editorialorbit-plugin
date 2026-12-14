/**
 * The Write tab's "Needs: Sponsored note" line (EO-SET-018 AC4, SCR-SET-18 "In the editor"):
 * the disclosure rules that apply to the task, ticked once the note is in the text, or
 * "Added when published" for "Add it for me" rules.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { IconCheck } from '@editorialorbit/ui';
import { docText, needs } from '../common/disclosures';

const cache = new Map();

/**
 * @param {Object}   props
 * @param {Object}   props.task `{id, title}`.
 * @param {Object}   props.doc  Live doc.
 * @param {Function} props.api  REST client.
 */
export function NeedsLine( { task, doc, api } ) {
	const [ rules, setRules ] = useState( () => cache.get( task?.id ) || null );

	useEffect( () => {
		if ( ! task?.id || cache.has( task.id ) ) {
			return;
		}
		let live = true;
		api( `/brand-rules/disclosures?task_id=${ task.id }` )
			.then( ( list ) => {
				cache.set( task.id, Array.isArray( list ) ? list : [] );
				if ( live ) {
					setRules( cache.get( task.id ) );
				}
			} )
			.catch( () => live && setRules( [] ) );
		return () => {
			live = false;
		};
	}, [ task, api ] );

	const lines = useMemo(
		() =>
			needs( rules || [], `${ task?.title || '' }\n${ docText( doc ) }` ),
		[ rules, doc, task ]
	);

	if ( lines.length === 0 ) {
		return null;
	}

	return (
		<p className="eo-needs-line">
			<span className="eo-needs-line__label">
				{ __( 'Needs:', 'editorialorbit' ) }
			</span>
			{ lines.map( ( line ) => (
				<span
					key={ line.rule.id }
					className={ `eo-needs-line__item${
						line.present ? ' is-present' : ''
					}` }
				>
					{ line.present && ! line.added && (
						<IconCheck size={ 14 } aria-hidden="true" />
					) }
					{ line.added
						? sprintf(
								/* translators: %s: disclosure rule name. */
								__(
									'%s (added when published)',
									'editorialorbit'
								),
								line.rule.name
						  )
						: line.rule.name }
					{ line.present && ! line.added && (
						<span className="screen-reader-text">
							{ __( '(in the text)', 'editorialorbit' ) }
						</span>
					) }
				</span>
			) ) }
		</p>
	);
}

/** Forget the cached rules (tests). */
export function resetNeeds() {
	cache.clear();
}
