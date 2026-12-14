/**
 * "This file matches {title}. Use existing · Keep both" (EO-LIB-006, TC-LIB-006b).
 */
import { useState, useSyncExternalStore } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Banner, Button, useToast } from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { duplicateNotices, resolveUpload } from './duplicates';

/**
 * The notices, in the folder pane.
 *
 * @param {Object} props
 * @param {Object} props.host Host; `host.use( existingId, newId )` swaps the file in the frame.
 */
export function DuplicateNotice( { host } ) {
	const notices = useSyncExternalStore(
		duplicateNotices.subscribe,
		duplicateNotices.getState
	);
	const [ busy, setBusy ] = useState( 0 );
	const toast = useToast();
	if ( ! notices.length ) {
		return null;
	}

	const resolve = async ( notice, action ) => {
		setBusy( notice.newId );
		try {
			const useId = await resolveUpload( notice, action );
			if ( action === 'use_existing' ) {
				host.use?.( useId, notice.newId );
			}
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__( 'Couldn’t sort out the duplicate.', 'editorialorbit' )
				),
			} );
		} finally {
			setBusy( 0 );
		}
	};

	return (
		<div className="eo-mf__notices">
			{ notices.map( ( notice ) => (
				<Banner
					key={ notice.newId }
					kind="warning"
					className="eo-mf__notice"
					actions={
						<>
							<Button
								size="sm"
								variant="secondary"
								loading={ busy === notice.newId }
								onClick={ () =>
									resolve( notice, 'use_existing' )
								}
							>
								{ __( 'Use existing', 'editorialorbit' ) }
							</Button>
							<Button
								size="sm"
								variant="tertiary"
								disabled={ busy === notice.newId }
								onClick={ () => resolve( notice, 'keep_both' ) }
							>
								{ __( 'Keep both', 'editorialorbit' ) }
							</Button>
						</>
					}
				>
					{ notice.title
						? sprintf(
								/* translators: %s: name of the file already in the Library. */
								__( 'This file matches %s.', 'editorialorbit' ),
								notice.title
						  )
						: __(
								'This file matches one already in the Library.',
								'editorialorbit'
						  ) }
				</Banner>
			) ) }
		</div>
	);
}
