/**
 * A background file (collection zip, usage CSV): the start route answers `202 {export_id}`,
 * then `GET /exports/{id}` is read every two seconds until it is done, failed or expired
 * (TC-LIB-004e, TC-LIB-008c).
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { errorMessage } from '../common/api';
import { exportState } from './model';

/** How often the export is read while it is built. */
export const EXPORT_POLL_MS = 2000;

const IDLE = { state: 'idle', url: '', error: '' };

/**
 * @param {Function} api REST client.
 * @return {{state: string, url: string, error: string, start: Function, reset: Function}} Export.
 */
export function useExport( api ) {
	const [ status, setStatus ] = useState( IDLE );
	const timer = useRef( 0 );
	const live = useRef( true );

	useEffect(
		() => () => {
			live.current = false;
			window.clearTimeout( timer.current );
		},
		[]
	);

	const follow = useCallback(
		( id ) => {
			timer.current = window.setTimeout( async () => {
				let row = null;
				try {
					row = await api( `/exports/${ id }` );
				} catch ( failure ) {
					if ( live.current ) {
						setStatus( {
							state: 'failed',
							url: '',
							error: errorMessage( failure ),
						} );
					}
					return;
				}
				if ( ! live.current ) {
					return;
				}
				const next = exportState( row );
				setStatus( next );
				if ( next.state === 'preparing' ) {
					follow( id );
				}
			}, EXPORT_POLL_MS );
		},
		[ api ]
	);

	/**
	 * @param {string} path   Start route.
	 * @param {Object} [data] Body.
	 * @return {Promise<boolean>} Whether it started.
	 */
	const start = useCallback(
		async ( path, data ) => {
			window.clearTimeout( timer.current );
			setStatus( { state: 'preparing', url: '', error: '' } );
			try {
				const answer = await api( path, { method: 'POST', data } );
				if ( ! answer?.export_id ) {
					throw new Error();
				}
				follow( answer.export_id );
				return true;
			} catch ( failure ) {
				if ( live.current ) {
					setStatus( {
						state: 'failed',
						url: '',
						error: errorMessage( failure ),
					} );
				}
				return false;
			}
		},
		[ api, follow ]
	);

	const reset = useCallback( () => {
		window.clearTimeout( timer.current );
		setStatus( IDLE );
	}, [] );

	return { ...status, start, reset };
}
