/**
 * The setup wizard (SCR-SSO-01 `&action=setup&step=1…5`; EO-SSO-001, 003, 004, 005, 006, 015):
 * 1 Provider · 2 Copy to your provider · 3 Provider details · 4 Groups and roles · 5 Test sign-in.
 *
 * Step 1 creates the connection (status Not tested yet); each later step saves what it changed
 * with `PATCH /sso/connections/{id}`, so leaving half-way keeps the work.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	Fold,
	FormField,
	Input,
	RadioGroup,
	SegmentedControl,
	Select,
	SkeletonText,
	Stepper,
	Textarea,
	Toggle,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../settings/api';
import {
	cleanRules,
	copyRows,
	findPreset,
	newAdminGroups,
	normalizeConnection,
	parseDomains,
	protocolsFor,
	providerName,
	shortDate,
} from './sso-utils';
import { GroupRules } from './GroupRules';
import { TestSignIn } from './TestSignIn';

/**
 * The wizard's step labels.
 *
 * @return {Array<{id: string, label: string}>} Steps.
 */
export function wizardSteps() {
	return [
		{ id: '1', label: __( 'Provider', 'editorialorbit' ) },
		{ id: '2', label: __( 'Copy to your provider', 'editorialorbit' ) },
		{ id: '3', label: __( 'Provider details', 'editorialorbit' ) },
		{ id: '4', label: __( 'Groups and roles', 'editorialorbit' ) },
		{ id: '5', label: __( 'Test sign-in', 'editorialorbit' ) },
	];
}

/**
 * Role options for Default role, with "No access until a group matches".
 *
 * @param {Array} roles Roles.
 * @return {Array} Options.
 */
export function defaultRoleOptions( roles ) {
	return [
		...roles
			.filter( ( role ) => role.key !== 'administrator' )
			.map( ( role ) => ( { value: role.key, label: role.name } ) ),
		{
			value: '',
			label: __( 'No access until a group matches', 'editorialorbit' ),
		},
	];
}

/**
 * Ask before a rule maps a group to Administrator (EO-SSO-006).
 *
 * @param {Function} confirm useConfirm().
 * @param {string[]} groups  Groups newly mapped to Administrator.
 * @return {Promise<boolean>} Confirmed.
 */
export function confirmAdminMapping( confirm, groups ) {
	return confirm( {
		title: __( 'Map to Administrator?', 'editorialorbit' ),
		description: sprintf(
			/* translators: %s: group name(s). */
			__(
				'Everyone in %s will be able to change every setting, including single sign-on.',
				'editorialorbit'
			),
			groups.join( ', ' )
		),
		confirmLabel: __( 'Map to Administrator', 'editorialorbit' ),
		tone: 'danger',
	} );
}

/**
 * A preset's monogram letters.
 *
 * @param {Object} preset Preset.
 * @return {string} Letters.
 */
function presetMark( preset ) {
	if ( preset.key === 'generic_oidc' ) {
		return 'ID';
	}
	return preset.key === 'generic_saml' ? 'S' : preset.name.charAt( 0 );
}

/**
 * Step 1: the provider and protocol.
 *
 * @param {Object}   props
 * @param {Object}   props.context  Context.
 * @param {Function} props.onCreate Create the connection.
 * @param {boolean}  props.busy     Saving.
 * @param {boolean}  props.readOnly Read-only.
 */
