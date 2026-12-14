/**
 * **✦ AI suggestions** in Choose featured image (SCR-WF-22, EO-WF-041, M3-T62): ranks up to 6
 * Library images for the draft (`POST /ai/featured-image`), each with a reason. Picking one
 * only puts it in the Selected panel; nothing is set until the person confirms. The footer says
 * whether 512-pixel thumbnails went with the request (`sent_thumbnails`).
 */
import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	EmptyState,
	SkeletonText,
} from '@editorialorbit/ui';
import { apiFromBoot, errorMessage } from '../common/api';
import { fromMedia } from '../task/featured/model';

/**
 * @param {Object}   props
 * @param {Object}   props.task   Task.
 * @param {Function} props.onPick `( image, source ) => void`.
 */
export function FeaturedSource( { task, onPick } ) {
	const ai = window.eorbAi || {};
	const [ state, setState ] = useState( {
		busy: false,
		data: null,
		error: '',
	} );
	const [ picking, setPicking ] = useState( 0 );

	const ask = async () => {
		setState( { busy: true, data: null, error: '' } );
		try {
			const data = await apiFromBoot()( '/ai/featured-image', {
				method: 'POST',
				data: { task_id: task.id },
			} );
			setState( { busy: false, data, error: '' } );
		} catch ( failure ) {
			setState( {
				busy: false,
				data: null,
				error: errorMessage( failure ),
			} );
		}
	};

	const pick = async ( suggestion ) => {
		setPicking( suggestion.attachment_id );
		try {
			const item = await apiFetch( {
				path: `/wp/v2/media/${ suggestion.attachment_id }?context=edit`,
			} );
			onPick( fromMedia( item ), 'ai' );
			apiFromBoot()( '/ai/decisions', {
				method: 'POST',
				data: {
					feature: 'featured_image',
					decision: 'accepted',
					task_id: task.id,
					part: 'featured_image',
					attachment_id: suggestion.attachment_id,
				},
			} ).catch( () => {} );
		} catch ( failure ) {
			setState( ( current ) => ( {
				...current,
				error: errorMessage( failure ),
			} ) );
		} finally {
			setPicking( 0 );
		}
	};

	return (
		<div className="eo-ai-featured">
			<p className="eo-ai-featured__help">
				{ __(
					'The AI reads the draft and the titles and descriptions of your Library images, then suggests the best fits. Images with expired rights or in the archive are left out.',
					'editorialorbit'
				) }
			</p>
			<Button
				variant="secondary"
				onClick={ ask }
				loading={ state.busy }
				disabled={ ! ai.ready || ai.capReached }
				disabledReason={
					ai.capReached
						? __(
								'This month’s AI limit has been reached',
								'editorialorbit'
						  )
						: __( 'AI isn’t set up yet', 'editorialorbit' )
				}
			>
				{ state.data
					? __( 'Suggest again', 'editorialorbit' )
					: __( 'Suggest images', 'editorialorbit' ) }
			</Button>
			{ state.busy && <SkeletonText lines={ 4 } /> }
			{ state.error && <Banner kind="error">{ state.error }</Banner> }
			{ state.data && state.data.suggestions.length === 0 && (
				<EmptyState
					size="inline"
					message={ __(
						'No Library image matches this draft yet. Upload one or choose from the Library.',
						'editorialorbit'
					) }
				/>
			) }
			{ state.data && state.data.suggestions.length > 0 && (
				<ul className="eo-ai-featured__grid">
					{ state.data.suggestions.map( ( suggestion ) => (
						<li key={ suggestion.attachment_id }>
							<Card padding="sm" className="eo-ai-featured__card">
								{ suggestion.thumb_url && (
									<img
										className="eo-ai-featured__thumb"
										src={ suggestion.thumb_url }
										alt={ suggestion.alt || '' }
									/>
								) }
								<p className="eo-ai-featured__title">
									{ suggestion.title }
								</p>
								<p className="eo-ai-featured__reason">
									{ suggestion.reason }
								</p>
								<Button
									size="sm"
									variant="secondary"
									loading={
										picking === suggestion.attachment_id
									}
									onClick={ () => pick( suggestion ) }
									aria-label={ sprintf(
										/* translators: %s: image title. */
										__( 'Use %s', 'editorialorbit' ),
										suggestion.title
									) }
								>
									{ __( 'Use this', 'editorialorbit' ) }
								</Button>
							</Card>
						</li>
					) ) }
				</ul>
			) }
			{ state.data && state.data.candidates > 0 && (
				<p className="eo-ai-featured__foot">
					{ state.data.sent_thumbnails
						? __(
								'Suggestions use small copies of the images, their titles and alt text.',
								'editorialorbit'
						  )
						: __(
								'Suggestions use image titles and alt text only.',
								'editorialorbit'
						  ) }
				</p>
			) }
		</div>
	);
}
