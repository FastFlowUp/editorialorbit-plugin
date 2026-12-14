/**
 * Clean slots for the parts of the task page that later tasks fill: Comments (M1-T38).
 * Each says in one sentence what will be there. Write (M1-T79, write/WriteTab.js), Details
 * (M1-T71, details/DetailsTab.js), Publish (M1-T95, publish/PublishTab.js), Related
 * (M1-T74, related/RelatedView.js) and Files (M1-T75, files/FilesPanel.js) are filled.
 */
import { __ } from '@wordpress/i18n';
import { EmptyState } from '@editorialorbit/ui';

/**
 * What each slot says, by key.
 *
 * @return {Object<string, {title: string, message: string}>} Copy.
 */
export function slotCopy() {
	return {
		comments: {
			title: __( 'Comments come next', 'editorialorbit' ),
			message: __(
				'Comments and @mentions on this task will show here.',
				'editorialorbit'
			),
		},
	};
}

/**
 * A "coming next" state for a slot.
 *
 * @param {Object} props
 * @param {string} props.slot Slot key (see slotCopy()); unknown keys (add-on tabs) get a
 *                            general sentence.
 */
export function ComingNext( { slot } ) {
	const copy = slotCopy()[ slot ] || {
		title: '',
		message: __(
			'This section isn’t available on this site yet.',
			'editorialorbit'
		),
	};
	return (
		<EmptyState
			size="inline"
			headingLevel={ 3 }
			className="eo-task-page__slot"
			data-slot={ slot }
			title={ copy.title || undefined }
			message={ copy.message }
		/>
	);
}
