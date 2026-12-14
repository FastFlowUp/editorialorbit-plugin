/**
 * The M5 parts of Settings › Sign-in (SCR-AUTH-07): Google and Microsoft set-up, who can sign
 * in with them, two-step verification, the emergency admin and sign-in link roles
 * (EO-AUTH-009…014, EO-AUTH-019, EO-AUTH-020).
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	Checkbox,
	CheckboxGroup,
	Combobox,
	IconBack,
	Input,
	RadioGroup,
	Select,
	SettingsRow,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../settings/api';
import {
	clientIdLooksRight,
	cleanDomains,
	newWebmail,
	toInt,
	twoStepCountText,
} from './sign-in-utils';

/**
 * "On" or "Off" for a switch in a settings row (the row names it).
 *
 * @param {boolean} on Checked.
 * @return {string} Label.
 */
const onOff = ( on ) =>
	on ? __( 'On', 'editorialorbit' ) : __( 'Off', 'editorialorbit' );

/**
 * The client ID's format message, or undefined when it looks right.
 *
 * @param {string}  provider `google` or `microsoft`.
 * @param {boolean} ok       Looks right.
 * @return {string|undefined} Message.
 */
function idError( provider, ok ) {
	if ( ok ) {
		return undefined;
	}
	return provider === 'google'
		? __(
				'The client ID should end with .apps.googleusercontent.com.',
				'editorialorbit'
		  )
		: __(
				'Copy the application (client) ID from the app’s Overview page. It’s 32 letters and digits in five groups.',
				'editorialorbit'
		  );
}

/**
 * The client secret's help line.
 *
 * @param {string}  provider     `google` or `microsoft`.
 * @param {boolean} fromConstant Set in wp-config.php.
 * @param {Object}  secret       `{set, last4}`.
 * @return {string} Help.
 */
function secretHelp( provider, fromConstant, secret ) {
	if ( fromConstant ) {
		return sprintf(
			/* translators: %s: constant name. */
			__( 'Set in wp-config.php (%s).', 'editorialorbit' ),
			`EORB_AUTH_${ provider.toUpperCase() }_CLIENT_SECRET`
		);
	}
	if ( secret.set ) {
		return sprintf(
			/* translators: %s: last four characters. */
			__(
				'Saved · ends in %s. Type a new one to replace it.',
				'editorialorbit'
			),
			secret.last4 || '••••'
		);
	}
	return __( 'Kept encrypted and never shown again.', 'editorialorbit' );
}

const PROVIDERS = {
	google: {
		name: 'Google',
		title: __( 'Continue with Google', 'editorialorbit' ),
		steps: [
			__(
				'In Google Cloud Console, open APIs & Services › Credentials and create an OAuth client ID of type “Web application”.',
				'editorialorbit'
			),
			__(
				'Add the redirect address below under “Authorized redirect URIs”.',
				'editorialorbit'
			),
			__(
				'Copy the client ID and client secret here, save, then Check set-up.',
				'editorialorbit'
			),
		],
		idLabel: __( 'Client ID', 'editorialorbit' ),
		idHint: '1234567890-abc.apps.googleusercontent.com',
	},
	microsoft: {
		name: 'Microsoft',
		title: __( 'Continue with Microsoft', 'editorialorbit' ),
		steps: [
			__(
				'In Microsoft Entra, open App registrations › New registration, and add the redirect address below as a “Web” redirect URI.',
				'editorialorbit'
			),
			__(
				'Under Token configuration, add the optional claim xms_edov to the ID token, so we can trust work email addresses.',
				'editorialorbit'
			),
			__(
				'Under Certificates & secrets, make a client secret. Copy the application (client) ID and the secret here.',
				'editorialorbit'
			),
		],
		idLabel: __( 'Application (client) ID', 'editorialorbit' ),
		idHint: '00000000-0000-0000-0000-000000000000',
	},
};

/**
 * Set-up for Google or Microsoft (`&section=google|microsoft`).
 *
 * @param {Object}   props
 * @param {string}   props.provider `google` or `microsoft`.
 * @param {Object}   props.form     From useSettingsForm().
 * @param {Object}   props.secrets  Secret masks.
 * @param {Object}   props.context  Screen context.
 * @param {Function} props.api      REST fetcher.
 * @param {Function} props.onBack   Back to the main view.
 * @param {boolean}  props.readOnly Page is read-only.
 */
