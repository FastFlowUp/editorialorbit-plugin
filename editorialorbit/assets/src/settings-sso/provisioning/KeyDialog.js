/**
 * The once-shown provisioning key (EO-SSO-016, TC-SSO-016): the key sits in a read-only field
 * with Copy; the dialog closes only after Copy or **I've copied it**.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Dialog, FormField, Input } from '@editorialorbit/ui';

/**
 * @param {Object}   props
 * @param {Object}   props.created  `{key, last4, base_url}` from `POST /sso/scim-keys`.
 * @param {string}   props.provider Provider product ("Okta").
 * @param {Function} props.onClose  Called once the key was copied.
 */
export function KeyDialog( { created, provider, onClose } ) {
	const [ copied, setCopied ] = useState( false );

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText( created.key );
			setCopied( true );
		} catch ( failure ) {
			// Select the text so it can be copied by hand.
			document.getElementById( 'eo-sso-new-key' )?.select?.();
		}
	};

	return (
		<Dialog
			open
			size="md"
			dismissOnScrim={ false }
			title={ __( 'Your new provisioning key', 'editorialorbit' ) }
			description={ sprintf(
				/* translators: %s: provider product, e.g. "Okta". */
				__(
					'You won’t see this key again. Paste it into %s now.',
					'editorialorbit'
				),
				provider
			) }
			onOpenChange={ ( open ) => {
				// Escape, Cancel and the scrim don't close it until the key was copied.
				if ( ! open && copied ) {
					onClose();
				}
			} }
			cancelLabel={ __( 'Close', 'editorialorbit' ) }
			primaryAction={ {
				label: __( 'I’ve copied it', 'editorialorbit' ),
				onAction: () => onClose(),
			} }
		>
			<FormField label={ __( 'Provisioning key', 'editorialorbit' ) }>
				<div className="eo-sso__inline">
					<Input
						id="eo-sso-new-key"
						aria-label={ __(
							'Provisioning key',
							'editorialorbit'
						) }
						variant="readonly"
						readOnly
						width="full"
						className="eo-sso__mono"
						value={ created.key }
					/>
					<Button variant="secondary" onClick={ copy }>
						{ copied
							? __( 'Copied', 'editorialorbit' )
							: __( 'Copy', 'editorialorbit' ) }
					</Button>
				</div>
			</FormField>
			{ created.base_url && (
				<FormField label={ __( 'Base address', 'editorialorbit' ) }>
					<Input
						variant="readonly"
						readOnly
						copyable
						width="full"
						className="eo-sso__mono"
						value={ created.base_url }
					/>
				</FormField>
			) }
		</Dialog>
	);
}
