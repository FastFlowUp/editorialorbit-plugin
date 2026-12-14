/**
 * One connection (SCR-SSO-01 `&connection={id}`; EO-SSO-001…006, 015): on/off, test sign-in,
 * provider details, security certificates (EO-SSO-002), groups and roles, Advanced options and
 * removing the provider.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Breadcrumb,
	Button,
	Card,
	Dialog,
	Fold,
	FormField,
	Input,
	SkeletonText,
	StatusPill,
	Textarea,
	Toggle,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../settings/api';
import {
	cleanRules,
	daysUntil,
	findPreset,
	fingerprintText,
	newAdminGroups,
	normalizeConnection,
	parseDomains,
	providerName,
	shortDate,
	statusChip,
	turnOnBlocked,
	viewUrl,
} from './sso-utils';
import { AccountsStep, confirmAdminMapping, OidcStep } from './SetupWizard';
import { TestSignIn } from './TestSignIn';
import { SetupCheck } from './SetupCheck';
import { Monogram } from './ConnectionsOverview';

/**
 * Words for a certificate status.
 *
 * @param {string} status `in_use`, `next`, `expired`.
 * @return {{label: string, tone: string}} Badge.
 */
export function certificateBadge( status ) {
	switch ( status ) {
		case 'in_use':
			return { label: __( 'In use', 'editorialorbit' ), tone: 'ok' };
		case 'next':
			return { label: __( 'Next', 'editorialorbit' ), tone: 'accent' };
		default:
			return { label: __( 'Expired', 'editorialorbit' ), tone: 'error' };
	}
}

/**
 * Security certificates (EO-SSO-002).
 *
 * @param {Object}   props
 * @param {Function} props.api        REST fetcher.
 * @param {Object}   props.connection Connection.
 * @param {Function} props.reload     Reload the connection.
 * @param {boolean}  props.readOnly   Read-only.
 */
