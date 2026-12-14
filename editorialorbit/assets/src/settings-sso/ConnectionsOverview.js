/**
 * The list view of SCR-SSO-01: sign-in providers, Sign-in rules and the Automatic account
 * updates strip. Empty state when there is no provider yet.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	EmptyState,
	List,
	ListItem,
	SkeletonText,
	StatusPill,
	Dialog,
} from '@editorialorbit/ui';
import { errorMessage } from '../settings/api';
import {
	ago,
	daysUntil,
	expiringCertificate,
	findPreset,
	normalizeConnection,
	providerName,
	shortDate,
	statusChip,
} from './sso-utils';
import { SignInRules } from './SignInRules';
import { TestSignIn } from './TestSignIn';

/**
 * A monogram for a provider (no brand marks inside wp-admin).
 *
 * @param {Object} props
 * @param {string} props.name Name.
 */
export function Monogram( { name } ) {
	const letter = String( name || '?' )
		.trim()
		.charAt( 0 )
		.toUpperCase();
	return (
		<span className="eo-sso__monogram" aria-hidden="true">
			{ letter || '?' }
		</span>
	);
}

/**
 * One provider row.
 *
 * @param {Object}   props
 * @param {Object}   props.connection Connection.
 * @param {Object}   props.context    Context.
 * @param {Function} props.navigate   Navigate.
 * @param {Function} props.onTest     Test.
 * @param {boolean}  props.readOnly   Read-only.
 */
function ProviderRow( { connection, context, navigate, onTest, readOnly } ) {
	const chip = statusChip( connection.status );
	const preset = findPreset( context.presets, connection.preset );
	const certDays = daysUntil( connection.cert_expires_at );
	const facts = [
		sprintf(
			/* translators: %d: number of people. */
			_n( '%d person', '%d people', connection.people, 'editorialorbit' ),
			connection.people
		),
	];
	if ( connection.last_login_at ) {
		facts.push(
			sprintf(
				/* translators: %s: time, e.g. "3 min ago". */
				__( 'last sign-in %s', 'editorialorbit' ),
				ago( connection.last_login_at )
			)
		);
	}

	return (
		<ListItem
			className="eo-sso__provider"
			leading={ <Monogram name={ connection.name } /> }
			title={
				<span className="eo-sso__provider-name">
					{ connection.name }
					<span className="eo-sso__protocol">
						{ connection.protocol === 'oidc'
							? __( 'OpenID Connect', 'editorialorbit' )
							: __( 'SAML', 'editorialorbit' ) }
						{ preset && ! /^generic_/.test( preset.key )
							? ` · ${ preset.name }`
							: '' }
					</span>
				</span>
			}
			secondary={
				<>
					{ facts.join( ' · ' ) }
					{ connection.cert_expires_at && (
						<span
							className={
								certDays !== null && certDays <= 30
									? 'eo-sso__cert eo-sso__cert--soon'
									: 'eo-sso__cert'
							}
						>
							{ ' · ' }
							{ sprintf(
								/* translators: %s: date. */
								__(
									'certificate valid until %s',
									'editorialorbit'
								),
								shortDate( connection.cert_expires_at )
							) }
						</span>
					) }
				</>
			}
			meta={
				<StatusPill
					variant="custom"
					label={ chip.label }
					color={ chip.color }
					size="sm"
				/>
			}
			actions={
				<>
					<Button
						variant="tertiary"
						size="sm"
						disabled={ readOnly }
						onClick={ () => onTest( connection ) }
					>
						{ __( 'Test sign-in', 'editorialorbit' ) }
					</Button>
					<Button
						variant="secondary"
						size="sm"
						onClick={ () =>
							navigate( { connection: connection.id } )
						}
						aria-label={ sprintf(
							/* translators: %s: provider name. */
							__( 'Edit %s', 'editorialorbit' ),
							connection.name
						) }
					>
						{ __( 'Edit', 'editorialorbit' ) }
					</Button>
				</>
			}
		/>
	);
}

/**
 * The list view.
 *
 * @param {Object}   props
 * @param {Function} props.api      REST fetcher.
 * @param {Object}   props.context  Context.
 * @param {Function} props.navigate Navigate.
 * @param {boolean}  props.readOnly Read-only.
 */
