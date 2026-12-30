/**
 * The managed-post notice `post.php` opens (M1-T89, SCR-WF-08): mounts ManagedPostNotice over the
 * server-rendered notice `Workflows/Editor/ManagedPostNotice` prints in `#eo-managed-post`
 * (data in `data-eo-managed`). Without JavaScript the server's version stays and works.
 *
 * **Edit in WordPress instead…** opens SCR-WF-07 in place (M1-T90); once the post is moved,
 * WordPress opens its editor (`editorUrl`).
 */
import { useState } from '@wordpress/element';
import { mount } from '@editorialorbit/ui/wp';
import { createApi } from '../common/api';
import {
	MoveToWordPressDialog,
	moveCalls,
} from '../task/write/MoveToWordPress';
import { ManagedPostNotice } from './ManagedPostNotice';
import './managed-post-notice.scss';

/**
 * The notice with the "Edit in WordPress instead" dialog.
 *
 * @param {Object}   props
 * @param {Object}   props.data   Notice data from the server.
 * @param {Object}   props.calls  moveCalls().
 * @param {Function} props.reload Opens WordPress's editor.
 * @return {Element} Notice.
 */
export function ManagedPostScreen( { data, calls, reload } ) {
	const [ open, setOpen ] = useState( false );

	return (
		<>
			<ManagedPostNotice
				data={ data }
				onDetach={ data.taskId ? () => setOpen( true ) : undefined }
			/>
			{ data.taskId && (
				<MoveToWordPressDialog
					open={ open }
					onOpenChange={ setOpen }
					sites={ Math.max( 0, ( data.summary?.sites || 0 ) - 1 ) }
					onConfirm={ async ( reason ) => {
						await calls.detach( data.taskId, reason );
						reload();
					} }
				/>
			) }
		</>
	);
}

const node = document.getElementById( 'eo-managed-post' );

if ( node ) {
	let data = null;
	try {
		data = JSON.parse( node.dataset.eoManaged || 'null' );
	} catch {
		data = null;
	}

	if ( data ) {
		mount(
			node,
			<ManagedPostScreen
				data={ data }
				calls={ moveCalls( createApi() ) }
				reload={ () => window.location.assign( data.editorUrl ) }
			/>
		);
	}
}