export function ProviderSetup( {
	provider,
	form,
	secrets,
	context,
	api,
	onBack,
	readOnly,
} ) {
	const toast = useToast();
	const info = PROVIDERS[ provider ];
	const { values, errors, setValue } = form;
	const [ check, setCheck ] = useState( null );
	const [ checking, setChecking ] = useState( false );
	const [ copied, setCopied ] = useState( false );
	const secret = secrets?.[ `${ provider }.client_secret` ] || {};
	const fromConstant = Boolean( context.secretConstants?.[ provider ] );
	const idKey = `${ provider }.client_id`;
	const idOk = clientIdLooksRight( provider, values[ idKey ] );

	const runCheck = async () => {
		setChecking( true );
		setCheck( null );
		try {
			const result = await api( `/auth/providers/${ provider }/check`, {
				method: 'POST',
				data: { client_id: String( values[ idKey ] || '' ) },
			} );
			setCheck( result );
		} catch ( failure ) {
			setCheck( { ok: false, fix: errorMessage( failure ) } );
		} finally {
			setChecking( false );
		}
	};

	const copy = () => {
		window.navigator.clipboard?.writeText( context.redirectUri ).then(
			() => {
				setCopied( true );
				window.setTimeout( () => setCopied( false ), 2000 );
			},
			() => {}
		);
		toast.show( {
			variant: 'success',
			message: __( 'Redirect address copied.', 'editorialorbit' ),
		} );
	};

	return (
		<div className="eo-sign-in eo-sign-in--setup">
			<div>
				<Button
					variant="tertiary"
					size="sm"
					icon={ IconBack }
					onClick={ onBack }
				>
					{ __( 'Sign-in', 'editorialorbit' ) }
				</Button>
			</div>
			<Card
				as="section"
				title={ sprintf(
					/* translators: %s: "Continue with Google" or "Continue with Microsoft". */
					__( 'Set up %s', 'editorialorbit' ),
					info.title
				) }
				headingLevel={ 2 }
				className="eo-sign-in__card"
			>
				<ol className="eo-sign-in__steps">
					{ info.steps.map( ( step ) => (
						<li key={ step }>{ step }</li>
					) ) }
				</ol>
				{ context.guides?.[ provider ] && (
					<p className="eo-sign-in__lead">
						<a
							href={ context.guides[ provider ] }
							target="_blank"
							rel="noreferrer noopener"
						>
							{ sprintf(
								/* translators: %s: Google or Microsoft. */
								__(
									'Read the guide: Set up Continue with %s',
									'editorialorbit'
								),
								info.name
							) }
						</a>
					</p>
				) }
				<div className="eo-sign-in__rows">
					<SettingsRow
						label={ __( 'Redirect address', 'editorialorbit' ) }
						help={ __(
							'The one address both Google and Microsoft send people back to.',
							'editorialorbit'
						) }
					>
						<div className="eo-sign-in__copy-row">
							<code className="eo-sign-in__mono">
								{ context.redirectUri }
							</code>
							<Button
								variant="secondary"
								size="sm"
								onClick={ copy }
							>
								{ copied
									? __( 'Copied', 'editorialorbit' )
									: __( 'Copy', 'editorialorbit' ) }
							</Button>
						</div>
					</SettingsRow>
					<SettingsRow
						label={ info.idLabel }
						error={ errors[ idKey ] || idError( provider, idOk ) }
					>
						<Input
							value={ String( values[ idKey ] || '' ) }
							onChange={ ( text ) =>
								setValue( idKey, text.trim() )
							}
							placeholder={ info.idHint }
							width="full"
							disabled={ readOnly }
							spellCheck={ false }
						/>
					</SettingsRow>
					<SettingsRow
						label={ __( 'Client secret', 'editorialorbit' ) }
						help={ secretHelp( provider, fromConstant, secret ) }
						error={ errors[ `${ provider }.client_secret` ] }
					>
						<Input
							type="password"
							value={ String(
								values[ `${ provider }.client_secret` ] || ''
							) }
							onChange={ ( text ) =>
								setValue( `${ provider }.client_secret`, text )
							}
							autoComplete="new-password"
							width="full"
							disabled={ readOnly || fromConstant }
							placeholder={ secret.set ? '••••••••' : '' }
						/>
					</SettingsRow>
					{ provider === 'microsoft' && (
						<SettingsRow
							label={ __( 'Who can sign in', 'editorialorbit' ) }
							error={
								errors[ 'microsoft.audience' ] ||
								errors[ 'microsoft.tenant_id' ]
							}
						>
							<div className="eo-sign-in__stack">
								<RadioGroup
									value={ String(
										values[ 'microsoft.audience' ] ||
											'organizations'
									) }
									onChange={ ( value ) =>
										setValue( 'microsoft.audience', value )
									}
									disabled={ readOnly }
									options={ [
										{
											value: 'organizations',
											label: __(
												'Work or school accounts from any organisation',
												'editorialorbit'
											),
										},
										{
											value: 'tenant',
											label: __(
												'Only our organisation',
												'editorialorbit'
											),
										},
										{
											value: 'common',
											label: __(
												'Work, school and personal accounts',
												'editorialorbit'
											),
											description: __(
												'Personal accounts are never matched to people by email.',
												'editorialorbit'
											),
										},
									] }
								/>
								{ values[ 'microsoft.audience' ] ===
									'tenant' && (
									<div className="eo-sign-in__tenant">
										<Input
											value={ String(
												values[
													'microsoft.tenant_id'
												] || ''
											) }
											onChange={ ( text ) =>
												setValue(
													'microsoft.tenant_id',
													text.trim()
												)
											}
											placeholder={ __(
												'Directory (tenant) ID',
												'editorialorbit'
											) }
											aria-label={ __(
												'Directory (tenant) ID',
												'editorialorbit'
											) }
											width="full"
											disabled={ readOnly }
										/>
									</div>
								) }
							</div>
						</SettingsRow>
					) }
				</div>
				<div className="eo-sign-in__check">
					<Button
						variant="secondary"
						onClick={ runCheck }
						loading={ checking }
						disabled={ readOnly }
					>
						{ __( 'Check set-up', 'editorialorbit' ) }
					</Button>
					{ form.changed.length > 0 && (
						<span className="eo-sign-in__method-status">
							{ __(
								'Save first to check the saved secret.',
								'editorialorbit'
							) }
						</span>
					) }
				</div>
				{ check && (
					<Banner kind={ check.ok ? 'success' : 'warning' }>
						{ check.ok
							? sprintf(
									/* translators: %s: Google or Microsoft. */
									__(
										'Set-up looks right. %s answered and the client ID has the right format.',
										'editorialorbit'
									),
									info.name
							  )
							: check.fix ||
							  __(
									'Something isn’t right yet.',
									'editorialorbit'
							  ) }
					</Banner>
				) }
			</Card>
		</div>
	);
}

