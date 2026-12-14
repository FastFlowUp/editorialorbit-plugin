/*
 * Settings › Single sign-on components (SCR-SSO-01, SCR-SSO-02).
 *
 * @covers TC-SSO-004  (unit part) Okta's words on step 2 of the wizard.
 * @covers TC-SSO-004b (unit part) Google Workspace: protocol locked to SAML and the note about
 *         automatic account updates.
 * @covers TC-SSO-016  (unit part) the new key shows once; the dialog closes only after Copy or
 *         "I've copied it".
 * @covers TC-SSO-008e (unit part) the wp-config notice.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { fireEvent, render, screen } from '@testing-library/react';
import { KeyDialog } from '../provisioning/KeyDialog';
import { CopyStep, ProviderStep } from '../SetupWizard';
import { ConstantNotice } from '../SsoSection';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '../ConnectionsOverview', () => ( {} ) );
jest.mock( '../ConnectionPage', () => ( {} ) );
jest.mock( '../provisioning/ProvisioningPage', () => ( {} ) );
jest.mock( '../../settings/context', () => ( { useSettings: () => ( {} ) } ) );
jest.mock(
	'@editorialorbit/ui',
	() => {
		const Plain = ( { children } ) => <div>{ children }</div>;
		return {
			useToast: () => ( { show: jest.fn() } ),
			useConfirm: () => jest.fn(),
			useAnnounce: () => jest.fn(),
			Badge: ( { children } ) => <span>{ children }</span>,
			Banner: ( { title, children } ) => (
				<div role="status">
					<strong>{ title }</strong>
					<p>{ children }</p>
				</div>
			),
			Button: ( { children, onClick, disabled } ) => (
				<button type="button" onClick={ onClick } disabled={ disabled }>
					{ children }
				</button>
			),
			Card: Plain,
			Checklist: () => null,
			Combobox: () => null,
			Dialog: ( {
				title,
				description,
				children,
				onOpenChange,
				primaryAction,
				cancelLabel,
			} ) => (
				<div role="dialog" aria-label={ title }>
					<p>{ description }</p>
					{ children }
					<button
						type="button"
						onClick={ () => onOpenChange( false ) }
					>
						{ cancelLabel }
					</button>
					<button type="button" onClick={ primaryAction.onAction }>
						{ primaryAction.label }
					</button>
				</div>
			),
			Fold: Plain,
			FormField: ( { label, help, children } ) => (
				<div>
					<span>{ label }</span>
					{ children }
					{ help && <small>{ help }</small> }
				</div>
			),
			IconButton: () => null,
			IconChevronDown: null,
			IconChevronUp: null,
			IconClose: null,
			IconPlus: null,
			Input: ( { value, onChange, id, disabled } ) => (
				<input
					id={ id }
					value={ value || '' }
					disabled={ disabled }
					onChange={ ( e ) => onChange?.( e.target.value ) }
				/>
			),
			RadioGroup: ( { options, onChange } ) => (
				<div>
					{ options.map( ( o ) => (
						<button
							type="button"
							key={ o.value }
							onClick={ () => onChange( o.value ) }
						>
							{ o.value }
						</button>
					) ) }
				</div>
			),
			SegmentedControl: ( { value, disabled } ) => (
				<span
					data-testid="protocol"
					data-value={ value }
					data-disabled={ String( Boolean( disabled ) ) }
				/>
			),
			Select: () => null,
			SkeletonText: () => null,
			Stepper: () => null,
			Textarea: () => null,
			Toggle: () => null,
		};
	},
	{ virtual: true }
);

const presets = [
	{
		key: 'okta',
		name: 'Okta',
		protocols: [ 'saml', 'oidc' ],
		labels: {
			entity_id: 'Audience URI (SP Entity ID)',
			acs_url: 'Single sign-on URL',
			slo_url: 'Single Logout URL',
		},
		note: '',
	},
	{
		key: 'google',
		name: 'Google Workspace',
		protocols: [ 'saml' ],
		labels: {},
		note: 'Google Workspace can’t send automatic account updates to custom apps. People are created when they first sign in, and turned off when they’re removed from the app.',
	},
];

describe( 'wizard', () => {
	it( 'step 2 uses Okta’s words', () => {
		render(
			<CopyStep
				preset={ presets[ 0 ] }
				connection={ {
					protocol: 'saml',
					attribute_map: {
						email: 'email',
						first_name: 'firstName',
						last_name: 'lastName',
						groups: 'groups',
					},
					endpoints: {
						entity_id: 'https://lumen.com/eorb-sso/okta',
						acs_url: 'https://lumen.com/acs',
						slo_url: 'https://lumen.com/sls',
						metadata_url: 'https://lumen.com/meta',
					},
				} }
			/>
		);
		expect(
			screen.getByText( 'Audience URI (SP Entity ID)' )
		).toBeTruthy();
		expect( screen.getByText( 'Single sign-on URL' ) ).toBeTruthy();
		expect(
			screen.getByDisplayValue( 'https://lumen.com/eorb-sso/okta' )
		).toBeTruthy();
		expect( screen.getByText( 'Download our metadata' ) ).toBeTruthy();
		expect(
			screen.getByText( /email, firstName, lastName and groups/ )
		).toBeTruthy();
	} );

	it( 'Google Workspace locks SAML and explains automatic account updates', () => {
		const onCreate = jest.fn();
		render(
			<ProviderStep
				context={ { presets, siteName: 'Lumen' } }
				onCreate={ onCreate }
				busy={ false }
				readOnly={ false }
			/>
		);
		fireEvent.click( screen.getByText( 'google' ) );
		const protocol = screen.getByTestId( 'protocol' );
		expect( protocol.dataset.value ).toBe( 'saml' );
		expect( protocol.dataset.disabled ).toBe( 'true' );
		expect(
			screen.getByText( /can’t send automatic account updates/ )
		).toBeTruthy();
		fireEvent.click( screen.getByText( 'Continue' ) );
		expect( onCreate ).toHaveBeenCalledWith( {
			name: 'Lumen Google Workspace',
			protocol: 'saml',
			preset: 'google',
		} );
	} );
} );

describe( 'KeyDialog', () => {
	it( 'stays open until the key is copied or acknowledged', () => {
		const onClose = jest.fn();
		render(
			<KeyDialog
				created={ {
					key: 'eorb_scim_abc123',
					last4: 'c123',
					base_url: 'https://lumen.com/scim',
				} }
				provider="Okta"
				onClose={ onClose }
			/>
		);
		expect( screen.getByDisplayValue( 'eorb_scim_abc123' ) ).toBeTruthy();
		expect(
			screen.getByText(
				'You won’t see this key again. Paste it into Okta now.'
			)
		).toBeTruthy();
		fireEvent.click( screen.getByText( 'Close' ) );
		expect( onClose ).not.toHaveBeenCalled();
		fireEvent.click( screen.getByText( 'I’ve copied it' ) );
		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'ConstantNotice', () => {
	it( 'says single sign-on is off in wp-config.php', () => {
		render( <ConstantNotice /> );
		expect(
			screen.getByText( 'Single sign-on is turned off in wp-config.php.' )
		).toBeTruthy();
		expect( screen.getByText( /EORB_SSO_DISABLE/ ) ).toBeTruthy();
	} );
} );
