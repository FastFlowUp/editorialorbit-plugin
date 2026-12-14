/**
 * The safe-mode banner and the "What is this site?" dialog (SCR-CORE-06, SCR-CORE-07): mounts
 * InstanceBanner over the banner `Core/Instance/InstanceBanner` prints in
 * `#eo-instance-banner` (state in `data-eo-instance`) on any wp-admin page.
 */
import { mount } from '@editorialorbit/ui/wp';
import { createApi } from '../common/api';
import { InstanceBanner, instanceCalls } from './InstanceBanner';
import './instance.scss';

const node = document.getElementById( 'eo-instance-banner' );

if ( node ) {
	let data = null;
	try {
		data = JSON.parse( node.dataset.eoInstance || 'null' );
	} catch {
		data = null;
	}

	if ( data ) {
		mount(
			node,
			<InstanceBanner
				data={ data }
				calls={ instanceCalls( createApi() ) }
			/>
		);
	}
}
