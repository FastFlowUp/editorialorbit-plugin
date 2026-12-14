/**
 * Settings › Admin › EditorialOrbit Cloud (SCR-CLD-06; EO-CLD-005…007, EO-CLD-009, EO-CLD-025).
 *
 * Not connected: what the cloud does, "Nothing is sent until you connect.", What's sent, and
 * the cloud code field (no request is made on load besides this site's own REST API).
 * Connected: organisation, plan, sites used, one switch per service with this period's usage,
 * managed updates, the last update's health check with Roll back, and Disconnect.
 *
 * Routes: `GET /cloud`, `POST /cloud/connect`, `PATCH /cloud/services`, `POST /cloud/disconnect`,
 * `POST /cloud/rollback` (rest-api.md §13c).
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	DescriptionList,
	Dialog,
	Fold,
	FormField,
	IconExternal,
	Input,
	SegmentedControl,
	SkeletonText,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { apiFromBoot, errorMessage } from '../common/api';
import {
	ACCOUNT_URL,
	HELP_URL,
	NOT_YET,
	PLANS_URL,
	PRIVACY_URL,
	SERVICES,
	TERMS_URL,
	cleanCode,
	formatDate,
	intakeUrl,
	isServing,
	looksLikeCode,
	noticeMessage,
	planLine,
	relayMode,
	sentRows,
	serviceHelp,
	serviceName,
	sitesUsedLine,
	updateSummary,
	updatesLine,
	usageLine,
} from './model';
import ReportsCard from './ReportsCard';
import BackupsCard from './BackupsCard';
import './cloud.scss';

/**
 * A link that opens editorialorbit.com in a new tab.
 *
 * @param {Object} props
 * @param {string} props.href     Address.
 * @param {*}      props.children Text.
 */
function OutLink( { href, children } ) {
	return (
		<a href={ href } target="_blank" rel="noopener noreferrer">
			{ children }
			<span className="screen-reader-text">
				{ __( '(opens in a new tab)', 'editorialorbit' ) }
			</span>
			<IconExternal
				size={ 14 }
				className="eo-icon-inline"
				aria-hidden="true"
			/>
		</a>
	);
}

/**
 * The "What's sent" fold, the same list as the readme's External services.
 */
function WhatsSent() {
	return (
		<Fold
			title={ __( 'What’s sent', 'editorialorbit' ) }
			variant="plain"
			className="eo-cloud__sent"
		>
			<ul className="eo-cloud__sent-list">
				{ sentRows().map( ( row ) => (
					<li key={ row.what }>
						<strong>{ row.when }:</strong> { row.what }
					</li>
				) ) }
			</ul>
			<p className="eo-cloud__muted">
				{ __(
					'Everything goes to api.editorialorbit.com over HTTPS, signed with this site’s security key.',
					'editorialorbit'
				) }{ ' ' }
				<OutLink href={ TERMS_URL }>
					{ __( 'Terms', 'editorialorbit' ) }
				</OutLink>{ ' ' }
				·{ ' ' }
				<OutLink href={ PRIVACY_URL }>
					{ __( 'Privacy', 'editorialorbit' ) }
				</OutLink>
			</p>
		</Fold>
	);
}

/**
 * Not connected.
 *
 * @param {Object}   props
 * @param {Object}   props.state     `GET /cloud`.
 * @param {Function} props.onConnect Connect with a code; resolves to an error message or ''.
 */
