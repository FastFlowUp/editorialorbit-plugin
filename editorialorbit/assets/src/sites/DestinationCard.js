/**
 * This site as a destination of another main site (M2-T46, EO-HUB-001, EO-SET-013): paste a
 * connection code (or follow the main site's connect link and confirm), choose who posts are
 * created as, and later change that, share author emails, disconnect, or paste a code from
 * another main site, which opens "Switch main site?" (EO-HUB-020). Shown only when
 * this site's copy of the connector answers `GET /pairing`.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	DescriptionList,
	Dialog,
	FormField,
	Select,
	Textarea,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { pairingError, viewUrl } from './model';
import { SwitchPanel } from './SwitchPanel';
import { formatSiteTime } from '../publishing-tab/model';

/**
 * The code from the connect link (`&eorb_pair=`), if any.
 *
 * @param {string} search `location.search`.
 * @return {string} Code.
 */
export function codeFromLink( search ) {
	return new URLSearchParams( search || '' ).get( 'eorb_pair' ) || '';
}

/**
 * @param {Object}   props
 * @param {Function} props.api REST client.
 */
export function DestinationCard( { api } ) {
	const toast = useToast();
	const [ state, setState ] = useState( undefined );
	const [ code, setCode ] = useState( () =>
		codeFromLink( window.location.search )
	);
	const [ actsAs, setActsAs ] = useState( '' );
	const [ inspected, setInspected ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ leaving, setLeaving ] = useState( false );

	const load = useCallback( async () => {
		try {
			const next = await api( '/pairing' );
			setState( next );
			if ( ! actsAs && next?.users?.length ) {
				setActsAs(
					String(
						next.master?.acts_as_user?.id || next.users[ 0 ].id
					)
				);
			}
		} catch {
			setState( null ); // The connector didn't boot here (or no access): no card.
		}
	}, [ api, actsAs ] );

	useEffect( () => {
		load();
		// Once.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// The connect link: say who the code is from before anything pairs.
	useEffect( () => {
		const linked = codeFromLink( window.location.search );
		// On a paired site a link from another main site leads to "Switch main site?".
		if ( ! linked || ! state ) {
			return;
		}
		api( '/pairing/inspect', { query: { code: linked } } )
			.then( setInspected )
			.catch( ( failed ) => setError( pairingError( failed ) ) );
	}, [ api, state ] );

	const pair = async () => {
		setBusy( true );
		setError( '' );
		try {
			const result = await api( '/pairing', {
				method: 'POST',
				data: { code: code.trim(), acts_as_user_id: Number( actsAs ) },
			} );
			if ( result?.switch_pending ) {
				setCode( '' );
				setInspected( null );
				await load();
				setBusy( false );
				return;
			}
			toast.show( {
				variant: 'success',
				message: sprintf(
					/* translators: %s: main site name. */
					__( 'Connected to %s', 'editorialorbit' ),
					result?.master?.name || ''
				),
			} );
			setCode( '' );
			setInspected( null );
			await load();
			if ( result?.switch_pending ) {
				return; // The switch view asks the administrator (SCR-HUB-08).
			}
		} catch ( failed ) {
			setError( pairingError( failed, inspected?.master_name ) );
		}
		setBusy( false );
	};

	const update = async ( data ) => {
		try {
			setState( await api( '/pairing', { method: 'PATCH', data } ) );
			toast.show( { message: __( 'Saved', 'editorialorbit' ) } );
		} catch ( failed ) {
			toast.show( { variant: 'error', message: pairingError( failed ) } );
		}
	};

	// "Switch main site?" has its own address, `&view=switch` (SCR-HUB-08), while it waits.
	useEffect( () => {
		if ( ! state ) {
			return;
		}
		const params = new URLSearchParams( window.location.search );
		const onSwitch = params.get( 'view' ) === 'switch';
		if ( Boolean( state.switch_pending ) !== onSwitch ) {
			window.history.replaceState(
				window.history.state,
				'',
				viewUrl(
					window.location.href,
					state.switch_pending ? 'switch' : 'sites'
				)
			);
		}
	}, [ state ] );

	if ( ! state ) {
		return null;
	}

	const users = ( state.users || [] ).map( ( user ) => ( {
		value: String( user.id ),
		label: user.name,
	} ) );

	return (
		<Card
			as="section"
			className="eo-sites__destination"
			title={ __(
				'Publish here from another main site',
				'editorialorbit'
			) }
		>
			{ state.switch_pending && (
				<SwitchPanel api={ api } onChange={ load } />
			) }
			{ state.paired ? (
				<>
					<DescriptionList
						variant="compact"
						items={ [
							{
								term: __( 'Main site', 'editorialorbit' ),
								value: `${ state.master?.name || '' } · ${
									state.master?.url || ''
								}`,
							},
							{
								term: __( 'Connected', 'editorialorbit' ),
								value: state.master?.paired_at
									? formatSiteTime( state.master.paired_at )
									: '—',
							},
						] }
					/>
					{ state.outdated && (
						<Banner kind="warning">
							{ __(
								'Update EditorialOrbit to stay connected.',
								'editorialorbit'
							) }
						</Banner>
					) }
					<FormField
						label={ __(
							'Posts from the main site are created as',
							'editorialorbit'
						) }
					>
						<Select
							value={ String(
								state.master?.acts_as_user?.id || ''
							) }
							options={ users }
							onChange={ ( value ) =>
								update( { acts_as_user_id: Number( value ) } )
							}
						/>
					</FormField>
					<Toggle
						label={ __(
							'Share author email addresses',
							'editorialorbit'
						) }
						description={ __(
							'Lets the main site match its people to authors here by email.',
							'editorialorbit'
						) }
						checked={ Boolean( state.share_author_emails ) }
						onChange={ ( checked ) =>
							update( { share_author_emails: checked } )
						}
					/>
					<div className="eo-sites__destination-actions">
						<Button
							variant="danger-secondary"
							onClick={ () => setLeaving( true ) }
						>
							{ __( 'Disconnect', 'editorialorbit' ) }
						</Button>
					</div>
					{ ! state.switch_pending && (
						<div className="eo-sites__destination-other">
							<h3 className="eo-sites__destination-heading">
								{ __(
									'Use a different main site',
									'editorialorbit'
								) }
							</h3>
							<p className="eo-sites__intro">
								{ __(
									'Paste a connection code from another main site. Nothing changes until you choose on the next screen.',
									'editorialorbit'
								) }
							</p>
							{ inspected && (
								<Banner kind="info">
									{ sprintf(
										/* translators: 1: main site name, 2: its address. */
										__(
											'Connect to %1$s (%2$s)?',
											'editorialorbit'
										),
										inspected.master_name,
										inspected.master_url
									) }
								</Banner>
							) }
							{ error && <Banner kind="error">{ error }</Banner> }
							<FormField
								label={ __(
									'Connection code',
									'editorialorbit'
								) }
							>
								<Textarea
									value={ code }
									onChange={ setCode }
									rows={ 3 }
								/>
							</FormField>
							<div className="eo-sites__destination-actions">
								<Button
									variant="secondary"
									loading={ busy }
									disabled={ ! code.trim() || ! actsAs }
									onClick={ pair }
								>
									{ inspected
										? __(
												'Confirm and connect',
												'editorialorbit'
										  )
										: __(
												'Connect to the main site',
												'editorialorbit'
										  ) }
								</Button>
							</div>
						</div>
					) }
				</>
			) : (
				<>
					<p className="eo-sites__intro">
						{ __(
							'Paste the connection code from the main site’s Sites & feeds. Posts it sends land here, with their search details.',
							'editorialorbit'
						) }
					</p>
					{ inspected && (
						<Banner kind="info">
							{ sprintf(
								/* translators: 1: main site name, 2: its address. */
								__(
									'Connect to %1$s (%2$s)?',
									'editorialorbit'
								),
								inspected.master_name,
								inspected.master_url
							) }
						</Banner>
					) }
					{ error && <Banner kind="error">{ error }</Banner> }
					<FormField
						label={ __( 'Connection code', 'editorialorbit' ) }
					>
						<Textarea
							value={ code }
							onChange={ setCode }
							rows={ 3 }
						/>
					</FormField>
					<FormField
						label={ __(
							'Posts from the main site are created as',
							'editorialorbit'
						) }
					>
						<Select
							value={ actsAs }
							options={ users }
							onChange={ setActsAs }
						/>
					</FormField>
					<div className="eo-sites__destination-actions">
						<Button
							variant="secondary"
							loading={ busy }
							disabled={ ! code.trim() || ! actsAs }
							onClick={ pair }
						>
							{ inspected
								? __( 'Confirm and connect', 'editorialorbit' )
								: __(
										'Connect to the main site',
										'editorialorbit'
								  ) }
						</Button>
					</div>
				</>
			) }
			<Dialog
				open={ leaving }
				onOpenChange={ setLeaving }
				title={ __(
					'Disconnect from the main site?',
					'editorialorbit'
				) }
				description={ __(
					'It can no longer publish here. Posts it sent stay on this site.',
					'editorialorbit'
				) }
				size="sm"
				primaryAction={ {
					label: __( 'Disconnect', 'editorialorbit' ),
					tone: 'danger',
					onAction: async () => {
						try {
							await api( '/pairing', { method: 'DELETE' } );
							setLeaving( false );
							toast.show( {
								message: __( 'Disconnected', 'editorialorbit' ),
							} );
							load();
						} catch ( failed ) {
							toast.show( {
								variant: 'error',
								message: pairingError( failed ),
							} );
						}
					},
				} }
			/>
		</Card>
	);
}