/**
 * **Who can sign in with Google or Microsoft**: domains, create accounts, default role.
 *
 * @param {Object}  props
 * @param {Object}  props.form     From useSettingsForm().
 * @param {Object}  props.context  Screen context.
 * @param {boolean} props.readOnly Page is read-only.
 */
export function DomainsCard( { form, context, readOnly } ) {
	const { values, saved, errors, setValue } = form;
	const domains = cleanDomains( values.allowed_domains || [] );
	const webmail = newWebmail(
		domains,
		cleanDomains( saved.allowed_domains || [] ),
		context.webmail
	);
	const roleOptions = context.roles
		.filter( ( role ) => role.key !== 'administrator' )
		.map( ( role ) => ( { value: role.key, label: role.name } ) );
	const defaultRole = String( values.default_role || 'contributor' );
	const roleName =
		roleOptions.find( ( option ) => option.value === defaultRole )?.label ||
		defaultRole;

	return (
		<Card
			as="section"
			title={ __(
				'Who can sign in with Google or Microsoft',
				'editorialorbit'
			) }
			headingLevel={ 2 }
			className="eo-sign-in__card"
		>
			<div className="eo-sign-in__rows">
				<SettingsRow
					label={ __( 'Allowed email domains', 'editorialorbit' ) }
					help={ __(
						'Only these domains can use Google or Microsoft. Add *.lumen.com for sub-domains. With none, only people already linked can sign in.',
						'editorialorbit'
					) }
					error={ errors.allowed_domains }
				>
					<Combobox
						multiple
						variant="multiple"
						value={ domains }
						options={ domains.map( ( domain ) => ( {
							value: domain,
							label: domain,
						} ) ) }
						onChange={ ( next ) =>
							setValue( 'allowed_domains', cleanDomains( next ) )
						}
						onCreate={ async ( query ) => {
							const [ domain ] = cleanDomains( query );
							return {
								value: domain || query,
								label: domain || query,
							};
						} }
						placeholder={ __( 'lumen.com', 'editorialorbit' ) }
						disabled={ readOnly }
						aria-label={ __(
							'Allowed email domains',
							'editorialorbit'
						) }
					/>
				</SettingsRow>
				{ webmail.length > 0 && (
					<Banner kind="warning">
						{ sprintf(
							/* translators: %s: webmail domain. */
							__(
								'Anyone with a %s address could sign in.',
								'editorialorbit'
							),
							webmail[ 0 ]
						) }{ ' ' }
						<Checkbox
							checked={ values.confirm_webmail === true }
							onChange={ ( on ) =>
								setValue( 'confirm_webmail', on )
							}
							label={ __( 'Allow anyway', 'editorialorbit' ) }
						/>
					</Banner>
				) }
				<SettingsRow
					label={ __(
						'Create accounts on first sign-in',
						'editorialorbit'
					) }
					help={
						domains.length
							? sprintf(
									/* translators: %s: role name. */
									__(
										'New people from these domains get an account as %s.',
										'editorialorbit'
									),
									roleName
							  )
							: __(
									'Add at least one allowed email domain first.',
									'editorialorbit'
							  )
					}
					error={ errors.create_accounts }
				>
					<Toggle
						label={ onOff( values.create_accounts === true ) }
						checked={ values.create_accounts === true }
						disabled={
							readOnly ||
							( ! domains.length &&
								values.create_accounts !== true )
						}
						onChange={ ( on ) => setValue( 'create_accounts', on ) }
					/>
				</SettingsRow>
				<SettingsRow
					label={ __( 'Default role', 'editorialorbit' ) }
					help={ __(
						'For accounts made on first sign-in. Never Administrator.',
						'editorialorbit'
					) }
					error={ errors.default_role }
				>
					<div className="eo-sign-in__stack">
						<Select
							value={ defaultRole }
							options={ roleOptions }
							onChange={ ( role ) =>
								setValue( 'default_role', role )
							}
							disabled={ readOnly }
							aria-label={ __(
								'Default role',
								'editorialorbit'
							) }
						/>
						{ defaultRole === 'editor' &&
							saved.default_role !== 'editor' && (
								<Checkbox
									checked={ values.confirm === true }
									onChange={ ( on ) =>
										setValue( 'confirm', on )
									}
									label={ __(
										'Yes, new accounts can publish and change anyone’s posts',
										'editorialorbit'
									) }
								/>
							) }
					</div>
				</SettingsRow>
			</div>
		</Card>
	);
}

