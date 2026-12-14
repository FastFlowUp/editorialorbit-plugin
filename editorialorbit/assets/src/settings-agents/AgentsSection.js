/**
 * Settings › Intelligence › Agents (SCR-AGT-01; EO-AGT-001, 002, 007, 008, 010, 011, 012):
 * what agents can do, connected agents, connection details and the switch that stops every
 * agent at once.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	Dialog,
	Fold,
	FormField,
	Input,
	SkeletonText,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { useSettings } from '../settings/context';
import { useSettingsForm } from '../settings/useSettingsForm';
import { errorMessage } from '../settings/api';
import {
	disconnectedMessage,
	listed,
	newlyConfirmed,
	resultLabel,
	rowOn,
	setRow,
	signInLabel,
	statusLine,
	when,
} from './agents-utils';
import './agents.scss';

const CONFIRMED = [ 'approve-task', 'publish-task' ];

/**
 * A whole number from a text field ('' while typing).
 *
 * @param {string} text Text.
 * @return {number|string} Number or ''.
 */
const toInt = ( text ) => ( /^\d+$/.test( text ) ? Number( text ) : text );

/**
 * Copy text and say so.
 *
 * @param {string}   text  Text.
 * @param {Function} toast Toast.
 */
async function copy( text, toast ) {
	try {
		await window.navigator.clipboard.writeText( text );
		toast.show( {
			variant: 'success',
			message: __( 'Copied', 'editorialorbit' ),
		} );
	} catch ( error ) {
		toast.show( {
			variant: 'error',
			message: __(
				"Couldn't copy. Select the text and copy it.",
				'editorialorbit'
			),
		} );
	}
}

/**
 * The section.
 */
