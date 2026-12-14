/**
 * The network's one setting, "Sites can use their own provider" (EO-SSO-017):
 * `PUT /network/sso/settings`.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Card, Toggle, useToast } from '@editorialorbit/ui';
import { errorMessage } from '../settings/api';

/**
 * @param {Object}   props
 * @param {Function} props.api     REST fetcher (not mapped).
 * @param {boolean}  props.initial Stored value.
 */
export function NetworkRules( { api, initial } ) {
	const toast = useToast();
	const [ allow, setAllow ] = useState( initial );
	const [ busy, setBusy ] = useState( false );

	const change = async ( next ) => {
		setBusy( true );
		try {
			const result = await api( '/network/sso/settings', {
				method: 'PUT',
				data: { allow_site_override: next },
			} );
			setAllow( result?.allow_site_override === true );
			toast.show( {
				variant: 'success',
				message: next
					? __(
							'Sites can now use their own sign-in provider.',
							'editorialorbit'
					  )
					: __(
							'Every site now uses the network’s sign-in provider.',
							'editorialorbit'
					  ),
			} );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card
			as="section"
			title={ __( 'Sites on this network', 'editorialorbit' ) }
			headingLevel={ 2 }
		>
			<Toggle
				variant="trailing"
				label={ __(
					'Sites can use their own provider',
					'editorialorbit'
				) }
				description={ __(
					'Off: every site uses the network’s provider. Require single sign-on and the emergency admin are still chosen on each site.',
					'editorialorbit'
				) }
				checked={ allow }
				disabled={ busy }
				onChange={ change }
			/>
		</Card>
	);
}