/**
 * **Two-step verification**: roles, grace, devices, after Google or Microsoft.
 *
 * @param {Object}  props
 * @param {Object}  props.form     From useSettingsForm().
 * @param {Object}  props.context  Screen context.
 * @param {boolean} props.readOnly Page is read-only.
 */
export function TwoStepCard( { form, context, readOnly } ) {
	const { values, errors, setValue } = form;

	if ( context.twoStepHandledBy ) {
		return (
			<Card
				as="section"
				title={ __( 'Two-step verification', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-sign-in__card"
			>
				<Banner kind="info" data-area="two_step">
					{ sprintf(
						/* translators: %s: plugin name. */
						__(
							'Two-step verification is handled by %s.',
							'editorialorbit'
						),
						context.twoStepHandledBy
					) }
				</Banner>
			</Card>
		);
	}

	const required = Array.isArray( values[ 'two_step.required_roles' ] )
		? values[ 'two_step.required_roles' ]
		: [];

	return (
		<Card
			as="section"
			title={ __( 'Two-step verification', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-sign-in__card"
		>
			<p className="eo-sign-in__lead">
				{ __(
					'Anyone can turn it on in their profile. Require it for the roles that can publish or change settings; we suggest Administrator and Editor.',
					'editorialorbit'
				) }
			</p>
			<div className="eo-sign-in__rows">
				<SettingsRow
					label={ __( 'Require for', 'editorialorbit' ) }
					help={ __(
						'Application passwords (the importer, agents) keep working.',
						'editorialorbit'
					) }
					error={ errors[ 'two_step.required_roles' ] }
				>
					<CheckboxGroup
						label={ __( 'Require for', 'editorialorbit' ) }
						value={ required }
						onChange={ ( next ) =>
							setValue( 'two_step.required_roles', next )
						}
						className="eo-sign-in__roles"
					>
						{ context.roles.map( ( role ) => {
							const count = twoStepCountText(
								context.twoStepCounts[ role.key ],
								role.name
							);
							const show =
								context.usersUrl &&
								context.twoStepCounts[ role.key ]?.total >
									context.twoStepCounts[ role.key ]?.on;
							return (
								<Checkbox
									key={ role.key }
									value={ role.key }
									label={ role.name }
									disabled={ readOnly }
									description={
										count && (
											<>
												{ count }
												{ show && (
													<>
														{ ' · ' }
														<a
															href={ `${
																context.usersUrl
															}?role=${ encodeURIComponent(
																role.key
															) }&eorb_two_step=off` }
														>
															{ __(
																'Show who',
																'editorialorbit'
															) }
														</a>
													</>
												) }
											</>
										)
									}
								/>
							);
						} ) }
					</CheckboxGroup>
				</SettingsRow>
				<SettingsRow
					label={ __( 'Grace period', 'editorialorbit' ) }
					help={ __(
						'Days people in those roles can put off the set-up. 0 to 14.',
						'editorialorbit'
					) }
					error={ errors[ 'two_step.grace_days' ] }
				>
					<Input
						type="number"
						inputMode="numeric"
						min={ 0 }
						max={ 14 }
						width="auto"
						suffix={ __( 'days', 'editorialorbit' ) }
						value={ String(
							values[ 'two_step.grace_days' ] ?? ''
						) }
						disabled={ readOnly }
						onChange={ ( text ) =>
							setValue( 'two_step.grace_days', toInt( text ) )
						}
					/>
				</SettingsRow>
				<SettingsRow
					label={ __(
						'Remember devices for 30 days',
						'editorialorbit'
					) }
					help={ __(
						'People can tick “Remember this device” so their own laptop isn’t asked every time.',
						'editorialorbit'
					) }
				>
					<Toggle
						label={ onOff(
							values[ 'two_step.remember_devices' ] !== false
						) }
						checked={
							values[ 'two_step.remember_devices' ] !== false
						}
						disabled={ readOnly }
						onChange={ ( on ) =>
							setValue( 'two_step.remember_devices', on )
						}
					/>
				</SettingsRow>
				<SettingsRow
					label={ __(
						'Also ask after Google or Microsoft',
						'editorialorbit'
					) }
					help={ __(
						'Off by default: those accounts usually have their own two-step.',
						'editorialorbit'
					) }
				>
					<Toggle
						label={ onOff(
							values[ 'two_step.after_provider' ] === true
						) }
						checked={ values[ 'two_step.after_provider' ] === true }
						disabled={ readOnly }
						onChange={ ( on ) =>
							setValue( 'two_step.after_provider', on )
						}
					/>
				</SettingsRow>
			</div>
		</Card>
	);
}

/**
 * **Emergency admin** (shared with single sign-on).
 *
 * @param {Object}  props
 * @param {Object}  props.form     From useSettingsForm().
 * @param {Object}  props.context  Screen context.
 * @param {boolean} props.readOnly Page is read-only.
 */
export function EmergencyCard( { form, context, readOnly } ) {
	const { values, errors, setValue } = form;
	const current = Number( values.emergency_admin_id || 0 );

	return (
		<Card
			as="section"
			title={ __( 'Emergency admin', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-sign-in__card"
		>
			{ context.emergencyLost && ! current && (
				<Banner
					kind="warning"
					title={ __(
						'Choose a new emergency admin',
						'editorialorbit'
					) }
				>
					{ __(
						'The last one is no longer an administrator, so Email and password turned back on for everyone.',
						'editorialorbit'
					) }
				</Banner>
			) }
			<SettingsRow
				label={ __( 'Emergency admin', 'editorialorbit' ) }
				help={ __(
					'This administrator can always sign in with a password, even when other ways are off. Give the account a long password and two-step verification.',
					'editorialorbit'
				) }
				error={ errors.emergency_admin_id }
			>
				<Combobox
					value={ current ? String( current ) : '' }
					options={ context.administrators.map( ( admin ) => ( {
						value: String( admin.id ),
						label: admin.name,
						hint: admin.email,
					} ) ) }
					onChange={ ( value ) =>
						setValue(
							'emergency_admin_id',
							value ? Number( value ) : 0
						)
					}
					placeholder={ __(
						'Choose an administrator',
						'editorialorbit'
					) }
					disabled={ readOnly }
					aria-label={ __( 'Emergency admin', 'editorialorbit' ) }
				/>
			</SettingsRow>
			{ current > 0 && (
				<p className="eo-sign-in__method-line">
					{ __(
						'Their password form is at your sign-in address with ?eorb_emergency=1 added.',
						'editorialorbit'
					) }
				</p>
			) }
		</Card>
	);
}

/**
 * Advanced: **Roles that can't use sign-in links**.
 *
 * @param {Object}  props
 * @param {Object}  props.form     From useSettingsForm().
 * @param {Object}  props.context  Screen context.
 * @param {boolean} props.readOnly Page is read-only.
 */
export function LinkRolesRow( { form, context, readOnly } ) {
	const { values, errors, setValue } = form;
	const blocked = Array.isArray( values.link_blocked_roles )
		? values.link_blocked_roles
		: [ 'administrator' ];

	return (
		<SettingsRow
			label={ __(
				'Roles that can’t use sign-in links',
				'editorialorbit'
			) }
			help={ __(
				'People in these roles sign in another way. Administrator by default.',
				'editorialorbit'
			) }
			error={ errors.link_blocked_roles }
		>
			<CheckboxGroup
				label={ __(
					'Roles that can’t use sign-in links',
					'editorialorbit'
				) }
				value={ blocked }
				onChange={ ( next ) => setValue( 'link_blocked_roles', next ) }
				className="eo-sign-in__roles"
			>
				{ context.roles.map( ( role ) => (
					<Checkbox
						key={ role.key }
						value={ role.key }
						label={ role.name }
						disabled={ readOnly }
					/>
				) ) }
			</CheckboxGroup>
		</SettingsRow>
	);
}

/**
 * The cloud row: Google and Microsoft through EditorialOrbit Cloud (no app registration).
 *
 * @param {Object} props
 * @param {Object} props.context Screen context.
 */
export function CloudBrokerRow( { context } ) {
	if ( context.cloudBroker?.available ) {
		return (
			<li
				className="eo-sign-in__method eo-sign-in__method--tier"
				data-method="cloud"
			>
				<div className="eo-sign-in__method-text">
					<span className="eo-sign-in__method-name">
						{ __(
							'Google and Microsoft through EditorialOrbit Cloud',
							'editorialorbit'
						) }
						<Badge tone="ok">
							{ __( 'Available', 'editorialorbit' ) }
						</Badge>
					</span>
					<span className="eo-sign-in__method-line">
						{ __(
							'Turn on Continue with Google or Continue with Microsoft above without setting up an app. Your allowed domains, roles and two-step rules still apply.',
							'editorialorbit'
						) }
					</span>
				</div>
			</li>
		);
	}
	return (
		<li
			className="eo-sign-in__method eo-sign-in__method--tier"
			data-method="cloud"
		>
			<div className="eo-sign-in__method-text">
				<span className="eo-sign-in__method-name">
					{ __(
						'Google and Microsoft through EditorialOrbit Cloud',
						'editorialorbit'
					) }
					<Badge tone="accent">
						{ __( 'Paid plans', 'editorialorbit' ) }
					</Badge>
				</span>
				<span className="eo-sign-in__method-line">
					{ __(
						'Sign in with Google and Microsoft without registering your own app. Connect this site to EditorialOrbit Cloud with a plan in Settings › EditorialOrbit Cloud.',
						'editorialorbit'
					) }
				</span>
			</div>
		</li>
	);
}