function ConnectCard( { state, onConnect } ) {
	const [ code, setCode ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const notice = noticeMessage( state.notice );

	const submit = async ( event ) => {
		event.preventDefault();
		const value = cleanCode( code );
		if ( ! looksLikeCode( value ) ) {
			setError(
				__(
					'Paste the cloud code from your account. It starts with eoc1.',
					'editorialorbit'
				)
			);
			return;
		}
		setBusy( true );
		setError( '' );
		const message = await onConnect( value );
		setBusy( false );
		if ( message ) {
			setError( message );
		}
	};

	return (
		<Card
			title={ __( 'Connect this site', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-cloud__card"
		>
			{ notice && (
				<Banner kind="warning" dismissible={ false }>
					{ notice }
				</Banner>
			) }
			<p className="eo-cloud__intro">
				{ __(
					'Everything in EditorialOrbit works without this. Cloud plans add services that run on our servers: managed AI, publishing relay, notifications, monitoring and managed updates, with reports, backups and single sign-on coming.',
					'editorialorbit'
				) }
			</p>
			<p className="eo-cloud__intro">
				<strong>
					{ __(
						'Nothing is sent until you connect.',
						'editorialorbit'
					) }
				</strong>
			</p>
			<WhatsSent />
			{ ! state.can_connect ? (
				<Banner kind="warning" dismissible={ false }>
					{ __(
						'Set unique WordPress salts or EORB_ENCRYPTION_KEY in wp-config.php first, so this site can keep its security key safe.',
						'editorialorbit'
					) }
				</Banner>
			) : (
				<form className="eo-cloud__connect" onSubmit={ submit }>
					<FormField
						label={ __( 'Cloud code', 'editorialorbit' ) }
						error={ error || undefined }
						help={
							<>
								{ __(
									'Get a code in your account: Sites › Add a site.',
									'editorialorbit'
								) }{ ' ' }
								<OutLink href={ ACCOUNT_URL }>
									{ __(
										'editorialorbit.com/account',
										'editorialorbit'
									) }
								</OutLink>
							</>
						}
					>
						<Input
							variant="mono"
							value={ code }
							onChange={ ( value ) => setCode( value ) }
							placeholder="eoc1.…"
							autoComplete="off"
							spellCheck={ false }
						/>
					</FormField>
					<Button type="submit" variant="primary" loading={ busy }>
						{ __( 'Connect this site', 'editorialorbit' ) }
					</Button>
				</form>
			) }
		</Card>
	);
}

/**
 * One service row with its switch.
 *
 * @param {Object}   props
 * @param {string}   props.service  Key.
 * @param {Object}   props.state    `GET /cloud`.
 * @param {boolean}  props.disabled No plan.
 * @param {boolean}  props.saving   This switch is saving.
 * @param {Function} props.onChange `( service, on ) => void`.
 */
function ServiceRow( { service, state, disabled, saving, onChange } ) {
	const notYet = NOT_YET.includes( service );
	const on = state.switches?.[ service ] !== false && ! notYet;
	const usage =
		disabled && ! notYet
			? __( 'Choose a plan in your account', 'editorialorbit' )
			: usageLine( service, state );

	return (
		<li className="eo-cloud__service" data-service={ service }>
			<Toggle
				variant="trailing"
				label={ serviceName( service ) }
				description={
					<>
						{ ! notYet && (
							<span className="eo-cloud__service-help">
								{ serviceHelp( service ) }
							</span>
						) }
						{ usage && (
							<span className="eo-cloud__service-usage">
								{ usage }
							</span>
						) }
					</>
				}
				checked={ on && ! disabled }
				disabled={ disabled || notYet }
				loading={ saving }
				onChange={ ( next ) => onChange( service, next ) }
			/>
		</li>
	);
}

/**
 * Connected.
 *
 * @param {Object}   props
 * @param {Object}   props.state        `GET /cloud`.
 * @param {Function} props.onSwitch     `( service, on ) => Promise`.
 * @param {string}   props.saving       Service saving now.
 * @param {Function} props.onDisconnect Opens the dialog.
 * @param {Function} props.onRollback   Opens the roll back dialog.
 * @param {Function} props.onRelayMode  `( mode ) => Promise`.
 */
function ConnectedCard( {
	state,
	onSwitch,
	onRelayMode,
	saving,
	onDisconnect,
	onRollback,
} ) {
	const serving = isServing( state );
	const update = updateSummary( state.update );
	const sites = sitesUsedLine( state );

	return (
		<Card
			title={ __( 'Your connection', 'editorialorbit' ) }
			headingLevel={ 2 }
			className="eo-cloud__card"
			actions={
				state.reachable === false ? (
					<Badge variant="result" tone="warn">
						{ __( 'Couldn’t reach', 'editorialorbit' ) }
					</Badge>
				) : (
					<Badge variant="result" tone="ok">
						{ __( 'Connected', 'editorialorbit' ) }
					</Badge>
				)
			}
		>
			{ state.reachable === false && (
				<Banner kind="warning" dismissible={ false }>
					{ __(
						'Couldn’t reach EditorialOrbit Cloud. Your site works as usual.',
						'editorialorbit'
					) }
				</Banner>
			) }
			{ ! serving && (
				<Banner
					kind="info"
					dismissible={ false }
					actions={
						<Button
							size="sm"
							variant="secondary"
							render={
								// eslint-disable-next-line jsx-a11y/anchor-has-content -- the Button gives the text.
								<a
									href={ PLANS_URL }
									target="_blank"
									rel="noopener noreferrer"
								/>
							}
						>
							{ __( 'Choose a plan', 'editorialorbit' ) }
						</Button>
					}
				>
					{ __(
						'This site is connected without a plan, so cloud services are off. Everything else works as usual.',
						'editorialorbit'
					) }
				</Banner>
			) }
			<DescriptionList
				className="eo-cloud__summary"
				items={ [
					{
						term: __( 'Organisation', 'editorialorbit' ),
						value: state.organization?.name || '',
					},
					{
						term: __( 'Plan', 'editorialorbit' ),
						value: serving
							? planLine( state.plan )
							: __( 'No plan', 'editorialorbit' ),
					},
					{
						term: __( 'Sites used', 'editorialorbit' ),
						value:
							state.site?.environment &&
							state.site.environment !== 'production'
								? sprintf(
										/* translators: %s: "3 of 5". */
										__(
											'%s (this site is not counted: it’s a staging or local site)',
											'editorialorbit'
										),
										sites
								  )
								: sites,
					},
					{
						term: __( 'Managed updates', 'editorialorbit' ),
						value: updatesLine( state.updates ),
						action: (
							<OutLink href={ ACCOUNT_URL }>
								{ __(
									'Change in your account',
									'editorialorbit'
								) }
							</OutLink>
						),
					},
				] }
			/>

			<h3 className="eo-cloud__subhead">
				{ __( 'Services', 'editorialorbit' ) }
			</h3>
			<ul className="eo-cloud__services">
				{ SERVICES.map( ( service ) => (
					<ServiceRow
						key={ service }
						service={ service }
						state={ state }
						disabled={ ! serving }
						saving={ saving === service }
						onChange={ onSwitch }
					/>
				) ) }
			</ul>
			{ serving && state.switches?.relay !== false && (
				<div className="eo-cloud__relay-mode">
					<h3 className="eo-cloud__subhead">
						{ __(
							'How this site receives publications',
							'editorialorbit'
						) }
					</h3>
					<SegmentedControl
						label={ __(
							'How this site receives publications',
							'editorialorbit'
						) }
						size="sm"
						value={ relayMode( state ) }
						disabled={ saving === 'relay_mode' }
						onChange={ onRelayMode }
						options={ [
							{
								value: 'push',
								label: __(
									'Delivered by the relay',
									'editorialorbit'
								),
							},
							{
								value: 'collect',
								label: __(
									'Collect from the relay',
									'editorialorbit'
								),
							},
						] }
					/>
					<p className="eo-cloud__muted">
						{ relayMode( state ) === 'collect'
							? __(
									'This site asks the relay every minute for publications from your main site. Use it when a firewall keeps the cloud from reaching this site.',
									'editorialorbit'
							  )
							: __(
									'The relay sends publications from your main site to this site, and tries again for 24 hours when it can’t be reached.',
									'editorialorbit'
							  ) }
					</p>
				</div>
			) }

			{ serving && state.switches?.intake === true && (
				<p className="eo-cloud__muted" data-eo-intake-status>
					{ __(
						'Tasks from other systems arrive as drafts (or In review), created by the administrator who turned this on, and go through your steps and Approval check like any other task.',
						'editorialorbit'
					) }{ ' ' }
					<OutLink href={ intakeUrl( state ) }>
						{ __(
							'Keys and request log in your account',
							'editorialorbit'
						) }
					</OutLink>
				</p>
			) }

			<p className="eo-cloud__muted">
				{ __(
					'A service switched off is never called: this site uses its own way instead (direct publishing, WordPress email, your own AI key). Reports, backups and single sign-on are coming soon.',
					'editorialorbit'
				) }
			</p>

			{ update && (
				<Banner
					kind={ update.failed ? 'error' : 'info' }
					dismissible={ false }
					actions={
						state.update?.can_rollback && update.failed ? (
							<Button
								size="sm"
								variant="secondary"
								onClick={ onRollback }
							>
								{ sprintf(
									/* translators: %s: version. */
									__( 'Roll back to %s', 'editorialorbit' ),
									state.update.previous
								) }
							</Button>
						) : null
					}
				>
					{ update.text }
				</Banner>
			) }

			<WhatsSent />

			<div className="eo-cloud__footer">
				<span className="eo-cloud__muted">
					{ state.synced_at &&
						sprintf(
							/* translators: %s: date. */
							__( 'Last updated %s', 'editorialorbit' ),
							formatDate( state.synced_at )
						) }{ ' ' }
					<OutLink href={ HELP_URL }>
						{ __( 'Help', 'editorialorbit' ) }
					</OutLink>
				</span>
				<Button variant="danger-secondary" onClick={ onDisconnect }>
					{ __( 'Disconnect', 'editorialorbit' ) }
				</Button>
			</div>
		</Card>
	);
}

/**
 * The section.
 */
export default function CloudSection() {
	const [ api ] = useState( () => apiFromBoot() );
	const toast = useToast();
	const [ state, setState ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ saving, setSaving ] = useState( '' );
	const [ leaving, setLeaving ] = useState( false );
	const [ rollingBack, setRollingBack ] = useState( false );

	const load = useCallback( async () => {
		setLoadError( '' );
		try {
			setState( await api( '/cloud' ) );
		} catch ( error ) {
			setLoadError( errorMessage( error ) );
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const connect = async ( code ) => {
		try {
			const next = await api( '/cloud/connect', {
				method: 'POST',
				data: { code },
			} );
			setState( next );
			toast.show( {
				message: __(
					'Connected to EditorialOrbit Cloud',
					'editorialorbit'
				),
			} );
			return '';
		} catch ( error ) {
			return errorMessage( error );
		}
	};

	const toggle = async ( service, on ) => {
		const before = state;
		setSaving( service );
		setState( {
			...state,
			switches: { ...state.switches, [ service ]: on },
		} );
		try {
			const next = await api( '/cloud/services', {
				method: 'PATCH',
				data: { services: { [ service ]: on } },
			} );
			setState( next );
			toast.show( { message: __( 'Saved', 'editorialorbit' ) } );
		} catch ( error ) {
			setState( before );
			toast.show( { message: errorMessage( error ), variant: 'error' } );
		} finally {
			setSaving( '' );
		}
	};

	const changeRelayMode = async ( mode ) => {
		setSaving( 'relay_mode' );
		try {
			const next = await api( '/cloud/services', {
				method: 'PATCH',
				data: { services: {}, relay_mode: mode },
			} );
			setState( next );
			toast.show( { message: __( 'Saved', 'editorialorbit' ) } );
		} catch ( error ) {
			toast.show( { message: errorMessage( error ), variant: 'error' } );
		} finally {
			setSaving( '' );
		}
	};

	const disconnect = async () => {
		try {
			const next = await api( '/cloud/disconnect', { method: 'POST' } );
			setState( next );
			setLeaving( false );
			toast.show( {
				message: __(
					'Disconnected. Nothing more is sent.',
					'editorialorbit'
				),
			} );
		} catch ( error ) {
			toast.show( { message: errorMessage( error ), variant: 'error' } );
		}
	};

	const rollback = async () => {
		try {
			await api( '/cloud/rollback', { method: 'POST' } );
			setRollingBack( false );
			toast.show( {
				message: __(
					'The previous version is installed.',
					'editorialorbit'
				),
			} );
			load();
		} catch ( error ) {
			toast.show( { message: errorMessage( error ), variant: 'error' } );
		}
	};

	if ( loadError ) {
		return (
			<Banner
				kind="error"
				dismissible={ false }
				actions={
					<Button variant="secondary" onClick={ load }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ loadError }
			</Banner>
		);
	}

	if ( ! state ) {
		return (
			<Card className="eo-cloud__card" aria-busy="true">
				<SkeletonText lines={ 4 } />
			</Card>
		);
	}

	return (
		<div className="eo-cloud">
			{ state.connected ? (
				<ConnectedCard
					state={ state }
					saving={ saving }
					onSwitch={ toggle }
					onRelayMode={ changeRelayMode }
					onDisconnect={ () => setLeaving( true ) }
					onRollback={ () => setRollingBack( true ) }
				/>
			) : (
				<ConnectCard state={ state } onConnect={ connect } />
			) }
			{ state.connected &&
				isServing( state ) &&
				state.switches?.reports !== false && (
					<ReportsCard api={ api } />
				) }
			{ state.connected &&
				isServing( state ) &&
				state.switches?.backups !== false && (
					<BackupsCard api={ api } />
				) }

			<Dialog
				open={ leaving }
				onOpenChange={ ( open ) => ! open && setLeaving( false ) }
				title={ sprintf(
					/* translators: %s: organisation name. */
					__( 'Disconnect this site from %s?', 'editorialorbit' ),
					state.organization?.name ||
						__( 'EditorialOrbit Cloud', 'editorialorbit' )
				) }
				description={ __(
					'Cloud services stop for this site and its security key is deleted. Everything else keeps working. You can connect again with a new cloud code.',
					'editorialorbit'
				) }
				size="sm"
				primaryAction={ {
					label: __( 'Disconnect this site', 'editorialorbit' ),
					tone: 'danger',
					onAction: disconnect,
				} }
			/>

			<Dialog
				open={ rollingBack }
				onOpenChange={ ( open ) => ! open && setRollingBack( false ) }
				title={ sprintf(
					/* translators: %s: version. */
					__( 'Roll back to %s?', 'editorialorbit' ),
					state.update?.previous || ''
				) }
				description={ __(
					'WordPress reinstalls the previous version from wordpress.org. Your content and settings stay.',
					'editorialorbit'
				) }
				size="sm"
				primaryAction={ {
					label: __( 'Roll back', 'editorialorbit' ),
					onAction: rollback,
				} }
			/>
		</div>
	);
}
