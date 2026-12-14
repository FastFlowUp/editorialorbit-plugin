/**
 * Open and close Choose featured image, keeping the address in step (url.js).
 */
import { useCallback, useState } from '@wordpress/element';
import { writeDialogUrl } from './url';

/**
 * @param {string} [initial] Tab to open on at once (from the address), or ''.
 * @return {{open: boolean, tab: string, files: File[]|undefined, show: Function, onOpenChange: Function}} Chooser.
 */
export function useChooser( initial = '' ) {
	const [ state, setState ] = useState( () => ( {
		open: Boolean( initial ),
		tab: initial,
		files: undefined,
	} ) );

	const show = useCallback( ( tab = '', files ) => {
		setState( { open: true, tab, files } );
		writeDialogUrl( files?.length ? 'upload' : tab || 'library' );
	}, [] );

	const onOpenChange = useCallback( ( next ) => {
		if ( ! next ) {
			setState( ( previous ) => ( {
				...previous,
				open: false,
				files: undefined,
			} ) );
			writeDialogUrl( '' );
		}
	}, [] );

	return { ...state, show, onOpenChange };
}
