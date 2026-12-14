/**
 * Image optimisation's parts of the task page's featured image (M3-T61, M3-T63; EO-WF-040,
 * EO-WF-046): the focal point and crop previews under Details, and the image sizes and focal
 * point in Edit image. Loaded after the task script (ImagesAssets) only while Image optimisation
 * is on, and plugged into its seams (`window.editorialOrbit.featuredImage`, task/featured/slots.js).
 */
import { apiFromBoot } from '../common/api';
import FeaturedPreviews from './FeaturedPreviews';
import { focalCentre, makeFocal, makeSizes } from './CropExtras';
import '../image-tools/image-tools.scss';
import './featured-image-pro.scss';

/**
 * Register every part.
 *
 * @param {Object}   seams `window.editorialOrbit.featuredImage`.
 * @param {Function} api   REST client.
 */
export function registerParts( seams, api ) {
	if ( ! seams ) {
		return;
	}
	function Previews( props ) {
		return <FeaturedPreviews { ...props } api={ api } />;
	}
	seams.registerPreviews?.( Previews );
	seams.registerCropExtras?.( {
		Sizes: makeSizes( api ),
		Focal: makeFocal( api ),
		centre: ( image, state ) => focalCentre( image, state, api ),
	} );
}

if ( typeof window !== 'undefined' ) {
	registerParts( window.editorialOrbit?.featuredImage, apiFromBoot() );
}
