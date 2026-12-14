/**
 * Publish tab › this site's card › **Meaningful update** (EO-CORE-024, M9-T06), on live posts
 * the person can edit. On: readers see "Updated" and the date it was turned on (when that is
 * later than publishing by the Settings threshold); `POST /posts/{id}/updated-date`. Off: the
 * publish date only; `DELETE`. **Mark again** moves the date to now after a later change.
 * Typo fixes never change it: saving and syncing don't touch the date.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Toggle, useDateAdapter } from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';

/**
 * @param {Object}   props
 * @param {Object}   props.task        Task (`post_id`, `post_updated_at`, `can.edit_post`).
 * @param {Function} props.api         Client.
 * @param {Function} props.onError     `( message ) => void`.
 * @param {Function} [props.onChanged] Reload the task.
 */
export function MeaningfulUpdate( { task, api, onError, onChanged } ) {
	const dates = useDateAdapter();
	const [ busy, setBusy ] = useState( false );
	const [ stamp, setStamp ] = useState( task.post_updated_at || null );
	const [ hidden, setHidden ] = useState( false );

	if ( ! task.post_id || ! task.can?.edit_post ) {
		return null;
	}

	const call = async ( method ) => {
		setBusy( true );
		try {
			const result = await api( `/posts/${ task.post_id }/updated-date`, {
				method,
			} );
			setStamp( result?.updated_at || null );
			setHidden( Boolean( result?.updated_at ) && ! result?.shown_at );
			onChanged?.();
		} catch ( error ) {
			onError(
				errorMessage(
					error,
					__( 'Couldn’t change the updated date.', 'editorialorbit' )
				)
			);
		} finally {
			setBusy( false );
		}
	};

	let help = __(
		'Turn on after a real change so readers see “Updated” with today’s date. Leave off for typo fixes.',
		'editorialorbit'
	);
	if ( stamp ) {
		help = sprintf(
			/* translators: %s: date of the last meaningful update. */
			__( 'Readers see “Updated %s”.', 'editorialorbit' ),
			dates?.format ? dates.format( stamp ) : stamp.slice( 0, 10 )
		);
		if ( hidden ) {
			help = __(
				'Marked. Readers see it once it’s later than the publish date by the time set in Settings › General.',
				'editorialorbit'
			);
		}
	}

	return (
		<div className="eo-publish-card__meaningful">
			<div className="eo-publish-card__meaningful-row">
				<Toggle
					label={ __( 'Meaningful update', 'editorialorbit' ) }
					checked={ Boolean( stamp ) }
					disabled={ busy }
					onChange={ ( on ) => call( on ? 'POST' : 'DELETE' ) }
				/>
				{ stamp && (
					<Button
						variant="ghost"
						size="sm"
						loading={ busy }
						onClick={ () => call( 'POST' ) }
					>
						{ __( 'Mark again now', 'editorialorbit' ) }
					</Button>
				) }
			</div>
			<p className="eo-publish-card__hint">{ help }</p>
		</div>
	);
}
