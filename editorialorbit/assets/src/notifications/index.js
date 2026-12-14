/**
 * The bell drawer entry (M1-T14, SCR-CORE-02). Loaded on every wp-admin page that shows the
 * bell (`NotificationsServiceProvider::enqueue_drawer()`); mounts into the node
 * `AdminBarItem` prints next to the bell. The drawer itself renders into Orbit UI's portal.
 */
import { mount } from '@editorialorbit/ui/wp';
import { NotificationsDrawer } from './NotificationsDrawer';
import { urlAsksOpen } from './utils';
import './notifications.scss';

const node = document.getElementById( 'eo-notifications-drawer' );

if ( node ) {
	const unread = parseInt( node.dataset.unread || '0', 10 );
	mount(
		node,
		<NotificationsDrawer
			initialUnread={ Number.isFinite( unread ) ? unread : 0 }
			initialOpen={ urlAsksOpen( window.location.search ) }
		/>
	);
}
