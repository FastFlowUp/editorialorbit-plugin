/**
 * Instances in the account menu (M5-T42, EO-CORE-020, SCR-CORE-08). The group itself is
 * printed by `Core/Instance/InstancesMenu` with the admin bar (plain links, so it works without
 * JavaScript); this entry opens the Add and Edit list dialogs from **Add an instance…** and
 * **Edit list…**, saves with `PUT /me/instances` and redraws "Your list". Data comes from
 * `#eo-instances` (`data-eo-instances`), so opening the menu makes no request.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { mount } from '@editorialorbit/ui/wp';
import { createApi } from '../common/api';
import { AddInstanceDialog, EditListDialog } from './InstancesDialogs';
import { ADD_ID, EDIT_ID, GROUP_ID, labelGroup, redrawMenu } from './menu';
import { toBody } from './model';
import './instances.scss';

/**
 * The dialogs, opened from the menu's two action items.
 *
 * @param {Object} props         Props.
 * @param {Object} props.initial `{current, network, saved, starting}`.
 * @param {Object} props.api     REST client.
 * @return {Element} Dialogs.
 */
export function InstancesApp( { initial, api } ) {
	const [ data, setData ] = useState( initial );
	const [ open, setOpen ] = useState( null );
	const returnTo = useRef( null );

	useEffect( () => {
		const onClick = ( event ) => {
			const link = event.target?.closest?.(
				`#${ ADD_ID } > a, #${ EDIT_ID } > a`
			);
			if ( ! link ) {
				return;
			}
			event.preventDefault();
			returnTo.current = link;
			setOpen( link.parentElement.id === ADD_ID ? 'add' : 'edit' );
		};
		const group = document.getElementById( GROUP_ID );
		group?.addEventListener( 'click', onClick );
		return () => group?.removeEventListener( 'click', onClick );
	}, [] );

	const save = useCallback(
		async ( rows ) => {
			const result = await api( '/me/instances', {
				method: 'PUT',
				data: toBody( rows ),
			} );
			const next = {
				...data,
				saved: result.saved || [],
				starting: result.starting || data.starting || [],
			};
			setData( next );
			redrawMenu( next );
			return next;
		},
		[ api, data ]
	);

	const close = () => setOpen( null );

	return (
		<>
			<AddInstanceDialog
				open={ open === 'add' }
				onClose={ close }
				saved={ data.saved || [] }
				save={ save }
				finalFocus={ returnTo }
			/>
			<EditListDialog
				open={ open === 'edit' }
				onClose={ close }
				saved={ data.saved || [] }
				starting={ data.starting || [] }
				save={ save }
				finalFocus={ returnTo }
			/>
		</>
	);
}

const node = document.getElementById( 'eo-instances' );

if ( node ) {
	let data = null;
	try {
		data = JSON.parse( node.dataset.eoInstances || 'null' );
	} catch {
		data = null;
	}
	labelGroup();
	if ( data ) {
		mount( node, <InstancesApp initial={ data } api={ createApi() } /> );
	}
}
