/**
 * The image panels for one attachment: Image optimisation (SCR-IMG-05) and Focal point
 * (SCR-IMG-03). Mounted in the media modal's attachment details and, through
 * `window.editorialOrbit.imageTools.mount()`, in File details (SCR-LIB-03) and the task's
 * Files panel.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import FocalPointPanel from './FocalPointPanel';
import OptimisationPanel from './OptimisationPanel';

/**
 * @param {Object}   props
 * @param {number}   props.id  Attachment ID.
 * @param {Function} props.api REST client.
 */
export default function ImageTools( { id, api } ) {
	const [ image, setImage ] = useState( null );

	const load = useCallback( async () => {
		try {
			setImage( await api( `/images/${ id }` ) );
		} catch ( error ) {
			setImage( false );
		}
	}, [ api, id ] );

	useEffect( () => {
		load();
	}, [ load ] );

	if ( ! image ) {
		return null;
	}

	return (
		<div className="eo-img-tools">
			<OptimisationPanel image={ image } api={ api } onChange={ load } />
			{ image.can_edit && image.croppable && (
				<FocalPointPanel image={ image } api={ api } />
			) }
		</div>
	);
}
