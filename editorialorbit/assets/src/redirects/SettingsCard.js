/**
 * Redirect settings (SCR-SET-19): automatic redirects, and the other sites redirects may send
 * people to (administrators only, R907).
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Button,
	Card,
	FormField,
	Textarea,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { hostsFromText, serverErrors } from './utils';

/**
 * The card.
 *
 * @param {Object}   props
 * @param {Object}   props.overview `GET /redirects/overview`.
 * @param {Function} props.api      REST client.
 * @param {Function} props.onSaved  Called with the new overview.
 */
export default function SettingsCard( { overview, api, onSaved } ) {
	const toast = useToast();
	const settings = overview?.settings || {
		auto_redirects: true,
		allowed_hosts: [],
	};
	const [ hosts, setHosts ] = useState( settings.allowed_hosts.join( '\n' ) );
	const [ hostError, setHostError ] = useState( '' );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		setHosts( ( overview?.settings?.allowed_hosts || [] ).join( '\n' ) );
	}, [ overview?.settings?.allowed_hosts ] );

	const save = async ( data, message ) => {
		const next = await api( '/redirects/settings', {
			method: 'PUT',
			data,
		} );
		onSaved( next );
		toast.show( { variant: 'success', message } );
	};

	return (
		<Card
			className="eo-redirects__settings"
			title={ __( 'Settings', 'editorialorbit' ) }
			headingLevel={ 2 }
		>
			<Toggle
				checked={ settings.auto_redirects }
				onChange={ async ( checked ) => {
					try {
						await save(
							{ auto_redirects: checked },
							checked
								? __(
										'Automatic redirects on',
										'editorialorbit'
								  )
								: __(
										'Automatic redirects off',
										'editorialorbit'
								  )
						);
					} catch ( error ) {
						toast.show( {
							variant: 'error',
							message: errorMessage( error ),
						} );
					}
				} }
				label={ __(
					'Add a redirect when a published post’s address changes',
					'editorialorbit'
				) }
				description={ __(
					'Covers new slugs, new parent pages and dates in the address, whoever makes the change.',
					'editorialorbit'
				) }
			/>
			<FormField
				label={ __(
					'Other sites you may redirect to',
					'editorialorbit'
				) }
				help={
					overview?.can_edit_hosts
						? __(
								'One host per line, like shop.example.com. Redirects can always send people to this site.',
								'editorialorbit'
						  )
						: __(
								'Only an administrator can change this list.',
								'editorialorbit'
						  )
				}
				error={ hostError }
			>
				<Textarea
					value={ hosts }
					rows={ 3 }
					readOnly={ ! overview?.can_edit_hosts }
					onChange={ ( value ) => {
						setHosts( value );
						setHostError( '' );
					} }
					placeholder="shop.example.com"
					spellCheck={ false }
				/>
			</FormField>
			{ overview?.can_edit_hosts && (
				<div className="eo-redirects__settings-actions">
					<Button
						variant="secondary"
						loading={ saving }
						onClick={ async () => {
							setSaving( true );
							try {
								await save(
									{ allowed_hosts: hostsFromText( hosts ) },
									__( 'Sites saved', 'editorialorbit' )
								);
							} catch ( error ) {
								setHostError(
									serverErrors( error )?.allowed_hosts ||
										errorMessage( error )
								);
							} finally {
								setSaving( false );
							}
						} }
					>
						{ __( 'Save sites', 'editorialorbit' ) }
					</Button>
				</div>
			) }
		</Card>
	);
}
