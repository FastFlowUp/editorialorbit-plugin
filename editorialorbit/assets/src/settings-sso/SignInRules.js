/**
 * Sign-in rules on SCR-SSO-01 (EO-SSO-007, EO-SSO-008, EO-SSO-009, EO-SSO-017): saved through
 * `PUT /settings/sso` with the shell's save bar.
 *
 * Require single sign-on is checked on the server against what's stored, so the emergency admin
 * is saved first: the switch explains that until the save. Switching it on asks first and lists
 * what changes.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	Checkbox,
	Fold,
	Input,
	Select,
	SettingsRow,
	SkeletonText,
	Toggle,
	useConfirm,
} from '@editorialorbit/ui';
import { useSettingsForm } from '../settings/useSettingsForm';
import { providerName, requireBlocked, requireConfirmLines } from './sso-utils';

/**
 * The card.
 *
 * @param {Object}      props
 * @param {Array}       props.connections   Connections.
 * @param {Object}      props.context       Context.
 * @param {boolean}     props.readOnly      Read-only.
 * @param {string}      props.providerLabel Name of the provider in use.
 * @param {Object|null} props.preset        Preset of the provider in use.
 */
export function SignInRules( {
	connections,
	context,
	readOnly,
	providerLabel,
	preset,
} ) {
	const form = useSettingsForm( 'sso', {
		savedMessage: __( 'Saved.', 'editorialorbit' ),
	} );
	const confirm = useConfirm();
	const { values, errors, setValue } = form;

	if ( form.status === 'error' ) {
		return (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" onClick={ form.reload }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ form.loadError }
			</Banner>
		);
	}
	if ( form.status === 'loading' ) {
		return (
			<Card>
				<SkeletonText
					lines={ 4 }
					label={ __( 'Loading sign-in rules', 'editorialorbit' ) }
				/>
			</Card>
		);
	}

	const locked = readOnly || Object.keys( form.locked || {} ).length > 0;
	const saved = form.saved || {};
	const provider = providerName( preset );
	const admins = context.administrators;
	const adminId = Number( values.emergency_admin_id ) || 0;
	const admin = admins.find( ( a ) => a.id === adminId );
	const adminMissing = adminId > 0 && ! admin;
	const blocked = values.require_sso
		? ''
		: requireBlocked( values, saved, connections, context );
	const adminOptions = [
		{ value: '0', label: __( 'Nobody', 'editorialorbit' ) },
		...admins.map( ( a ) => ( {
			value: String( a.id ),
			label: a.name,
			description: a.email,
		} ) ),
	];
	const network = context.network;
	const showNetwork =
		network.multisite && Boolean( network.networkConnection );

	const requireConfirm = ( next ) =>
		next
			? {
					title: __( 'Require single sign-on?', 'editorialorbit' ),
					description: (
						<ul className="eo-sso__confirm-lines">
							{ requireConfirmLines( {
								providerLabel,
								adminName: admin?.name,
							} ).map( ( line ) => (
								<li key={ line }>{ line }</li>
							) ) }
						</ul>
					),
					confirmLabel: __(
						'Require single sign-on',
						'editorialorbit'
					),
			  }
			: null;

	const switchNetwork = async ( mode ) => {
		if ( mode === 'inherit' ) {
			const ok = await confirm( {
				title: __(
					'Use the network’s sign-in provider?',
					'editorialorbit'
				),
				description: __(
					'People on this site sign in with the network’s provider and its group rules. This site’s own providers stay saved but aren’t used.',
					'editorialorbit'
				),
				confirmLabel: __(
					'Use the network’s provider',
					'editorialorbit'
				),
			} );
			if ( ! ok ) {
				return;
			}
		}
		setValue( 'network_mode', mode );
	};

	return (
		<Card
			as="section"
			title={ __( 'Sign-in rules', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-sso__rules"
		>
			{ adminMissing && (
				<Banner kind="warning">
					{ __(
						'Choose a new emergency admin. The one you chose is no longer an Administrator.',
						'editorialorbit'
					) }
				</Banner>
			) }
			<div className="eo-sso__rows">
				<SettingsRow
					label={ __( 'Require single sign-on', 'editorialorbit' ) }
					help={
						blocked ||
						sprintf(
							/* translators: %s: sign-in provider name. */
							__(
								'When it’s on, people can only sign in with %s. Passwords, password resets and app passwords stop working, except for the emergency admin.',
								'editorialorbit'
							),
							providerLabel ||
								__( 'single sign-on', 'editorialorbit' )
						)
					}
					error={ errors.require_sso }
				>
					<Toggle
						label={ __(
							'Require single sign-on',
							'editorialorbit'
						) }
						checked={ values.require_sso === true }
						disabled={ locked || Boolean( blocked ) }
						confirm={ requireConfirm }
						onChange={ ( on ) => setValue( 'require_sso', on ) }
					/>
				</SettingsRow>
				<SettingsRow
					label={ __( 'Emergency admin', 'editorialorbit' ) }
					help={ sprintf(
						/* translators: %s: provider product, e.g. "Okta". */
						__(
							'This administrator can still sign in with a password if %s is down. Give the account a long password and keep it in your password manager. Every use is logged and emailed to all admins.',
							'editorialorbit'
						),
						provider
					) }
					error={ errors.emergency_admin_id }
				>
					<Select
						value={ String( adminId ) }
						options={ adminOptions }
						disabled={ locked }
						onChange={ ( value ) =>
							setValue( 'emergency_admin_id', Number( value ) )
						}
					/>
				</SettingsRow>
				<SettingsRow
					label={ __( 'Stay signed in for', 'editorialorbit' ) }
					help={ sprintf(
						/* translators: %s: provider product. */
						__(
							'After this, people sign in again with %s. “Remember me” doesn’t make it longer. 1 to 720 hours.',
							'editorialorbit'
						),
						provider
					) }
					error={ errors.session_hours }
				>
					<Input
						type="number"
						inputMode="numeric"
						min={ 1 }
						max={ 720 }
						width="auto"
						suffix={ __( 'hours', 'editorialorbit' ) }
						value={ String( values.session_hours ?? '' ) }
						disabled={ locked }
						onChange={ ( text ) =>
							setValue(
								'session_hours',
								/^\d+$/.test( text ) ? Number( text ) : text
							)
						}
					/>
				</SettingsRow>
				<SettingsRow
					label={ sprintf(
						/* translators: %s: provider product. */
						__( 'Sign out of %s too', 'editorialorbit' ),
						provider
					) }
					hideLabel
					error={ errors.slo }
				>
					<Checkbox
						label={ sprintf(
							/* translators: %s: provider product. */
							__( 'Sign out of %s too', 'editorialorbit' ),
							provider
						) }
						description={ sprintf(
							/* translators: %s: provider product. */
							__(
								'When someone logs out here, also sign them out of %s.',
								'editorialorbit'
							),
							provider
						) }
						checked={ values.slo !== false }
						disabled={ locked }
						onChange={ ( on ) => setValue( 'slo', on ) }
					/>
				</SettingsRow>
				{ showNetwork && (
					<SettingsRow
						label={ __( 'Sign-in provider', 'editorialorbit' ) }
						help={
							network.allowSiteOverride
								? __(
										'Require single sign-on and the emergency admin are always set per site.',
										'editorialorbit'
								  )
								: __(
										'Sites on this network can’t use their own sign-in provider.',
										'editorialorbit'
								  )
						}
						error={ errors.network_mode }
					>
						<div className="eo-sso__network-choice">
							<span>
								{ values.network_mode === 'own'
									? __(
											'This site’s own provider',
											'editorialorbit'
									  )
									: sprintf(
											/* translators: %s: network provider name. */
											__(
												'The network’s provider · %s',
												'editorialorbit'
											),
											network.networkConnection.name
									  ) }
							</span>
							<Button
								variant="secondary"
								size="sm"
								disabled={
									locked || ! network.allowSiteOverride
								}
								onClick={ () =>
									switchNetwork(
										values.network_mode === 'own'
											? 'inherit'
											: 'own'
									)
								}
							>
								{ values.network_mode === 'own'
									? __(
											'Use the network’s provider',
											'editorialorbit'
									  )
									: __(
											'Use this site’s own provider',
											'editorialorbit'
									  ) }
							</Button>
						</div>
					</SettingsRow>
				) }
			</div>
			<Fold
				title={ __( 'Advanced', 'editorialorbit' ) }
				summary={ __( 'App passwords', 'editorialorbit' ) }
				variant="plain"
				persistKey="eorb-settings-sso-advanced"
			>
				<Toggle
					variant="trailing"
					label={ __( 'Allow app passwords', 'editorialorbit' ) }
					description={ __(
						'Lets tools such as the EditorialOrbit importer keep using their app passwords while single sign-on is required. Technical name: allow_app_passwords.',
						'editorialorbit'
					) }
					checked={ values.allow_app_passwords === true }
					disabled={ locked }
					onChange={ ( on ) => setValue( 'allow_app_passwords', on ) }
				/>
			</Fold>
		</Card>
	);
}
