/**
 * "Run setup again" on Settings › General (EO-CORE-012, TC-CORE-012e): `POST /onboarding/reset`,
 * then the setup wizard opens at step 1 with the saved settings filled in.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, SettingsRow, useToast } from '@editorialorbit/ui';
import { useSettings } from '../context';
import { errorMessage } from '../api';

export function RunSetupAgain() {
	const { boot, api } = useSettings();
	const toast = useToast();
	const [ busy, setBusy ] = useState( false );
	const base = String( boot.adminUrl || '' ).replace( /\/?$/, '/' );

	const run = async () => {
		setBusy( true );
		try {
			await api( '/onboarding/reset', { method: 'POST' } );
			window.location.assign( `${ base }admin.php?page=eorb-welcome` );
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
			setBusy( false );
		}
	};

	return (
		<SettingsRow
			label={ __( 'Setup', 'editorialorbit' ) }
			help={ __(
				'Walk through the setup steps again. What you saved stays filled in.',
				'editorialorbit'
			) }
		>
			<Button variant="secondary" loading={ busy } onClick={ run }>
				{ __( 'Run setup again', 'editorialorbit' ) }
			</Button>
		</SettingsRow>
	);
}