export function ProviderStep( { context, onCreate, busy, readOnly } ) {
	const [ presetKey, setPresetKey ] = useState( 'okta' );
	const preset = findPreset( context.presets, presetKey );
	const protocols = protocolsFor( preset );
	const [ protocol, setProtocol ] = useState( 'saml' );
	const [ name, setName ] = useState( '' );
	const effective = protocols.includes( protocol )
		? protocol
		: protocols[ 0 ];
	const defaultName = sprintf(
		/* translators: 1: site name, 2: provider name. */
		__( '%1$s %2$s', 'editorialorbit' ),
		context.siteName || __( 'Company', 'editorialorbit' ),
		preset && ! /^generic_/.test( preset.key )
			? preset.name
			: __( 'SSO', 'editorialorbit' )
	).trim();

	return (
		<div className="eo-sso-wizard__step">
			<FormField
				label={ __(
					'Which sign-in provider do you use?',
					'editorialorbit'
				) }
			>
				<RadioGroup
					variant="card"
					value={ presetKey }
					onChange={ setPresetKey }
					options={ context.presets.map( ( item ) => ( {
						value: item.key,
						label: (
							<span className="eo-sso-wizard__preset">
								<span
									className="eo-sso__monogram"
									aria-hidden="true"
								>
									{ presetMark( item ) }
								</span>
								{ item.name }
							</span>
						),
						description: item.protocols
							.map( ( p ) =>
								p === 'oidc'
									? __( 'OpenID Connect', 'editorialorbit' )
									: __( 'SAML', 'editorialorbit' )
							)
							.join( ' · ' ),
					} ) ) }
				/>
			</FormField>
			<FormField
				label={ __( 'Protocol', 'editorialorbit' ) }
				help={
					presetKey === 'google'
						? __(
								'Google Workspace can’t send groups over OpenID Connect.',
								'editorialorbit'
						  )
						: undefined
				}
			>
				<SegmentedControl
					label={ __( 'Protocol', 'editorialorbit' ) }
					value={ effective }
					disabled={ protocols.length < 2 }
					onChange={ setProtocol }
					options={ [
						{
							value: 'saml',
							label: __( 'SAML', 'editorialorbit' ),
							disabled: ! protocols.includes( 'saml' ),
						},
						{
							value: 'oidc',
							label: __( 'OpenID Connect', 'editorialorbit' ),
							disabled: ! protocols.includes( 'oidc' ),
						},
					] }
				/>
			</FormField>
			{ preset?.note && <Banner kind="info">{ preset.note }</Banner> }
			<FormField
				label={ __( 'Name', 'editorialorbit' ) }
				help={ __(
					'Admins see this name. The login button says “Sign in with” and this name unless you change it later.',
					'editorialorbit'
				) }
			>
				<Input
					value={ name }
					placeholder={ defaultName }
					maxLength={ 100 }
					onChange={ setName }
				/>
			</FormField>
			<div className="eo-sso-wizard__nav">
				<span />
				<Button
					variant="primary"
					loading={ busy }
					disabled={ readOnly }
					onClick={ () =>
						onCreate( {
							name: name.trim() || defaultName,
							protocol: effective,
							preset: presetKey,
						} )
					}
				>
					{ __( 'Continue', 'editorialorbit' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * Step 2: values to copy into the provider.
 *
 * @param {Object} props
 * @param {Object} props.connection Connection.
 * @param {Object} props.preset     Preset.
 */
export function CopyStep( { connection, preset } ) {
	const rows = copyRows( preset, connection.protocol, connection.endpoints );
	const metadataUrl = connection.endpoints?.metadata_url;

	return (
		<div className="eo-sso-wizard__step">
			<p className="eo-sso__lead">
				{ sprintf(
					/* translators: %s: provider name. */
					__(
						'In %s, create an app for this site and paste these values.',
						'editorialorbit'
					),
					providerName( preset )
				) }{ ' ' }
				{ preset?.guide_url && (
					<a
						href={ preset.guide_url }
						target="_blank"
						rel="noreferrer"
					>
						{ sprintf(
							/* translators: %s: provider name. */
							__( 'Step-by-step guide for %s', 'editorialorbit' ),
							preset.name
						) }
					</a>
				) }
			</p>
			{ rows.map( ( row ) => (
				<FormField
					key={ row.key }
					label={ row.label }
					help={ row.hint || undefined }
				>
					<Input
						variant="readonly"
						value={ row.value }
						copyable
						readOnly
						width="full"
						className="eo-sso__mono"
					/>
				</FormField>
			) ) }
			{ connection.protocol !== 'oidc' && metadataUrl && (
				<p>
					<a href={ metadataUrl } download>
						{ __( 'Download our metadata', 'editorialorbit' ) }
					</a>
				</p>
			) }
			{ connection.protocol !== 'oidc' && (
				<p className="eo-sso__muted">
					{ sprintf(
						/* translators: 1: e-mail attribute, 2: first name attribute, 3: last name attribute, 4: groups attribute. */
						__(
							'Send these attributes: %1$s, %2$s, %3$s and %4$s.',
							'editorialorbit'
						),
						connection.attribute_map.email || 'email',
						connection.attribute_map.first_name || 'firstName',
						connection.attribute_map.last_name || 'lastName',
						connection.attribute_map.groups || 'groups'
					) }
				</p>
			) }
		</div>
	);
}

/**
 * Step 3, SAML: read the provider's metadata.
 *
 * @param {Object}   props
 * @param {Function} props.api        REST fetcher.
 * @param {Object}   props.connection Connection.
 * @param {Function} props.onApplied  Called after the metadata is saved.
 * @param {boolean}  props.readOnly   Read-only.
 */
export function MetadataStep( { api, connection, onApplied, readOnly } ) {
	const [ url, setUrl ] = useState( '' );
	const [ xml, setXml ] = useState( '' );
	const [ found, setFound ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const read = async ( apply ) => {
		setBusy( true );
		setError( '' );
		try {
			const data = { apply };
			if ( xml.trim() ) {
				data.xml = xml;
			} else {
				data.url = url.trim();
			}
			const response = await api(
				`/sso/connections/${ connection.id }/metadata`,
				{ method: 'POST', data }
			);
			setFound( response );
			if ( apply ) {
				onApplied( response );
			}
		} catch ( failure ) {
			setFound( null );
			setError(
				failure?.code === 'eorb_metadata_unreachable'
					? __(
							'Couldn’t read the metadata at that address. Check it opens in your browser.',
							'editorialorbit'
					  )
					: errorMessage( failure )
			);
		} finally {
			setBusy( false );
		}
	};

	const certs = found?.certificates || [];
	const already = connection.idp.entity_id && connection.idp.sso_url;

	return (
		<div className="eo-sso-wizard__step">
			{ already && ! found && (
				<Banner kind="success">
					{ sprintf(
						/* translators: %s: provider's entity ID. */
						__( 'Provider details saved: %s', 'editorialorbit' ),
						connection.idp.entity_id
					) }
				</Banner>
			) }
			<FormField
				label={ __( 'Metadata address', 'editorialorbit' ) }
				help={ __(
					'We read it again every day, so new certificates arrive by themselves.',
					'editorialorbit'
				) }
				error={ error && ! xml ? error : undefined }
			>
				<Input
					type="url"
					width="full"
					placeholder="https://"
					value={ url }
					disabled={ readOnly }
					onChange={ setUrl }
				/>
			</FormField>
			<Fold
				title={ __( 'Paste metadata XML instead', 'editorialorbit' ) }
				variant="plain"
			>
				<FormField
					label={ __( 'Metadata XML', 'editorialorbit' ) }
					hideLabel
					error={ error && xml ? error : undefined }
				>
					<Textarea
						variant="mono"
						rows={ 6 }
						value={ xml }
						disabled={ readOnly }
						onChange={ setXml }
					/>
				</FormField>
			</Fold>
			<div>
				<Button
					variant="secondary"
					loading={ busy }
					disabled={ readOnly || ( ! url.trim() && ! xml.trim() ) }
					onClick={ () => read( false ) }
				>
					{ __( 'Read metadata', 'editorialorbit' ) }
				</Button>
			</div>
			{ found && (
				<div className="eo-sso-wizard__found" aria-live="polite">
					<p className="eo-sso-wizard__found-title">
						{ certs.length === 1
							? sprintf(
									/* translators: %s: date. */
									__(
										'Found 1 certificate, valid until %s',
										'editorialorbit'
									),
									shortDate( certs[ 0 ].not_after )
							  )
							: sprintf(
									/* translators: %d: number of certificates. */
									__(
										'Found %d certificates',
										'editorialorbit'
									),
									certs.length
							  ) }
					</p>
					<dl className="eo-sso__facts">
						<div className="eo-sso__fact">
							<dt>{ __( 'Provider ID', 'editorialorbit' ) }</dt>
							<dd className="eo-sso__mono">
								{ found.entity_id }
							</dd>
						</div>
						<div className="eo-sso__fact">
							<dt>
								{ __( 'Sign-in address', 'editorialorbit' ) }
							</dt>
							<dd className="eo-sso__mono">{ found.sso_url }</dd>
						</div>
						{ found.slo_url && (
							<div className="eo-sso__fact">
								<dt>
									{ __(
										'Sign-out address',
										'editorialorbit'
									) }
								</dt>
								<dd className="eo-sso__mono">
									{ found.slo_url }
								</dd>
							</div>
						) }
					</dl>
					{ ! found.applied && (
						<Button
							variant="primary"
							loading={ busy }
							onClick={ () => read( true ) }
						>
							{ __( 'Use these details', 'editorialorbit' ) }
						</Button>
					) }
				</div>
			) }
		</div>
	);
}

/**
 * Step 3, OIDC: issuer, client ID and secret.
 *
 * @param {Object}   props
 * @param {Function} props.api        REST fetcher.
 * @param {Object}   props.connection Connection.
 * @param {Function} props.onSaved    New connection.
 * @param {boolean}  props.readOnly   Read-only.
 */
export function OidcStep( { api, connection, onSaved, readOnly } ) {
	const toast = useToast();
	const [ issuer, setIssuer ] = useState( connection.oidc.issuer || '' );
	const [ clientId, setClientId ] = useState(
		connection.oidc.client_id || ''
	);
	const [ secret, setSecret ] = useState( '' );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( '' );
	const config = connection.oidc.config;

	const patch = async ( data, what ) => {
		setBusy( what );
		setErrors( {} );
		try {
			const response = await api( `/sso/connections/${ connection.id }`, {
				method: 'PATCH',
				data: { oidc: data },
			} );
			onSaved( normalizeConnection( response ) );
			if ( what === 'save' ) {
				setSecret( '' );
				toast.show( {
					variant: 'success',
					message: __( 'Saved.', 'editorialorbit' ),
				} );
			}
			return true;
		} catch ( failure ) {
			setErrors( {
				[ what === 'check' ? 'issuer' : 'client' ]:
					failure?.code === 'eorb_oidc_issuer_mismatch'
						? __(
								'The provider says its issuer is different. Copy the issuer exactly from the provider.',
								'editorialorbit'
						  )
						: errorMessage( failure ),
			} );
			return false;
		} finally {
			setBusy( '' );
		}
	};

	return (
		<div className="eo-sso-wizard__step">
			<FormField
				label={ __( 'Issuer', 'editorialorbit' ) }
				help={ __(
					'We read the provider’s settings from its /.well-known/openid-configuration.',
					'editorialorbit'
				) }
				error={ errors.issuer }
			>
				<div className="eo-sso__inline">
					<Input
						type="url"
						width="full"
						// FormField labels its one child, here the row: name the field itself.
						aria-label={ __( 'Issuer', 'editorialorbit' ) }
						placeholder="https://"
						value={ issuer }
						disabled={ readOnly }
						onChange={ setIssuer }
					/>
					<Button
						variant="secondary"
						loading={ busy === 'check' }
						disabled={ readOnly || ! issuer.trim() }
						onClick={ () =>
							patch( { issuer: issuer.trim() }, 'check' )
						}
					>
						{ __( 'Check', 'editorialorbit' ) }
					</Button>
				</div>
			</FormField>
			{ config && (
				<dl className="eo-sso__facts" aria-live="polite">
					{ [
						[
							'authorization_endpoint',
							__( 'Sign-in', 'editorialorbit' ),
						],
						[ 'token_endpoint', __( 'Token', 'editorialorbit' ) ],
						[
							'userinfo_endpoint',
							__( 'User info', 'editorialorbit' ),
						],
						[ 'jwks_uri', __( 'Keys', 'editorialorbit' ) ],
						[
							'end_session_endpoint',
							__( 'Sign-out', 'editorialorbit' ),
						],
					]
						.filter( ( [ key ] ) => config[ key ] )
						.map( ( [ key, label ] ) => (
							<div key={ key } className="eo-sso__fact">
								<dt>{ label }</dt>
								<dd className="eo-sso__mono">
									{ config[ key ] }
								</dd>
							</div>
						) ) }
				</dl>
			) }
			<FormField
				label={ __( 'Client ID', 'editorialorbit' ) }
				error={ errors.client }
			>
				<Input
					width="full"
					value={ clientId }
					disabled={ readOnly }
					onChange={ setClientId }
				/>
			</FormField>
			<FormField
				label={ __( 'Client secret', 'editorialorbit' ) }
				help={
					connection.oidc.client_secret.set
						? sprintf(
								/* translators: %s: last 4 characters. */
								__(
									'Saved, ends in %s. Type a new one to replace it.',
									'editorialorbit'
								),
								connection.oidc.client_secret.last4
						  )
						: __(
								'Stored encrypted. Nobody can read it back, only replace it.',
								'editorialorbit'
						  )
				}
			>
				<Input
					type="password"
					width="full"
					value={ secret }
					autoComplete="new-password"
					disabled={ readOnly }
					onChange={ setSecret }
				/>
			</FormField>
			<div>
				<Button
					variant="secondary"
					loading={ busy === 'save' }
					disabled={ readOnly || ! clientId.trim() }
					onClick={ () =>
						patch(
							secret
								? {
										client_id: clientId.trim(),
										client_secret: secret,
								  }
								: { client_id: clientId.trim() },
							'save'
						)
					}
				>
					{ __( 'Save client details', 'editorialorbit' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * Step 4: accounts, domains and group rules.
 *
 * @param {Object}   props
 * @param {Object}   props.context      Context.
 * @param {Object}   props.draft        `{jit_enabled, default_role, domains, group_rules}`.
 * @param {Function} props.setDraft     Change the draft.
 * @param {Object}   props.preset       Preset.
 * @param {boolean}  props.readOnly     Read-only.
 * @param {Array}    [props.scimGroups] Groups from automatic account updates.
 */
export function AccountsStep( {
	context,
	draft,
	setDraft,
	preset,
	readOnly,
	scimGroups = [],
} ) {
	return (
		<div className="eo-sso-wizard__step">
			<Toggle
				variant="trailing"
				label={ __(
					'Create accounts on first sign-in',
					'editorialorbit'
				) }
				description={ __(
					'People get a WordPress account the first time they sign in. Off: only people who already have one can sign in.',
					'editorialorbit'
				) }
				checked={ draft.jit_enabled }
				disabled={ readOnly }
				onChange={ ( on ) => setDraft( { jit_enabled: on } ) }
			/>
			<FormField
				label={ __( 'Default role', 'editorialorbit' ) }
				help={ __( 'For people no rule matches.', 'editorialorbit' ) }
			>
				<Select
					value={ draft.default_role }
					options={ defaultRoleOptions( context.roles ) }
					disabled={ readOnly }
					onChange={ ( value ) =>
						setDraft( { default_role: value } )
					}
				/>
			</FormField>
			<FormField
				label={ __( 'Allowed email domains', 'editorialorbit' ) }
				help={ __(
					'Separate them with commas. Accounts are made, or linked by email, only for these domains.',
					'editorialorbit'
				) }
			>
				<Input
					width="full"
					placeholder="lumen.com"
					value={ draft.domains }
					disabled={ readOnly }
					onChange={ ( text ) => setDraft( { domains: text } ) }
				/>
			</FormField>
			<h3 className="eo-sso__subhead">
				{ __( 'Groups and roles', 'editorialorbit' ) }
			</h3>
			<GroupRules
				rules={ draft.group_rules }
				onChange={ ( rules ) => setDraft( { group_rules: rules } ) }
				context={ context }
				scimGroups={ scimGroups }
				provider={ providerName( preset ) }
				readOnly={ readOnly }
			/>
		</div>
	);
}

/**
 * The wizard.
 *
 * @param {Object}   props
 * @param {Function} props.api          REST fetcher.
 * @param {Object}   props.context      Context.
 * @param {Function} props.navigate     Navigate.
 * @param {number}   props.step         Step 1–5.
 * @param {number}   props.connectionId Connection (from step 2 on).
 * @param {boolean}  props.readOnly     Read-only.
 */
export function SetupWizard( {
	api,
	context,
	navigate,
	step,
	connectionId,
	readOnly,
} ) {
	const toast = useToast();
	const confirm = useConfirm();
	const [ connection, setConnection ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ draft, setDraftState ] = useState( null );
	const [ tested, setTested ] = useState( false );
	const headingRef = useRef( null );

	const effectiveStep = connectionId ? step : 1;
	const preset = connection
		? findPreset( context.presets, connection.preset )
		: null;

	const load = useCallback( async () => {
		if ( ! connectionId ) {
			return;
		}
		setLoadError( '' );
		try {
			const response = normalizeConnection(
				await api( `/sso/connections/${ connectionId }` )
			);
			setConnection( response );
			setDraftState( {
				jit_enabled: response.jit_enabled,
				default_role: response.default_role,
				domains: response.allowed_domains.join( ', ' ),
				group_rules: response.group_rules,
				saved_rules: response.group_rules,
			} );
		} catch ( failure ) {
			setLoadError( errorMessage( failure ) );
		}
	}, [ api, connectionId ] );

	useEffect( () => {
		load();
	}, [ load ] );

	useEffect( () => {
		headingRef.current?.focus();
	}, [ effectiveStep ] );

	const go = ( next, id = connectionId ) =>
		navigate( {
			action: 'setup',
			step: next,
			connection: id || undefined,
		} );

	const create = async ( data ) => {
		setBusy( true );
		setError( '' );
		try {
			const response = normalizeConnection(
				await api( '/sso/connections', { method: 'POST', data } )
			);
			setConnection( response );
			go( 2, response.id );
		} catch ( failure ) {
			setError( errorMessage( failure ) );
		} finally {
			setBusy( false );
		}
	};

	const saveAccounts = async () => {
		const rules = cleanRules( draft.group_rules );
		const admins = newAdminGroups( rules, draft.saved_rules );
		const data = {
			jit_enabled: draft.jit_enabled,
			default_role: draft.default_role,
			allowed_domains: parseDomains( draft.domains ),
			group_rules: rules,
		};
		if ( admins.length ) {
			if ( ! ( await confirmAdminMapping( confirm, admins ) ) ) {
				return;
			}
			data.confirm_admin_mapping = true;
		}
		setBusy( true );
		setError( '' );
		try {
			const response = normalizeConnection(
				await api( `/sso/connections/${ connection.id }`, {
					method: 'PATCH',
					data,
				} )
			);
			setConnection( response );
			setDraftState( ( current ) => ( {
				...current,
				saved_rules: rules,
			} ) );
			go( 5 );
		} catch ( failure ) {
			setError( errorMessage( failure ) );
		} finally {
			setBusy( false );
		}
	};

	const turnOn = async () => {
		setBusy( true );
		setError( '' );
		try {
			await api( `/sso/connections/${ connection.id }`, {
				method: 'PATCH',
				data: { status: 'active' },
			} );
			toast.show( {
				variant: 'success',
				message: __(
					'Single sign-on is on. People see the button on the login page.',
					'editorialorbit'
				),
			} );
			navigate( {} );
		} catch ( failure ) {
			setError( errorMessage( failure ) );
		} finally {
			setBusy( false );
		}
	};

	// Upcoming steps are never clickable (the Stepper is linear), so they stay plain
	// "upcoming" before the connection exists too: no "Not available" badge on each.
	const steps = wizardSteps().map( ( item ) => {
		const n = Number( item.id );
		let status = 'upcoming';
		if ( n < effectiveStep ) {
			status = 'done';
		} else if ( n === effectiveStep ) {
			status = 'current';
		}
		return { ...item, status };
	} );

	if ( connectionId && ! connection && ! loadError ) {
		return (
			<Card>
				<SkeletonText
					lines={ 6 }
					label={ __( 'Loading', 'editorialorbit' ) }
				/>
			</Card>
		);
	}

	const canTurnOn =
		tested ||
		( connection &&
			[ 'tested', 'active', 'off' ].includes( connection.status ) );
	const title = wizardSteps()[ effectiveStep - 1 ].label;

	return (
		<Card as="section" className="eo-sso-wizard">
			<Stepper
				steps={ steps }
				current={ String( effectiveStep ) }
				label={ __( 'Set up single sign-on', 'editorialorbit' ) }
				onStepSelect={
					connectionId ? ( id ) => go( Number( id ) ) : undefined
				}
			/>
			<h2
				className="eo-sso-wizard__title"
				tabIndex={ -1 }
				ref={ headingRef }
			>
				{ title }
			</h2>
			{ loadError && <Banner kind="error">{ loadError }</Banner> }
			{ error && <Banner kind="error">{ error }</Banner> }

			{ effectiveStep === 1 && (
				<ProviderStep
					context={ context }
					onCreate={ create }
					busy={ busy }
					readOnly={ readOnly }
				/>
			) }
			{ connection && effectiveStep === 2 && (
				<CopyStep connection={ connection } preset={ preset } />
			) }
			{ connection &&
				effectiveStep === 3 &&
				connection.protocol === 'oidc' && (
					<OidcStep
						api={ api }
						connection={ connection }
						onSaved={ setConnection }
						readOnly={ readOnly }
					/>
				) }
			{ connection &&
				effectiveStep === 3 &&
				connection.protocol !== 'oidc' && (
					<MetadataStep
						api={ api }
						connection={ connection }
						onApplied={ () => load() }
						readOnly={ readOnly }
					/>
				) }
			{ connection && draft && effectiveStep === 4 && (
				<AccountsStep
					context={ context }
					draft={ draft }
					setDraft={ ( patch ) =>
						setDraftState( ( current ) => ( {
							...current,
							...patch,
						} ) )
					}
					preset={ preset }
					readOnly={ readOnly }
				/>
			) }
			{ connection && effectiveStep === 5 && (
				<div className="eo-sso-wizard__step">
					<p className="eo-sso__lead">
						{ __(
							'Sign in as a test person in the new window. You stay signed in here as yourself, and nobody else sees the button yet.',
							'editorialorbit'
						) }
					</p>
					<TestSignIn
						api={ api }
						connection={ connection }
						readOnly={ readOnly }
						onDone={ ( result ) => {
							if ( result.passed ) {
								setTested( true );
							}
						} }
					/>
					{ preset?.scim && (
						<p className="eo-sso__muted">
							{ __(
								'Next, you can let your provider add and turn off accounts by itself under Automatic account updates.',
								'editorialorbit'
							) }
						</p>
					) }
					{ preset?.note && (
						<Banner kind="info">{ preset.note }</Banner>
					) }
				</div>
			) }

			{ effectiveStep > 1 && connection && (
				<div className="eo-sso-wizard__nav">
					<Button
						variant="tertiary"
						onClick={ () => go( effectiveStep - 1 ) }
					>
						{ __( 'Back', 'editorialorbit' ) }
					</Button>
					{ effectiveStep < 4 && (
						<Button
							variant="primary"
							disabled={
								effectiveStep === 3 &&
								connection.protocol !== 'oidc' &&
								! (
									connection.idp.entity_id &&
									connection.idp.sso_url
								)
							}
							disabledReason={ __(
								'Read the provider’s metadata first.',
								'editorialorbit'
							) }
							onClick={ () => go( effectiveStep + 1 ) }
						>
							{ __( 'Continue', 'editorialorbit' ) }
						</Button>
					) }
					{ effectiveStep === 4 && (
						<Button
							variant="primary"
							loading={ busy }
							disabled={ readOnly }
							onClick={ saveAccounts }
						>
							{ __( 'Save and continue', 'editorialorbit' ) }
						</Button>
					) }
					{ effectiveStep === 5 && (
						<Button
							variant="primary"
							loading={ busy }
							disabled={ readOnly || ! canTurnOn }
							disabledReason={ __(
								'Test sign-in first',
								'editorialorbit'
							) }
							onClick={ turnOn }
						>
							{ __( 'Turn on single sign-on', 'editorialorbit' ) }
						</Button>
					) }
				</div>
			) }
		</Card>
	);
}
