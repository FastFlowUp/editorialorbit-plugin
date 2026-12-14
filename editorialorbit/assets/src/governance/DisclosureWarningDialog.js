/**
 * The missing-disclosure warning after Submit for review or Approve (EO-SET-018 AC2,
 * SCR-SET-18 "On submit/approve"): the notes the post still needs, each with **Add it**, which
 * puts the note at the rule's position as an undoable edit when the Write tab is open. It
 * never blocks: the step already went through.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Dialog } from '@editorialorbit/ui';
import { stripTags } from '../common/disclosures';
import { warningTitle } from './model';

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Close.
 * @param {Array}    props.missing      `warnings.disclosures`.
 */
export function DisclosureWarningDialog( { open, onOpenChange, missing } ) {
	const [ added, setAdded ] = useState( [] );
	const editor = window.editorialOrbit?.write?.editor?.() || null;
	const list = missing || [];

	const add = ( item ) => {
		if (
			editor?.insertParagraph?.(
				stripTags( item.text ).trim(),
				item.position
			)
		) {
			setAdded( ( current ) => [ ...current, item.rule_id ] );
		}
	};

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => {
				if ( ! next ) {
					setAdded( [] );
				}
				onOpenChange( next );
			} }
			title={ warningTitle( list ) }
			description={ __(
				'It went through. Add the note before it’s published, so readers see it.',
				'editorialorbit'
			) }
			size="md"
			cancelLabel={ __( 'Close', 'editorialorbit' ) }
		>
			<ul className="eo-disclosure-warning">
				{ list.map( ( item ) => (
					<li
						key={ item.rule_id }
						className="eo-disclosure-warning__item"
					>
						<div className="eo-disclosure-warning__text">
							<strong>{ item.name }</strong>
							<span>{ stripTags( item.text ) }</span>
						</div>
						{ added.includes( item.rule_id ) && (
							<span className="eo-disclosure-warning__added">
								{ __( 'Added', 'editorialorbit' ) }
							</span>
						) }
						{ ! added.includes( item.rule_id ) && editor && (
							<Button
								size="sm"
								variant="secondary"
								onClick={ () => add( item ) }
							>
								{ __( 'Add it', 'editorialorbit' ) }
							</Button>
						) }
						{ ! added.includes( item.rule_id ) && ! editor && (
							<span className="eo-disclosure-warning__hint">
								{ __(
									'Open Write to add it.',
									'editorialorbit'
								) }
							</span>
						) }
					</li>
				) ) }
			</ul>
		</Dialog>
	);
}
