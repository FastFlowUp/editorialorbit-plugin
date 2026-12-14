/**
 * The featured image at the start of the Write tab's editor strip (SCR-WF-05, EO-WF-039):
 * a 40 × 24 thumbnail whose tooltip is its alt text; clicking it opens **Details** scrolled
 * to Featured image. Without alt text it has a small red dot and "Needs alt text". Without
 * an image, people who can edit the task get a dashed "Featured image" button (plus icon) that opens
 * Choose featured image on Library; others see nothing.
 */
import { __, sprintf } from '@wordpress/i18n';
import { IconPlus, Tooltip } from '@editorialorbit/ui';
import { followMissing } from '../required';
import { taskUrl } from '../url';
import { LazyFeaturedImageDialog as FeaturedImageDialog } from './LazyFeaturedImageDialog';
import { SECTION_ID, needsAlt } from './model';
import { useFeaturedImage } from './store';
import { useChooser } from './useChooser';
import './register';
import './featured.scss';

/**
 * The thumbnail button's accessible name.
 *
 * @param {Object} image FeaturedImage.
 * @return {string} "Featured image: {alt}" or "Featured image, needs alt text".
 */
export function thumbName( image ) {
	if ( needsAlt( image ) ) {
		return __( 'Featured image, needs alt text', 'editorialorbit' );
	}
	return sprintf(
		/* translators: %s: the featured image's alt text. */
		__( 'Featured image: %s', 'editorialorbit' ),
		image.alt
	);
}

/**
 * Go to Details › Featured image without a reload.
 *
 * @param {Event} event Click.
 */
export function openDetails( event ) {
	const url = new URL( taskUrl( window.location.href, { tab: 'details' } ) );
	url.hash = SECTION_ID;
	followMissing( event, url.toString() );
	if ( ! event.defaultPrevented ) {
		window.location.assign( url.toString() );
	}
}

/**
 * @param {Object}   props
 * @param {Object}   props.task      Task (`id`, `can.edit`).
 * @param {Function} props.api       Fetcher from createApi().
 * @param {Object}   [props.boot]    Boot data.
 * @param {Object}   [props.content] Loaded content (`featured_image`, `detached`).
 */
export function FeaturedThumb( { task, api, boot = {}, content } ) {
	const { status, image } = useFeaturedImage(
		task?.id,
		api,
		content ? content.featured_image ?? null : undefined
	);
	const editable = task?.can?.edit !== false && ! content?.detached;
	const chooser = useChooser();

	if ( ! task?.id || status !== 'ready' ) {
		return null;
	}

	if ( ! image ) {
		if ( ! editable ) {
			return null;
		}
		return (
			<>
				<button
					type="button"
					className="eo-featured-thumb eo-featured-thumb--add"
					onClick={ () => chooser.show( 'library' ) }
				>
					<IconPlus size={ 14 } aria-hidden="true" />
					{ __( 'Featured image', 'editorialorbit' ) }
				</button>
				<span
					className="eo-featured-thumb__divider"
					aria-hidden="true"
				/>
				<FeaturedImageDialog
					open={ chooser.open }
					onOpenChange={ chooser.onOpenChange }
					task={ task }
					boot={ boot }
					api={ api }
					initialTab={ chooser.tab }
				/>
			</>
		);
	}

	const missing = needsAlt( image );
	return (
		<>
			<Tooltip
				content={
					missing
						? __( 'Needs alt text', 'editorialorbit' )
						: image.alt
				}
				kind="description"
			>
				<button
					type="button"
					className="eo-featured-thumb"
					aria-label={ thumbName( image ) }
					data-needs-alt={ missing ? '' : undefined }
					onClick={ openDetails }
				>
					<img
						src={ image.thumb_url || image.full_url }
						alt=""
						width={ 40 }
						height={ 24 }
					/>
					{ missing && (
						<span
							className="eo-featured-thumb__dot"
							aria-hidden="true"
						/>
					) }
				</button>
			</Tooltip>
			<span className="eo-featured-thumb__divider" aria-hidden="true" />
		</>
	);
}

export default FeaturedThumb;