export default function AgentsSection() {
	const { api } = useSettings();
	const toast = useToast();
	const [ state, setState ] = useState( null );
	const [ stateError, setStateError ] = useState( '' );
	const [ agents, setAgents ] = useState( null );
	const [ confirming, setConfirming ] = useState( null );
	const confirmResolve = useRef( null );
	const [ turningOff, setTurningOff ] = useState( false );
	const [ disconnecting, setDisconnecting ] = useState( null );
	const [ calls, setCalls ] = useState( null );
	const [ naming, setNaming ] = useState( false );
	const [ agentName, setAgentName ] = useState( '' );
	const [ created, setCreated ] = useState( null );

	const form = useSettingsForm( 'agents', {
		savedMessage: __( 'Saved.', 'editorialorbit' ),
		beforeSave: ( values ) => {
			const turnedOn = newlyConfirmed(
				form.saved.abilities,
				values.abilities,
				CONFIRMED
			);
			if ( ! turnedOn.length ) {
				return {};
			}
			return new Promise( ( resolve ) => {
				confirmResolve.current = resolve;
				setConfirming( turnedOn );
			} );
		},
	} );
	const { values, errors, setValue } = form;

	const loadState = useCallback( () => {
		api( '/agents/abilities' )
			.then( ( result ) => {
				setState( result );
				setStateError( '' );
			} )
			.catch( ( failed ) => setStateError( errorMessage( failed ) ) );
	}, [ api ] );
	const loadAgents = useCallback( () => {
		api( '/agents' )
			.then( ( result ) => setAgents( listed( result ) ) )
			.catch( () => setAgents( [] ) );
	}, [ api ] );
	useEffect( loadState, [ loadState ] );
	useEffect( loadAgents, [ loadAgents ] );

	const answerConfirm = ( ok ) => {
		const resolve = confirmResolve.current;
		confirmResolve.current = null;
		setConfirming( null );
		resolve?.( ok ? { confirm: true } : false );
	};

	const switchAccess = async ( on ) => {
		try {
			await api( '/settings/agents', {
				method: 'PUT',
				data: { values: { enabled: on } },
			} );
			setTurningOff( false );
			form.reload();
			loadState();
			toast.show( {
				variant: on ? 'success' : 'info',
				message: on
					? __( 'Agent access is on again.', 'editorialorbit' )
					: __( 'Agent access is off.', 'editorialorbit' ),
			} );
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	const disconnect = async ( agent ) => {
		try {
			await api( `/agents/${ agent.id }`, { method: 'DELETE' } );
			setDisconnecting( null );
			loadAgents();
			toast.show( {
				variant: 'success',
				message: disconnectedMessage( agent ),
			} );
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	const openCalls = async ( agent ) => {
		setCalls( { agent, rows: null } );
		try {
			const rows = await api( `/agents/${ agent.id }/calls` );
			setCalls( { agent, rows } );
		} catch ( failed ) {
			setCalls( { agent, rows: [], error: errorMessage( failed ) } );
		}
	};

	const createPassword = async () => {
		try {
			const result = await api( '/agents/app-password', {
				method: 'POST',
				data: { name: agentName.trim() },
			} );
			setNaming( false );
			setAgentName( '' );
			setCreated( result );
			loadAgents();
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	if ( form.status === 'loading' || ( ! state && ! stateError ) ) {
		return <SkeletonText lines={ 8 } />;
	}
	if ( form.status === 'error' || stateError ) {
		return (
			<Banner
				kind="error"
				actions={
					<Button
						variant="secondary"
						onClick={ () => {
							form.reload();
							loadState();
						} }
					>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ form.loadError || stateError }
			</Banner>
		);
	}

	const off = state.off_by_constant || values.enabled === false;
	const abilities = values.abilities || {};
	const auth = values.auth || {};
	const limits = values.limits || {};
	const setAuth = ( key, on ) => setValue( 'auth', { ...auth, [ key ]: on } );
	const setLimit = ( key, text ) =>
		setValue( 'limits', { ...limits, [ key ]: toInt( text ) } );

	const columns = [
		{
			id: 'agent',
			header: __( 'Agent', 'editorialorbit' ),
			minWidth: 200,
			cell: ( { row } ) => (
				<div className="eo-agents__agent">
					<button
						type="button"
						className="eo-agents__link"
						onClick={ () => openCalls( row.original ) }
					>
						{ row.original.name }
					</button>
					<span className="eo-agents__muted">
						{ signInLabel( row.original.auth_type ) }
					</span>
					{ statusLine( row.original.status ) && (
						<Badge size="sm" tone="off">
							{ statusLine( row.original.status ) }
						</Badge>
					) }
					{ row.original.abilities && (
						<span className="eo-agents__muted">
							{ sprintf(
								/* translators: %d: number of abilities. */
								__(
									'Limited to %d abilities',
									'editorialorbit'
								),
								row.original.abilities.length
							) }
						</span>
					) }
				</div>
			),
		},
		{
			id: 'person',
			header: __( 'Works for', 'editorialorbit' ),
			minWidth: 140,
			cell: ( { row } ) => row.original.user?.name,
		},
		{
			id: 'connected',
			header: __( 'Connected', 'editorialorbit' ),
			minWidth: 150,
			cell: ( { row } ) => when( row.original.created_at ),
		},
		{
			id: 'used',
			header: __( 'Last used', 'editorialorbit' ),
			minWidth: 150,
			cell: ( { row } ) => when( row.original.last_used_at ),
		},
		{
			id: 'calls',
			header: __( 'Calls, 7 days', 'editorialorbit' ),
			minWidth: 110,
			cell: ( { row } ) => row.original.calls_7d,
		},
		{
			id: 'actions',
			header: (
				<span className="screen-reader-text">
					{ __( 'Actions', 'editorialorbit' ) }
				</span>
			),
			minWidth: 120,
			cell: ( { row } ) => (
				<Button
					variant="secondary"
					size="sm"
					onClick={ () => setDisconnecting( row.original ) }
				>
					{ __( 'Disconnect', 'editorialorbit' ) }
				</Button>
			),
		},
	];

	return (
		<div className="eo-agents">
			<p className="eo-agents__lead">
				{ __(
					'Agents work as the person who connects them. They can never do more than that person can.',
					'editorialorbit'
				) }
			</p>

			{ ! state.secure && (
				<Banner kind="warning">
					{ __(
						'Agents need a secure (https) address to connect.',
						'editorialorbit'
					) }
				</Banner>
			) }

			{ off && (
				<Banner
					kind="error"
					title={ __( 'Agent access is off', 'editorialorbit' ) }
					actions={
						state.off_by_constant ? null : (
							<Button
								variant="secondary"
								onClick={ () => switchAccess( true ) }
							>
								{ __( 'Turn it back on', 'editorialorbit' ) }
							</Button>
						)
					}
				>
					{ state.off_by_constant
						? __( 'Turned off in wp-config.php', 'editorialorbit' )
						: sprintf(
								/* translators: %d: number of connections. */
								__(
									'Every agent is refused. %d connections are kept.',
									'editorialorbit'
								),
								state.connections
						  ) }
				</Banner>
			) }

			<Card
				as="section"
				title={ __( 'What agents can do', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<div className="eo-agents__rows">
					{ state.rows.map( ( row ) => (
						<Toggle
							key={ row.key }
							checked={ rowOn( abilities, row.abilities ) }
							onChange={ ( on ) =>
								setValue(
									'abilities',
									setRow( abilities, row.abilities, on )
								)
							}
							label={ row.label }
							description={ row.sentence }
						/>
					) ) }
				</div>
				{ errors.abilities && (
					<p className="eo-agents__error">{ errors.abilities }</p>
				) }
			</Card>

			<Card
				as="section"
				title={ __( 'Connected agents', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				{ agents === null ? (
					<SkeletonText lines={ 3 } />
				) : (
					<DataTable
						caption={ __( 'Connected agents', 'editorialorbit' ) }
						columns={ columns }
						data={ agents }
						getRowId={ ( row ) => String( row.id ) }
						virtualize={ false }
						empty={
							<p className="eo-agents__muted">
								{ __(
									'No agents yet. Copy the connection details into Claude, ChatGPT or another MCP app to connect one.',
									'editorialorbit'
								) }
							</p>
						}
					/>
				) }
			</Card>

			<Card
				as="section"
				title={ __( 'Connection details', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<div className="eo-agents__address">
					<FormField
						label={ __(
							'Address for your agent',
							'editorialorbit'
						) }
					>
						<Input value={ state.mcp_url } readOnly />
					</FormField>
					<Button
						variant="secondary"
						onClick={ () => copy( state.mcp_url, toast ) }
					>
						{ __( 'Copy', 'editorialorbit' ) }
					</Button>
				</div>
				<ul className="eo-agents__help">
					<li>
						<strong>{ __( 'Claude', 'editorialorbit' ) }</strong>{ ' ' }
						{ __(
							'Settings › Connectors › Add custom connector, paste the address, then sign in with WordPress.',
							'editorialorbit'
						) }
					</li>
					<li>
						<strong>{ __( 'ChatGPT', 'editorialorbit' ) }</strong>{ ' ' }
						{ __(
							'Settings › Connectors › Create, paste the address and choose OAuth.',
							'editorialorbit'
						) }
					</li>
					<li>
						<strong>
							{ __( 'Other MCP app', 'editorialorbit' ) }
						</strong>{ ' ' }
						{ __(
							'Add a remote MCP server (Streamable HTTP) with this address. Apps without sign-in can use an app password as Basic authentication.',
							'editorialorbit'
						) }
					</li>
				</ul>

				<h3 className="eo-agents__subhead">
					{ __( 'How agents sign in', 'editorialorbit' ) }
				</h3>
				<Toggle
					checked={ auth.oauth !== false }
					onChange={ ( on ) => setAuth( 'oauth', on ) }
					label={ __(
						'Sign in with WordPress (OAuth)',
						'editorialorbit'
					) }
					description={ __(
						'The agent opens a page here where you allow it.',
						'editorialorbit'
					) }
				/>
				<Toggle
					checked={ auth.app_passwords !== false }
					onChange={ ( on ) => setAuth( 'app_passwords', on ) }
					label={ __( 'App passwords', 'editorialorbit' ) }
					description={ __(
						'For apps that can send a password with each call.',
						'editorialorbit'
					) }
				/>
				<div className="eo-agents__inline">
					<Button
						variant="secondary"
						onClick={ () => setNaming( true ) }
						disabled={
							auth.app_passwords === false ||
							! state.app_passwords_available ||
							! state.secure
						}
					>
						{ __(
							'Connect with an app password',
							'editorialorbit'
						) }
					</Button>
				</div>

				<p className="eo-agents__muted">
					{ state.wp_abilities_api
						? __(
								'WordPress abilities: shared with WordPress 7.0',
								'editorialorbit'
						  )
						: __(
								'WordPress abilities: needs WordPress 7.0 or later',
								'editorialorbit'
						  ) }
				</p>

				<Fold
					title={ __( 'Limits', 'editorialorbit' ) }
					variant="plain"
				>
					<div className="eo-agents__limits">
						<FormField
							label={ __(
								'Calls per minute, each agent',
								'editorialorbit'
							) }
							error={ errors.limits }
							help={ __( '10 to 600', 'editorialorbit' ) }
						>
							<Input
								inputMode="numeric"
								value={ String( limits.calls_per_min ?? 60 ) }
								onChange={ ( text ) =>
									setLimit( 'calls_per_min', text )
								}
							/>
						</FormField>
						<FormField
							label={ __(
								'Changes per hour, each agent',
								'editorialorbit'
							) }
							help={ __( '10 to 1,000', 'editorialorbit' ) }
						>
							<Input
								inputMode="numeric"
								value={ String(
									limits.writes_per_hour ?? 100
								) }
								onChange={ ( text ) =>
									setLimit( 'writes_per_hour', text )
								}
							/>
						</FormField>
						<FormField
							label={ __(
								'Calls per minute, the whole site',
								'editorialorbit'
							) }
							help={ __( '50 to 3,000', 'editorialorbit' ) }
						>
							<Input
								inputMode="numeric"
								value={ String(
									limits.site_calls_per_min ?? 300
								) }
								onChange={ ( text ) =>
									setLimit( 'site_calls_per_min', text )
								}
							/>
						</FormField>
					</div>
				</Fold>
			</Card>

			{ ! off && (
				<Card
					as="section"
					title={ __( 'Turn off agent access', 'editorialorbit' ) }
					headingLevel={ 2 }
				>
					<p className="eo-agents__muted">
						{ __(
							'Stops every agent from the next call. Connections are kept, so turning it back on needs no reconnecting.',
							'editorialorbit'
						) }
					</p>
					<Button
						variant="danger-secondary"
						onClick={ () => setTurningOff( true ) }
					>
						{ __( 'Turn off agent access', 'editorialorbit' ) }
					</Button>
				</Card>
			) }

			{ confirming && (
				<Dialog
					open
					onOpenChange={ ( open ) =>
						! open && answerConfirm( false )
					}
					title={
						confirming.includes( 'approve-task' )
							? __( 'Let agents approve?', 'editorialorbit' )
							: __(
									'Let agents schedule and publish?',
									'editorialorbit'
							  )
					}
					description={ __(
						'Agents will be able to approve (or publish) for people who can. The approval check still applies and every action is logged.',
						'editorialorbit'
					) }
					size="sm"
					primaryAction={ {
						label: __( 'Save changes', 'editorialorbit' ),
						onAction: () => answerConfirm( true ),
					} }
				/>
			) }

			{ turningOff && (
				<Dialog
					open
					onOpenChange={ ( open ) =>
						! open && setTurningOff( false )
					}
					title={ __( 'Turn off agent access?', 'editorialorbit' ) }
					description={ __(
						'Every agent is refused from the next call. Connections are kept, and administrators are emailed.',
						'editorialorbit'
					) }
					size="sm"
					primaryAction={ {
						label: __( 'Turn off agent access', 'editorialorbit' ),
						tone: 'danger',
						onAction: () => switchAccess( false ),
					} }
				/>
			) }

			{ disconnecting && (
				<Dialog
					open
					onOpenChange={ ( open ) =>
						! open && setDisconnecting( null )
					}
					title={ sprintf(
						/* translators: %s: agent name. */
						__( 'Disconnect %s?', 'editorialorbit' ),
						disconnecting.name
					) }
					description={ __(
						'It stops working at once. The person can connect it again from their AI app.',
						'editorialorbit'
					) }
					size="sm"
					primaryAction={ {
						label: __( 'Disconnect', 'editorialorbit' ),
						tone: 'danger',
						onAction: () => disconnect( disconnecting ),
					} }
				/>
			) }

			{ naming && (
				<Dialog
					open
					onOpenChange={ ( open ) => ! open && setNaming( false ) }
					title={ __(
						'Connect with an app password',
						'editorialorbit'
					) }
					description={ __(
						'We make a WordPress app password for you, named after the agent. It works only for the agent address.',
						'editorialorbit'
					) }
					size="sm"
					primaryAction={ {
						label: __( 'Make the password', 'editorialorbit' ),
						disabledReason: agentName.trim()
							? undefined
							: __( 'Name the agent first.', 'editorialorbit' ),
						onAction: createPassword,
					} }
				>
					<FormField label={ __( 'Agent name', 'editorialorbit' ) }>
						<Input
							value={ agentName }
							maxLength={ 60 }
							onChange={ setAgentName }
							placeholder={ __( 'Claude', 'editorialorbit' ) }
						/>
					</FormField>
				</Dialog>
			) }

			{ created && (
				<Dialog
					open
					onOpenChange={ ( open ) => ! open && setCreated( null ) }
					title={ __( 'Your app password', 'editorialorbit' ) }
					description={ __(
						"Copy it now: it isn't shown again.",
						'editorialorbit'
					) }
					size="sm"
					primaryAction={ {
						label: __( 'Done', 'editorialorbit' ),
						onAction: () => setCreated( null ),
					} }
				>
					<FormField label={ __( 'Username', 'editorialorbit' ) }>
						<Input value={ created.user_login } readOnly />
					</FormField>
					<div className="eo-agents__address">
						<FormField label={ __( 'Password', 'editorialorbit' ) }>
							<Input value={ created.password } readOnly />
						</FormField>
						<Button
							variant="secondary"
							onClick={ () => copy( created.password, toast ) }
						>
							{ __( 'Copy', 'editorialorbit' ) }
						</Button>
					</div>
				</Dialog>
			) }

			{ calls && (
				<Dialog
					open
					onOpenChange={ ( open ) => ! open && setCalls( null ) }
					title={ sprintf(
						/* translators: %s: agent name. */
						__( 'Last calls of %s', 'editorialorbit' ),
						calls.agent.name
					) }
					size="md"
				>
					{ calls.rows === null && <SkeletonText lines={ 4 } /> }
					{ calls.error && (
						<Banner kind="error">{ calls.error }</Banner>
					) }
					{ calls.rows &&
						calls.rows.length === 0 &&
						! calls.error && (
							<p className="eo-agents__muted">
								{ __( 'No calls yet.', 'editorialorbit' ) }
							</p>
						) }
					{ calls.rows && calls.rows.length > 0 && (
						<ul className="eo-agents__calls">
							{ calls.rows.map( ( call, index ) => (
								<li key={ index }>
									<span>{ when( call.at ) }</span>
									<span>{ call.ability }</span>
									<span>{ resultLabel( call.result ) }</span>
									<span>{ call.task?.ref || '' }</span>
								</li>
							) ) }
						</ul>
					) }
				</Dialog>
			) }
		</div>
	);
}