export function ConnectionsOverview( { api, context, navigate, readOnly } ) {
	const [ connections, setConnections ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ testing, setTesting ] = useState( null );

	const load = useCallback( async () => {
		setError( '' );
		try {
			const rows = await api( '/sso/connections' );
			setConnections(
				( Array.isArray( rows ) ? rows : [] ).map( normalizeConnection )
			);
		} catch ( failure ) {
			setConnections( [] );
			setError( errorMessage( failure ) );
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	if ( connections === null ) {
		return (
			<Card>
				<SkeletonText
					lines={ 5 }
					label={ __( 'Loading single sign-on', 'editorialorbit' ) }
				/>
			</Card>
		);
	}

	const start = (
		<Button
			variant="primary"
			disabled={ readOnly }
			onClick={ () => navigate( { action: 'setup', step: 1 } ) }
		>
			{ __( 'Set up single sign-on', 'editorialorbit' ) }
		</Button>
	);
	const network = context.network;
	// Network Admin › EditorialOrbit › Single sign-on (EO-SSO-017): providers only; Sign-in
	// rules and automatic account updates stay per site.
	const networkAdmin = context.networkAdmin;
	const usingNetwork =
		! networkAdmin && network.multisite && network.usesNetwork;
	const expiring = connections
		.map( ( connection ) => ( {
			connection,
			cert: expiringCertificate( connection.certificates ),
		} ) )
		.find( ( row ) => row.cert );
	const scimConnection = connections.find(
		( c ) => c.preset !== 'google' && c.status !== 'draft'
	);
	const firstActive =
		connections.find( ( c ) => c.status === 'active' ) || connections[ 0 ];

	return (
		<div className="eo-sso__overview">
			{ error && (
				<Banner
					kind="error"
					actions={
						<Button variant="secondary" onClick={ load }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ error }
				</Banner>
			) }

			{ expiring && (
				<Banner
					kind="warning"
					actions={
						<Button
							variant="secondary"
							onClick={ () =>
								navigate( {
									connection: expiring.connection.id,
								} )
							}
						>
							{ __( 'Add certificate', 'editorialorbit' ) }
						</Button>
					}
				>
					{ sprintf(
						/* translators: 1: provider name, 2: date, 3: provider product, e.g. "Okta". */
						__(
							'%1$s’s certificate expires on %2$s. Add the new one from %3$s.',
							'editorialorbit'
						),
						expiring.connection.name,
						shortDate( expiring.cert.not_after ),
						providerName(
							findPreset(
								context.presets,
								expiring.connection.preset
							)
						)
					) }
				</Banner>
			) }

			{ usingNetwork && (
				<Card
					as="section"
					title={ __( 'Sign-in provider', 'editorialorbit' ) }
					headingLevel={ 2 }
				>
					<div className="eo-sso__network">
						<Monogram
							name={ network.networkConnection?.name || 'N' }
						/>
						<div>
							<p className="eo-sso__network-title">
								{ __(
									'Using the network’s sign-in provider',
									'editorialorbit'
								) }
								{ network.networkConnection
									? ` · ${ network.networkConnection.name }`
									: '' }
							</p>
							<p className="eo-sso__muted">
								{ network.allowSiteOverride
									? __(
											'A network admin manages it. You can use this site’s own provider instead, under Sign-in rules.',
											'editorialorbit'
									  )
									: __(
											'Sites on this network can’t use their own sign-in provider.',
											'editorialorbit'
									  ) }
							</p>
						</div>
					</div>
				</Card>
			) }

			{ connections.length === 0 && ! usingNetwork && (
				<Card>
					<EmptyState
						size="page"
						kind="first"
						title={ __(
							'Let your team sign in with their company account',
							'editorialorbit'
						) }
						message={ __(
							'Connect Okta, Microsoft Entra ID, Google Workspace or any SAML or OpenID provider. It takes about 15 minutes.',
							'editorialorbit'
						) }
						action={ start }
					/>
				</Card>
			) }

			{ connections.length > 0 && (
				<Card
					as="section"
					title={ __( 'Sign-in providers', 'editorialorbit' ) }
					headingLevel={ 2 }
					actions={ start }
					padding="none"
				>
					<p className="eo-sso__lead eo-sso__lead--padded">
						{ __(
							'People see one button for each provider that’s on, on the login page.',
							'editorialorbit'
						) }
					</p>
					<List
						variant="flush"
						label={ __( 'Sign-in providers', 'editorialorbit' ) }
					>
						{ connections.map( ( connection ) => (
							<ProviderRow
								key={ connection.id }
								connection={ connection }
								context={ context }
								navigate={ navigate }
								readOnly={ readOnly }
								onTest={ setTesting }
							/>
						) ) }
					</List>
				</Card>
			) }

			{ ! networkAdmin && ( connections.length > 0 || usingNetwork ) && (
				<SignInRules
					connections={ connections }
					context={ context }
					readOnly={ readOnly }
					providerLabel={
						usingNetwork
							? network.networkConnection?.name
							: firstActive?.name
					}
					preset={ findPreset(
						context.presets,
						firstActive?.preset
					) }
				/>
			) }

			{ ! networkAdmin && scimConnection && (
				<Card className="eo-sso__strip" padding="sm">
					<div className="eo-sso__strip-row">
						<div>
							<p className="eo-sso__strip-title">
								{ __(
									'Automatic account updates',
									'editorialorbit'
								) }
							</p>
							<p className="eo-sso__muted">
								{ sprintf(
									/* translators: %s: provider product, e.g. "Okta". */
									__(
										'%s adds, changes and turns off accounts here by itself.',
										'editorialorbit'
									),
									providerName(
										findPreset(
											context.presets,
											scimConnection.preset
										)
									).replace( /^./, ( c ) => c.toUpperCase() )
								) }
							</p>
						</div>
						<StatusPill
							variant="custom"
							size="sm"
							label={
								scimConnection.scim_enabled
									? __( 'On', 'editorialorbit' )
									: __( 'Off', 'editorialorbit' )
							}
							color={
								scimConnection.scim_enabled
									? '#1F7A4D'
									: '#6B7280'
							}
						/>
						<Button
							variant="secondary"
							onClick={ () =>
								navigate( {
									view: 'provisioning',
									connection: scimConnection.id,
								} )
							}
						>
							{ __( 'Open', 'editorialorbit' ) }
						</Button>
					</div>
				</Card>
			) }

			{ testing && (
				<Dialog
					open
					size="lg"
					onOpenChange={ ( open ) => {
						if ( ! open ) {
							setTesting( null );
							load();
						}
					} }
					title={ sprintf(
						/* translators: %s: provider name. */
						__( 'Test sign-in · %s', 'editorialorbit' ),
						testing.name
					) }
					description={ __(
						'Sign in as a test person in the new window. You stay signed in here as yourself.',
						'editorialorbit'
					) }
					cancelLabel={ __( 'Close', 'editorialorbit' ) }
				>
					<TestSignIn
						api={ api }
						connection={ testing }
						variant="primary"
					/>
				</Dialog>
			) }
		</div>
	);
}