function Certificates( { api, connection, reload, readOnly } ) {
	const toast = useToast();
	const confirm = useConfirm();
	const [ certs, setCerts ] = useState( connection.certificates );
	const [ site, setSite ] = useState( connection.sp_certificate || null );
	const [ adding, setAdding ] = useState( false );
	const [ pem, setPem ] = useState( '' );
	const [ pemError, setPemError ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	const base = `/sso/connections/${ connection.id }`;
	const scope = connection.scope === 'network' ? '?scope=network' : '';
	const provider = providerName(
		findPreset( window.eorbSsoSettings?.presets || [], connection.preset )
	);

	useEffect( () => {
		setCerts( connection.certificates );
		setSite( connection.sp_certificate || null );
	}, [ connection ] );

	const add = async () => {
		setBusy( 'add' );
		setPemError( '' );
		try {
			const response = await api( `${ base }/certificates${ scope }`, {
				method: 'POST',
				data: { pem },
			} );
			setCerts( response.certificates || [] );
			setAdding( false );
			setPem( '' );
			toast.show( {
				variant: 'success',
				message: __( 'Certificate added.', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			setPemError(
				failure?.code === 'eorb_certificate_limit'
					? __(
							'There are already two certificates. Remove the old one first.',
							'editorialorbit'
					  )
					: errorMessage( failure )
			);
		} finally {
			setBusy( '' );
		}
	};

	const remove = async ( cert ) => {
		const ok = await confirm( {
			title: __( 'Remove this certificate?', 'editorialorbit' ),
			description: sprintf(
				/* translators: %s: fingerprint. */
				__( 'Sign-ins signed with %s stop working.', 'editorialorbit' ),
				fingerprintText( cert.fingerprint_sha256 )
			),
			confirmLabel: __( 'Remove certificate', 'editorialorbit' ),
			tone: 'danger',
		} );
		if ( ! ok ) {
			return;
		}
		setBusy( cert.fingerprint_sha256 );
		try {
			const response = await api(
				`${ base }/certificates/${ encodeURIComponent(
					cert.fingerprint_sha256
				) }${ scope }`,
				{ method: 'DELETE' }
			);
			setCerts( response.certificates || [] );
			toast.show( {
				variant: 'success',
				message: __( 'Certificate removed.', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setBusy( '' );
		}
	};

	const siteAction = async ( action ) => {
		setBusy( action );
		try {
			const response = await api( `${ base }/sp-certificate${ scope }`, {
				method: 'POST',
				data: { action },
			} );
			setSite( response );
			toast.show( {
				variant: 'success',
				message:
					action === 'switch'
						? __(
								'Switched to the new certificate.',
								'editorialorbit'
						  )
						: sprintf(
								/* translators: %s: provider product. */
								__(
									'New certificate made. Add it in %s, then switch.',
									'editorialorbit'
								),
								provider
						  ),
			} );
			reload();
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setBusy( '' );
		}
	};

	const columns = [
		{
			id: 'fingerprint',
			header: __( 'Fingerprint (SHA-256)', 'editorialorbit' ),
			minWidth: 220,
			cell: ( { row } ) => (
				<span
					className="eo-sso__mono"
					title={ fingerprintText(
						row.original.fingerprint_sha256,
						true
					) }
				>
					{ fingerprintText( row.original.fingerprint_sha256 ) }
				</span>
			),
		},
		{
			id: 'until',
			header: __( 'Valid until', 'editorialorbit' ),
			minWidth: 120,
			cell: ( { row } ) => {
				const days = daysUntil( row.original.not_after );
				return (
					<span
						className={
							days !== null && days <= 30 && days >= 0
								? 'eo-sso__cert--soon'
								: undefined
						}
					>
						{ shortDate( row.original.not_after ) }
					</span>
				);
			},
		},
		{
			id: 'status',
			header: __( 'Status', 'editorialorbit' ),
			minWidth: 96,
			cell: ( { row } ) => {
				const badge = certificateBadge( row.original.status );
				return <Badge tone={ badge.tone }>{ badge.label }</Badge>;
			},
		},
		{
			id: 'actions',
			header: () => (
				<span className="eo-visually-hidden">
					{ __( 'Actions', 'editorialorbit' ) }
				</span>
			),
			align: 'end',
			minWidth: 96,
			cell: ( { row } ) =>
				row.original.status === 'in_use' && certs.length < 2 ? null : (
					<Button
						variant="tertiary"
						size="sm"
						disabled={
							readOnly || busy === row.original.fingerprint_sha256
						}
						onClick={ () => remove( row.original ) }
					>
						{ __( 'Remove', 'editorialorbit' ) }
					</Button>
				),
		},
	];

	return (
		<Card
			as="section"
			title={ __( 'Security certificates', 'editorialorbit' ) }
			headingLevel={ 2 }
			actions={
				<Button
					variant="secondary"
					size="sm"
					disabled={ readOnly || certs.length >= 2 }
					disabledReason={ __(
						'There are already two certificates.',
						'editorialorbit'
					) }
					onClick={ () => setAdding( true ) }
				>
					{ __( 'Add the next certificate', 'editorialorbit' ) }
				</Button>
			}
		>
			<p className="eo-sso__lead">
				{ sprintf(
					/* translators: %s: provider product. */
					__(
						'Sign-ins must be signed with one of %s’s certificates. Add the next one before the current one expires.',
						'editorialorbit'
					),
					provider
				) }
			</p>
			<DataTable
				caption={ __( 'Provider certificates', 'editorialorbit' ) }
				columns={ columns }
				data={ certs }
				getRowId={ ( row ) => row.fingerprint_sha256 }
				virtualize={ false }
				empty={
					<p className="eo-sso__muted">
						{ __(
							'No certificate yet. Read the provider’s metadata or add one.',
							'editorialorbit'
						) }
					</p>
				}
			/>
			<div className="eo-sso__site-cert">
				<h3 className="eo-sso__subhead">
					{ __( 'This site’s certificate', 'editorialorbit' ) }
				</h3>
				<p className="eo-sso__muted">
					{ site?.current
						? sprintf(
								/* translators: 1: fingerprint, 2: date. */
								__(
									'In use: %1$s, valid until %2$s.',
									'editorialorbit'
								),
								fingerprintText( site.current.fingerprint ),
								shortDate( site.current.not_after )
						  )
						: __(
								'Used to sign our requests to the provider. Made when the provider first needs it.',
								'editorialorbit'
						  ) }
					{ site?.next
						? ` ${ sprintf(
								/* translators: %s: fingerprint. */
								__(
									'Next: %s. Our metadata lists both until you switch.',
									'editorialorbit'
								),
								fingerprintText( site.next.fingerprint )
						  ) }`
						: '' }
				</p>
				<div className="eo-sso__inline">
					<Button
						variant="secondary"
						size="sm"
						loading={ busy === 'create_next' }
						disabled={ readOnly || Boolean( site?.next ) }
						onClick={ () => siteAction( 'create_next' ) }
					>
						{ __( 'Make a new certificate', 'editorialorbit' ) }
					</Button>
					{ site?.next && (
						<Button
							variant="secondary"
							size="sm"
							loading={ busy === 'switch' }
							disabled={ readOnly }
							onClick={ () => siteAction( 'switch' ) }
						>
							{ __(
								'Switch to the new certificate',
								'editorialorbit'
							) }
						</Button>
					) }
				</div>
			</div>
			<Dialog
				open={ adding }
				onOpenChange={ setAdding }
				title={ __( 'Add the next certificate', 'editorialorbit' ) }
				description={ sprintf(
					/* translators: %s: provider product. */
					__(
						'Paste the certificate from %s, starting with -----BEGIN CERTIFICATE-----.',
						'editorialorbit'
					),
					provider
				) }
				primaryAction={ {
					label: __( 'Add certificate', 'editorialorbit' ),
					onAction: add,
					disabledReason: pem.trim()
						? undefined
						: __( 'Paste a certificate first.', 'editorialorbit' ),
				} }
			>
				<FormField
					label={ __( 'Certificate (PEM)', 'editorialorbit' ) }
					hideLabel
					error={ pemError || undefined }
				>
					<Textarea
						variant="mono"
						rows={ 8 }
						value={ pem }
						onChange={ setPem }
					/>
				</FormField>
			</Dialog>
		</Card>
	);
}

/**
 * Advanced options (technical names next to each, R48).
 *
 * @param {Object}   props
 * @param {Object}   props.connection Connection.
 * @param {Object}   props.draft      Draft.
 * @param {Function} props.setDraft   Change the draft.
 * @param {string}   props.provider   Provider product.
 * @param {boolean}  props.readOnly   Read-only.
 */
function Advanced( { connection, draft, setDraft, provider, readOnly } ) {
	const saml = connection.protocol !== 'oidc';
	const option = ( key, label, help ) => (
		<Toggle
			key={ key }
			variant="trailing"
			label={ label }
			description={ `${ help } ${ key }.` }
			checked={ draft.options[ key ] === true }
			disabled={ readOnly }
			onChange={ ( on ) =>
				setDraft( { options: { ...draft.options, [ key ]: on } } )
			}
		/>
	);
	const attr = ( key, label ) => (
		<FormField
			key={ key }
			label={ label }
			help={ `attribute_map.${ key }` }
		>
			<Input
				width="full"
				className="eo-sso__mono"
				value={ draft.attribute_map[ key ] || '' }
				disabled={ readOnly }
				onChange={ ( text ) =>
					setDraft( {
						attribute_map: {
							...draft.attribute_map,
							[ key ]: text,
						},
					} )
				}
			/>
		</FormField>
	);

	return (
		<Fold
			title={ __( 'Advanced', 'editorialorbit' ) }
			summary={
				saml
					? sprintf(
							/* translators: %s: provider product. */
							__(
								'Sign-in started from %s, signing, attribute names',
								'editorialorbit'
							),
							provider
					  )
					: __(
							'Attribute names, keep roles in sync',
							'editorialorbit'
					  )
			}
			persistKey="eorb-settings-sso-connection-advanced"
		>
			<div className="eo-sso__advanced">
				<FormField
					label={ __( 'Button words', 'editorialorbit' ) }
					help={ sprintf(
						/* translators: %s: default button words. */
						__(
							'Empty: “Sign in with %s”. button_label.',
							'editorialorbit'
						),
						connection.name
					) }
				>
					<Input
						width="full"
						value={ draft.button_label }
						maxLength={ 100 }
						disabled={ readOnly }
						onChange={ ( text ) =>
							setDraft( { button_label: text } )
						}
					/>
				</FormField>
				<Toggle
					variant="trailing"
					label={ __(
						'Keep roles in sync with groups',
						'editorialorbit'
					) }
					description={ __(
						'Roles and mapped teams follow the groups on every sign-in. sync_roles.',
						'editorialorbit'
					) }
					checked={ draft.sync_roles }
					disabled={ readOnly }
					onChange={ ( on ) => setDraft( { sync_roles: on } ) }
				/>
				{ saml &&
					option(
						'allow_idp_initiated',
						sprintf(
							/* translators: %s: provider product. */
							__(
								'Allow sign-in started from %s',
								'editorialorbit'
							),
							provider
						),
						__(
							'Lets people start from the provider’s app list. Off is safer.',
							'editorialorbit'
						)
					) }
				{ saml &&
					option(
						'sign_requests',
						__( 'Sign our requests', 'editorialorbit' ),
						__(
							'Sign sign-in and sign-out requests with this site’s certificate.',
							'editorialorbit'
						)
					) }
				{ saml &&
					option(
						'want_assertions_signed',
						__( 'Require signed assertions', 'editorialorbit' ),
						__(
							'Refuse answers whose assertion isn’t signed.',
							'editorialorbit'
						)
					) }
				{ saml &&
					option(
						'want_messages_signed',
						__( 'Require signed responses', 'editorialorbit' ),
						__(
							'Refuse answers whose whole response isn’t signed.',
							'editorialorbit'
						)
					) }
				{ saml &&
					option(
						'want_assertions_encrypted',
						__( 'Require encrypted assertions', 'editorialorbit' ),
						__(
							'The provider encrypts the assertion with this site’s certificate.',
							'editorialorbit'
						)
					) }
				{ saml &&
					option(
						'lowercase_urlencoding',
						__( 'Lower-case URL encoding', 'editorialorbit' ),
						__(
							'Only for providers such as older ADFS that need it.',
							'editorialorbit'
						)
					) }
				{ saml && (
					<FormField
						label={ __( 'Name ID format', 'editorialorbit' ) }
						help="name_id_format"
					>
						<Input
							width="full"
							className="eo-sso__mono"
							value={ draft.options.name_id_format || '' }
							disabled={ readOnly }
							onChange={ ( text ) =>
								setDraft( {
									options: {
										...draft.options,
										name_id_format: text,
									},
								} )
							}
						/>
					</FormField>
				) }
				{ saml && (
					<FormField
						label={ __( 'Link people by', 'editorialorbit' ) }
						help={ __(
							'NameID, or the name of an attribute with a stable ID. link_attribute.',
							'editorialorbit'
						) }
					>
						<Input
							width="full"
							className="eo-sso__mono"
							value={ draft.options.link_attribute || 'NameID' }
							disabled={ readOnly }
							onChange={ ( text ) =>
								setDraft( {
									options: {
										...draft.options,
										link_attribute: text,
									},
								} )
							}
						/>
					</FormField>
				) }
				{ attr( 'email', __( 'Email attribute', 'editorialorbit' ) ) }
				{ attr(
					'first_name',
					__( 'First name attribute', 'editorialorbit' )
				) }
				{ attr(
					'last_name',
					__( 'Last name attribute', 'editorialorbit' )
				) }
				{ attr(
					'display_name',
					__( 'Display name attribute', 'editorialorbit' )
				) }
				{ attr( 'groups', __( 'Groups attribute', 'editorialorbit' ) ) }
				{ ! saml &&
					attr(
						'external_id',
						__( 'Stable ID claim', 'editorialorbit' )
					) }
			</div>
		</Fold>
	);
}

/**
 * The connection page.
 *
 * @param {Object}   props
 * @param {Function} props.api          REST fetcher.
 * @param {Object}   props.context      Context.
 * @param {Function} props.navigate     Navigate.
 * @param {number}   props.connectionId Connection.
 * @param {boolean}  props.readOnly     Read-only.
 */
export function ConnectionPage( {
	api,
	context,
	navigate,
	connectionId,
	readOnly,
} ) {
	const toast = useToast();
	const confirm = useConfirm();
	const [ connection, setConnection ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ draft, setDraftState ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ switching, setSwitching ] = useState( false );
	const [ scimGroups, setScimGroups ] = useState( [] );

	const reset = ( c ) =>
		setDraftState( {
			name: c.name || '',
			button_label: c.button_label || '',
			idp: { ...c.idp },
			jit_enabled: c.jit_enabled,
			default_role: c.default_role,
			domains: c.allowed_domains.join( ', ' ),
			group_rules: c.group_rules,
			saved_rules: c.group_rules,
			sync_roles: c.sync_roles,
			options: { ...c.options },
			attribute_map: { ...c.attribute_map },
		} );

	const load = useCallback( async () => {
		setError( '' );
		try {
			const c = normalizeConnection(
				await api( `/sso/connections/${ connectionId }` )
			);
			setConnection( c );
			reset( c );
			if ( c.scim_enabled ) {
				api( `/sso/scim-groups?connection_id=${ c.id }` )
					.then( ( rows ) =>
						setScimGroups( Array.isArray( rows ) ? rows : [] )
					)
					.catch( () => setScimGroups( [] ) );
			}
		} catch ( failure ) {
			setError( errorMessage( failure ) );
		}
	}, [ api, connectionId ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const preset = useMemo(
		() =>
			connection
				? findPreset( context.presets, connection.preset )
				: null,
		[ connection, context.presets ]
	);

	if ( error && ! connection ) {
		return (
			<Banner
				kind="error"
				actions={
					<Button
						variant="secondary"
						onClick={ () => navigate( {} ) }
					>
						{ __( 'Back to single sign-on', 'editorialorbit' ) }
					</Button>
				}
			>
				{ error }
			</Banner>
		);
	}
	if ( ! connection || ! draft ) {
		return (
			<Card>
				<SkeletonText
					lines={ 8 }
					label={ __( 'Loading', 'editorialorbit' ) }
				/>
			</Card>
		);
	}

	const provider = providerName( preset );
	const chip = statusChip( connection.status );
	const blocked = turnOnBlocked( connection );
	const setDraft = ( patch ) =>
		setDraftState( ( current ) => ( { ...current, ...patch } ) );

	const save = async () => {
		const rules = cleanRules( draft.group_rules );
		const data = {
			name: draft.name.trim() || connection.name,
			button_label: draft.button_label.trim(),
			jit_enabled: draft.jit_enabled,
			default_role: draft.default_role,
			allowed_domains: parseDomains( draft.domains ),
			group_rules: rules,
			sync_roles: draft.sync_roles,
			options: draft.options,
			attribute_map: draft.attribute_map,
		};
		if ( connection.protocol !== 'oidc' ) {
			data.idp = draft.idp;
		}
		const admins = newAdminGroups( rules, draft.saved_rules );
		if ( admins.length ) {
			if ( ! ( await confirmAdminMapping( confirm, admins ) ) ) {
				return;
			}
			data.confirm_admin_mapping = true;
		}
		setSaving( true );
		try {
			const c = normalizeConnection(
				await api( `/sso/connections/${ connection.id }`, {
					method: 'PATCH',
					data,
				} )
			);
			setConnection( c );
			reset( c );
			toast.show( {
				variant: 'success',
				message: __( 'Saved.', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		} finally {
			setSaving( false );
		}
	};

	const switchStatus = async ( on ) => {
		setSwitching( true );
		try {
			const c = normalizeConnection(
				await api( `/sso/connections/${ connection.id }`, {
					method: 'PATCH',
					data: { status: on ? 'active' : 'off' },
				} )
			);
			setConnection( c );
			toast.show( {
				variant: 'success',
				message: on
					? __(
							'Single sign-on is on. People see the button on the login page.',
							'editorialorbit'
					  )
					: __(
							'Single sign-on is off for this provider.',
							'editorialorbit'
					  ),
			} );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message:
					failure?.code === 'eorb_sso_not_tested'
						? __( 'Test sign-in first', 'editorialorbit' )
						: errorMessage( failure ),
			} );
		} finally {
			setSwitching( false );
		}
	};

	const remove = async () => {
		const ok = await confirm( {
			title: sprintf(
				/* translators: %s: provider name. */
				__( 'Remove %s?', 'editorialorbit' ),
				connection.name
			),
			description: __(
				'People can’t sign in with it any more. Their WordPress accounts and work stay.',
				'editorialorbit'
			),
			confirmLabel: __( 'Remove sign-in provider', 'editorialorbit' ),
			tone: 'danger',
		} );
		if ( ! ok ) {
			return;
		}
		try {
			await api( `/sso/connections/${ connection.id }?confirm=true`, {
				method: 'DELETE',
			} );
			toast.show( {
				variant: 'success',
				message: __( 'Sign-in provider removed.', 'editorialorbit' ),
			} );
			navigate( {} );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message:
					failure?.code === 'eorb_sso_required_last'
						? __(
								'This is the last provider and single sign-on is required. Turn off Require single sign-on first.',
								'editorialorbit'
						  )
						: errorMessage( failure ),
			} );
		}
	};

	return (
		<div className="eo-sso__connection">
			<Breadcrumb
				items={ [
					{
						label: __( 'Single sign-on', 'editorialorbit' ),
						href: viewUrl( {} ),
					},
					{ label: connection.name },
				] }
				onClick={ ( event ) => {
					if ( event.target.closest?.( 'a' ) ) {
						event.preventDefault();
						navigate( {} );
					}
				} }
			/>
			<Card className="eo-sso__connection-head" padding="sm">
				<div className="eo-sso__connection-row">
					<Monogram name={ connection.name } />
					<div className="eo-sso__connection-title">
						<h2>{ connection.name }</h2>
						<span className="eo-sso__protocol">
							{ connection.protocol === 'oidc'
								? __( 'OpenID Connect', 'editorialorbit' )
								: __( 'SAML', 'editorialorbit' ) }
							{ preset ? ` · ${ preset.name }` : '' }
						</span>
					</div>
					<StatusPill
						variant="custom"
						label={ chip.label }
						color={ chip.color }
					/>
					<Toggle
						label={ __( 'On', 'editorialorbit' ) }
						checked={ connection.status === 'active' }
						loading={ switching }
						disabled={ readOnly || Boolean( blocked ) }
						description={ blocked || undefined }
						onChange={ switchStatus }
					/>
				</div>
			</Card>

			<Card
				as="section"
				title={ __( 'Test sign-in', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<TestSignIn
					api={ api }
					connection={ connection }
					readOnly={ readOnly }
					onDone={ () => load() }
				/>
			</Card>

			{ connection.scim_enabled && (
				<Card
					as="section"
					title={ __( 'Check set-up', 'editorialorbit' ) }
					headingLevel={ 2 }
				>
					<SetupCheck api={ api } connection={ connection } />
				</Card>
			) }

			<Card
				as="section"
				title={ __( 'Provider details', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<FormField label={ __( 'Name', 'editorialorbit' ) }>
					<Input
						width="full"
						maxLength={ 100 }
						value={ draft.name }
						disabled={ readOnly }
						onChange={ ( text ) => setDraft( { name: text } ) }
					/>
				</FormField>
				{ connection.protocol === 'oidc' ? (
					<OidcStep
						api={ api }
						connection={ connection }
						onSaved={ setConnection }
						readOnly={ readOnly }
					/>
				) : (
					<>
						<FormField
							label={ __(
								'Provider ID (entity ID)',
								'editorialorbit'
							) }
						>
							<Input
								width="full"
								className="eo-sso__mono"
								value={ draft.idp.entity_id }
								disabled={ readOnly }
								onChange={ ( text ) =>
									setDraft( {
										idp: { ...draft.idp, entity_id: text },
									} )
								}
							/>
						</FormField>
						<FormField
							label={ __(
								'Provider’s sign-in address',
								'editorialorbit'
							) }
						>
							<Input
								type="url"
								width="full"
								className="eo-sso__mono"
								value={ draft.idp.sso_url }
								disabled={ readOnly }
								onChange={ ( text ) =>
									setDraft( {
										idp: { ...draft.idp, sso_url: text },
									} )
								}
							/>
						</FormField>
						<FormField
							label={ __(
								'Provider’s sign-out address',
								'editorialorbit'
							) }
							optional
						>
							<Input
								type="url"
								width="full"
								className="eo-sso__mono"
								value={ draft.idp.slo_url }
								disabled={ readOnly }
								onChange={ ( text ) =>
									setDraft( {
										idp: { ...draft.idp, slo_url: text },
									} )
								}
							/>
						</FormField>
						<p>
							<Button
								variant="link"
								onClick={ () =>
									navigate( {
										action: 'setup',
										step: 2,
										connection: connection.id,
									} )
								}
							>
								{ __(
									'See the values to copy into the provider',
									'editorialorbit'
								) }
							</Button>
						</p>
					</>
				) }
			</Card>

			{ connection.protocol !== 'oidc' && (
				<Certificates
					api={ api }
					connection={ connection }
					reload={ load }
					readOnly={ readOnly }
				/>
			) }

			<Card
				as="section"
				title={ __( 'Accounts, groups and roles', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<AccountsStep
					context={ context }
					draft={ draft }
					setDraft={ setDraft }
					preset={ preset }
					readOnly={ readOnly }
					scimGroups={ scimGroups }
				/>
			</Card>

			<Advanced
				connection={ connection }
				draft={ draft }
				setDraft={ setDraft }
				provider={ provider }
				readOnly={ readOnly }
			/>

			<div className="eo-sso__footer">
				<Button
					variant="danger-secondary"
					disabled={ readOnly }
					onClick={ remove }
				>
					{ __( 'Remove sign-in provider', 'editorialorbit' ) }
				</Button>
				<span className="eo-sso__footer-end">
					<Button
						variant="tertiary"
						onClick={ () => reset( connection ) }
						disabled={ saving }
					>
						{ __( 'Cancel', 'editorialorbit' ) }
					</Button>
					<Button
						variant="primary"
						loading={ saving }
						disabled={ readOnly }
						onClick={ save }
					>
						{ __( 'Save changes', 'editorialorbit' ) }
					</Button>
				</span>
			</div>
		</div>
	);
}
