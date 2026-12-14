/**
 * Settings › Analytics connection (SCR-SET-07, EO-SET-011, EO-ANA-002…007, 010, 024): where the
 * numbers come from, the Google connection, properties, updates, losing traffic, and the
 * update log under Advanced.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	Dialog,
	FileDrop,
	Fold,
	FormField,
	Input,
	RadioGroup,
	Select,
	SkeletonText,
	Textarea,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { useSettings } from '../settings/context';
import { useSettingsForm } from '../settings/useSettingsForm';
import { errorMessage } from '../settings/api';
import './analytics-settings.scss';

const FREQUENCIES = [ 1, 2, 4, 8, 24 ];

/**
 * A whole number from a text field ('' while typing).
 *
 * @param {string} text Text.
 * @return {number|string} Number or ''.
 */
const toInt = ( text ) => ( /^\d+$/.test( text ) ? Number( text ) : text );

/**
 * When something happened, for people.
 *
 * @param {string|null} iso ISO date.
 * @return {string} Text.
 */
const when = ( iso ) =>
	iso
		? new Intl.DateTimeFormat( undefined, {
				dateStyle: 'medium',
				timeStyle: 'short',
		  } ).format( new Date( iso ) )
		: __( 'never', 'editorialorbit' );

/**
 * The section.
 */
export default function AnalyticsSection() {
	const { api } = useSettings();
	const toast = useToast();
	const form = useSettingsForm( 'analytics', {
		savedMessage: __( 'Settings saved', 'editorialorbit' ),
	} );
	const { values, errors, setValue } = form;
	const [ status, setStatus ] = useState( null );
	const [ statusError, setStatusError ] = useState( '' );
	const [ properties, setProperties ] = useState( null );
	const [ propertiesError, setPropertiesError ] = useState( '' );
	const [ method, setMethod ] = useState( 'oauth' );
	const [ keyJson, setKeyJson ] = useState( '' );
	const [ disconnecting, setDisconnecting ] = useState( false );
	const [ syncing, setSyncing ] = useState( false );
	const [ goals, setGoals ] = useState( [] );

	const loadStatus = useCallback( () => {
		api( '/analytics/status' )
			.then( ( result ) => {
				setStatus( result );
				setStatusError( '' );
				setMethod(
					result.auth_type === 'service_account'
						? 'service_account'
						: 'oauth'
				);
			} )
			.catch( ( failed ) => setStatusError( errorMessage( failed ) ) );
	}, [ api ] );
	useEffect( loadStatus, [ loadStatus ] );
	// A save changes what the status says (the OAuth client turns Sign in with Google on, a
	// property makes Update now possible), so read it again (R665).
	useEffect( () => {
		if ( form.status === 'ready' ) {
			loadStatus();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- after each save only.
	}, [ form.saved ] );

	useEffect( () => {
		if ( ! status?.connected || status.provider === 'cloud' ) {
			return;
		}
		api( '/analytics/properties' )
			.then( setProperties )
			.catch( ( failed ) =>
				setPropertiesError( errorMessage( failed ) )
			);
	}, [ api, status?.connected, status?.provider ] );

	// Goals Google reported in the last 90 days, to name or hide (EO-ANA-014).
	useEffect( () => {
		if ( ! status?.configured ) {
			return;
		}
		api( '/reports/conversions', {
			query: { range: 'last_90_days', compare: 'none' },
		} )
			.then( ( result ) => setGoals( result.found || [] ) )
			.catch( () => setGoals( [] ) );
	}, [ api, status?.configured ] );

	// "Connected to Google" after the OAuth return.
	useEffect( () => {
		const params = new URLSearchParams( window.location.search );
		if ( params.get( 'google' ) === 'connected' ) {
			toast.show( {
				variant: 'success',
				message: __( 'Connected to Google', 'editorialorbit' ),
			} );
		} else if ( params.get( 'google_error' ) ) {
			toast.show( {
				variant: 'error',
				message: params.get( 'google_error' ),
			} );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once, on load.
	}, [] );

	const signIn = async () => {
		try {
			const { auth_url: url } = await api( '/analytics/oauth/start', {
				method: 'POST',
			} );
			window.location.assign( url );
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	const uploadKey = async ( json ) => {
		try {
			await api( '/analytics/service-account', {
				method: 'POST',
				data: { json },
			} );
			setKeyJson( '' );
			toast.show( {
				variant: 'success',
				message: __( 'Connected to Google', 'editorialorbit' ),
			} );
			loadStatus();
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	const syncNow = async () => {
		setSyncing( true );
		try {
			const result = await api( '/analytics/sync', { method: 'POST' } );
			toast.show( {
				message: result.queued
					? __( 'Update queued', 'editorialorbit' )
					: __( 'An update is already running', 'editorialorbit' ),
			} );
			loadStatus();
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
		setSyncing( false );
	};

	const checkNow = async () => {
		try {
			await api( '/analytics/decay/scan', { method: 'POST' } );
			toast.show( {
				message: __(
					'Checking now. This takes a few minutes.',
					'editorialorbit'
				),
			} );
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	if ( form.status === 'error' || statusError ) {
		return (
			<Banner
				kind="error"
				actions={
					<Button
						variant="secondary"
						onClick={ () => {
							form.reload();
							loadStatus();
						} }
					>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ form.loadError || statusError }
			</Banner>
		);
	}
	if ( form.status === 'loading' || ! status ) {
		return (
			<Card>
				<SkeletonText
					lines={ 6 }
					label={ __( 'Loading settings', 'editorialorbit' ) }
				/>
			</Card>
		);
	}

	const decay = { ...( values.decay || {} ) };
	const setDecay = ( key, value ) =>
		setValue( 'decay', { ...decay, [ key ]: value } );
	const cloud = values.provider === 'cloud';
	// A queued "Update now" counts as running until it starts (TC-ANA-004c).
	const busy = !! ( status.running || status.queued );
	const lastGa4 = status.last?.ga4;
	const lastGsc = status.last?.gsc;

	return (
		<div className="eo-analytics-settings">
			{ status.needs_reconnect && (
				<Banner
					kind="error"
					title={ __( 'Reconnect Google', 'editorialorbit' ) }
				>
					{ __(
						'Google stopped accepting the connection, so reports stopped updating. Connect again below; the numbers you have stay.',
						'editorialorbit'
					) }
				</Banner>
			) }

			<Card
				as="section"
				title={ __( 'Where the numbers come from', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<RadioGroup
					label={ __( 'Source', 'editorialorbit' ) }
					value={ values.provider || 'google' }
					onChange={ ( value ) => setValue( 'provider', value ) }
					variant="card"
					options={ [
						{
							value: 'google',
							label: __(
								'Your Google account',
								'editorialorbit'
							),
							description: __(
								'This site reads Google Analytics and Search Console with your own connection. Free; nothing passes through editorialorbit.com.',
								'editorialorbit'
							),
						},
						{
							value: 'cloud',
							label: __(
								'EditorialOrbit Cloud',
								'editorialorbit'
							),
							description: __(
								'Our Reports service pulls, stores and rolls up your Google data for you. Needs this site connected to editorialorbit.com and a plan.',
								'editorialorbit'
							),
						},
					] }
				/>
				<p className="eo-analytics-settings__help">
					{ __(
						'Reports read Google Analytics and Search Console. They send your site’s page addresses to Google’s APIs and store daily totals per post here. No tracking code or cookies are added to your site.',
						'editorialorbit'
					) }
				</p>
			</Card>

			{ ! cloud && (
				<Card
					as="section"
					title={ __( 'Google', 'editorialorbit' ) }
					headingLevel={ 2 }
				>
					{ status.connected ? (
						<div className="eo-analytics-settings__row">
							<Badge tone="ok">
								{ __( 'Connected', 'editorialorbit' ) }
							</Badge>
							<span>
								{ status.account_email ||
									status.client_email ||
									__( 'Google account', 'editorialorbit' ) }
							</span>
							<Button
								variant="ghost"
								onClick={ () => setDisconnecting( true ) }
							>
								{ __( 'Disconnect Google', 'editorialorbit' ) }
							</Button>
						</div>
					) : (
						<p className="eo-analytics-settings__help">
							{ __(
								'Google isn’t connected. Connect it to see how your posts perform.',
								'editorialorbit'
							) }
						</p>
					) }
					{ ! status.connected && (
						<>
							<RadioGroup
								label={ __( 'Connect with', 'editorialorbit' ) }
								value={ method }
								onChange={ setMethod }
								variant="inline"
								options={ [
									{
										value: 'oauth',
										label: __(
											'Sign in with Google',
											'editorialorbit'
										),
									},
									{
										value: 'service_account',
										label: __(
											'Service account key',
											'editorialorbit'
										),
									},
								] }
							/>
							{ method === 'oauth' ? (
								<div className="eo-analytics-settings__fields">
									<FormField
										label={ __(
											'OAuth client ID',
											'editorialorbit'
										) }
										error={ errors.oauth_client_id }
										help={ sprintf(
											/* translators: %s: redirect address. */ __(
												'From your Google Cloud project (Web application). Authorised redirect address: %s',
												'editorialorbit'
											),
											status.redirect_uri
										) }
									>
										<Input
											value={
												values.oauth_client_id || ''
											}
											disabled={
												!! form.locked?.oauth_client_id
											}
											onChange={ ( value ) =>
												setValue(
													'oauth_client_id',
													value
												)
											}
										/>
									</FormField>
									<FormField
										label={ __(
											'OAuth client secret',
											'editorialorbit'
										) }
										error={ errors.oauth_client_secret }
										help={
											status.secrets?.oauth_client_secret
												?.set
												? __(
														'Saved. Enter a new one to replace it.',
														'editorialorbit'
												  )
												: undefined
										}
									>
										<Input
											type="password"
											autoComplete="off"
											value={
												values.oauth_client_secret || ''
											}
											disabled={
												!! form.locked
													?.oauth_client_secret
											}
											onChange={ ( value ) =>
												setValue(
													'oauth_client_secret',
													value
												)
											}
										/>
									</FormField>
									<Button
										variant="primary"
										onClick={ signIn }
										disabled={
											! status.oauth_client_configured ||
											form.changed.length > 0
										}
									>
										{ __(
											'Sign in with Google',
											'editorialorbit'
										) }
									</Button>
									{ form.changed.length > 0 && (
										<p className="eo-analytics-settings__help">
											{ __(
												'Save the client ID and secret first.',
												'editorialorbit'
											) }
										</p>
									) }
								</div>
							) : (
								<div className="eo-analytics-settings__fields">
									{ status.service_account_locked ? (
										<p className="eo-analytics-settings__help">
											{ __(
												'The key file is set in wp-config.php (EORB_GOOGLE_SERVICE_ACCOUNT_FILE).',
												'editorialorbit'
											) }
										</p>
									) : (
										<>
											<FileDrop
												variant="zone"
												accept={ [
													'.json',
													'application/json',
												] }
												maxSize={ 64 * 1024 }
												rules={ __(
													'The JSON key of a service account. Add its email to your Google Analytics property (Viewer) and Search Console site (Restricted).',
													'editorialorbit'
												) }
												onFiles={ ( files ) =>
													files[ 0 ]
														?.text()
														.then( uploadKey )
												}
											/>
											<FormField
												label={ __(
													'Or paste the key',
													'editorialorbit'
												) }
											>
												<Textarea
													value={ keyJson }
													rows={ 4 }
													onChange={ ( value ) =>
														setKeyJson( value )
													}
												/>
											</FormField>
											<Button
												variant="secondary"
												disabled={ ! keyJson.trim() }
												onClick={ () =>
													uploadKey( keyJson.trim() )
												}
											>
												{ __(
													'Connect with this key',
													'editorialorbit'
												) }
											</Button>
										</>
									) }
								</div>
							) }
						</>
					) }
					{ status.connected && (
						<div className="eo-analytics-settings__fields">
							{ propertiesError && (
								<Banner kind="error">
									{ propertiesError }
								</Banner>
							) }
							<FormField
								label={ __(
									'Google Analytics property',
									'editorialorbit'
								) }
								error={ errors.ga4_property }
							>
								<Select
									value={ values.ga4_property || '' }
									loading={
										! properties && ! propertiesError
									}
									placeholder={ __(
										'Choose a property',
										'editorialorbit'
									) }
									onChange={ ( value ) =>
										setValue( 'ga4_property', value )
									}
									options={ ( properties?.ga4 || [] ).map(
										( item ) => ( {
											value: item.property_id,
											label: `${ item.display_name } · ${ item.account }`,
										} )
									) }
								/>
							</FormField>
							<FormField
								label={ __(
									'Search Console site',
									'editorialorbit'
								) }
								error={ errors.gsc_site }
							>
								<Select
									value={
										values.gsc_site ||
										properties?.suggested_gsc ||
										''
									}
									loading={
										! properties && ! propertiesError
									}
									placeholder={ __(
										'Choose a site',
										'editorialorbit'
									) }
									onChange={ ( value ) =>
										setValue( 'gsc_site', value )
									}
									options={ ( properties?.gsc || [] ).map(
										( item ) => ( {
											value: item.site_url,
											label:
												item.site_url ===
												properties?.suggested_gsc
													? sprintf(
															/* translators: %s: site. */ __(
																'%s (matched)',
																'editorialorbit'
															),
															item.site_url
													  )
													: item.site_url,
										} )
									) }
								/>
							</FormField>
						</div>
					) }
				</Card>
			) }

			<Card
				as="section"
				title={ __( 'Updates', 'editorialorbit' ) }
				headingLevel={ 2 }
				actions={
					<Button
						variant="secondary"
						loading={ syncing || busy }
						disabled={ ! status.configured || busy }
						onClick={ syncNow }
					>
						{ busy
							? __( 'Updating…', 'editorialorbit' )
							: __( 'Update now', 'editorialorbit' ) }
					</Button>
				}
			>
				<FormField
					label={ __( 'How often', 'editorialorbit' ) }
					error={ errors.frequency }
				>
					<Select
						value={ String( values.frequency || 4 ) }
						onChange={ ( value ) =>
							setValue( 'frequency', Number( value ) )
						}
						options={ FREQUENCIES.map( ( n ) => ( {
							value: String( n ),
							label:
								1 === n
									? __( 'Once a day', 'editorialorbit' )
									: sprintf(
											/* translators: %d: times. */ __(
												'%d times a day',
												'editorialorbit'
											),
											n
									  ),
						} ) ) }
					/>
				</FormField>
				<dl className="eo-analytics-settings__facts">
					<div>
						<dt>{ __( 'Google Analytics', 'editorialorbit' ) }</dt>
						<dd>
							{ lastGa4
								? sprintf(
										/* translators: 1: when, 2: status, 3: posts matched. */ __(
											'%1$s · %2$s · %3$d posts',
											'editorialorbit'
										),
										when( lastGa4.at ),
										lastGa4.status === 'success'
											? __( 'updated', 'editorialorbit' )
											: __( 'failed', 'editorialorbit' ),
										lastGa4.matched
								  )
								: __( 'No updates yet.', 'editorialorbit' ) }
						</dd>
					</div>
					<div>
						<dt>{ __( 'Search Console', 'editorialorbit' ) }</dt>
						<dd>
							{ lastGsc
								? sprintf(
										/* translators: 1: when, 2: status, 3: posts matched. */ __(
											'%1$s · %2$s · %3$d posts',
											'editorialorbit'
										),
										when( lastGsc.at ),
										lastGsc.status === 'success'
											? __( 'updated', 'editorialorbit' )
											: __( 'failed', 'editorialorbit' ),
										lastGsc.matched
								  )
								: __( 'No updates yet.', 'editorialorbit' ) }
						</dd>
					</div>
					<div>
						<dt>{ __( 'Next update', 'editorialorbit' ) }</dt>
						<dd>{ when( status.next_at ) }</dd>
					</div>
				</dl>
			</Card>

			<Card
				as="section"
				title={ __( 'Losing traffic', 'editorialorbit' ) }
				headingLevel={ 2 }
				actions={
					<Button
						variant="secondary"
						onClick={ checkNow }
						disabled={ ! decay.enabled }
					>
						{ __( 'Check now', 'editorialorbit' ) }
					</Button>
				}
			>
				<Toggle
					checked={ !! decay.enabled }
					onChange={ ( on ) => setDecay( 'enabled', on ) }
					label={ __(
						'Spot posts that lose traffic',
						'editorialorbit'
					) }
					description={ __(
						'Every Monday we compare the last 4 weeks with the 4 weeks before.',
						'editorialorbit'
					) }
				/>
				<div className="eo-analytics-settings__inline">
					<FormField
						label={ __( 'Drop of at least (%)', 'editorialorbit' ) }
						error={ errors.decay }
					>
						<Input
							inputMode="numeric"
							value={ String( decay.drop_pct ?? 30 ) }
							onChange={ ( text ) =>
								setDecay( 'drop_pct', toInt( text ) )
							}
						/>
					</FormField>
					<FormField
						label={ __(
							'Search clicks before, at least',
							'editorialorbit'
						) }
					>
						<Input
							inputMode="numeric"
							value={ String( decay.min_clicks ?? 50 ) }
							onChange={ ( text ) =>
								setDecay( 'min_clicks', toInt( text ) )
							}
						/>
					</FormField>
					<FormField
						label={ __(
							'Or page views before, at least',
							'editorialorbit'
						) }
					>
						<Input
							inputMode="numeric"
							value={ String( decay.min_views ?? 200 ) }
							onChange={ ( text ) =>
								setDecay( 'min_views', toInt( text ) )
							}
						/>
					</FormField>
					<FormField
						label={ __(
							'Only posts older than (days)',
							'editorialorbit'
						) }
					>
						<Input
							inputMode="numeric"
							value={ String( decay.min_age_days ?? 90 ) }
							onChange={ ( text ) =>
								setDecay( 'min_age_days', toInt( text ) )
							}
						/>
					</FormField>
				</div>
				<Toggle
					checked={ decay.notify !== false }
					onChange={ ( on ) => setDecay( 'notify', on ) }
					label={ __(
						'Tell people when new posts start losing traffic',
						'editorialorbit'
					) }
				/>
			</Card>

			{ ( goals.length > 0 ||
				Object.keys( values.events || {} ).length > 0 ) && (
				<Card
					as="section"
					title={ __( 'Goals', 'editorialorbit' ) }
					headingLevel={ 2 }
				>
					<p className="eo-analytics-settings__help">
						{ __(
							'Each goal is a card on Reports › Goals. Give it a name people know, or hide it.',
							'editorialorbit'
						) }
					</p>
					{ [
						...new Set( [
							...goals,
							...Object.keys( values.events || {} ),
						] ),
					].map( ( name ) => {
						const event = ( values.events || {} )[ name ] || {
							label: '',
							hidden: false,
						};
						const setEvent = ( next ) =>
							setValue( 'events', {
								...( values.events || {} ),
								[ name ]: { ...event, ...next },
							} );
						return (
							<div
								className="eo-analytics-settings__goal"
								key={ name }
							>
								<FormField
									label={ name }
									error={ errors.events }
								>
									<Input
										value={ event.label }
										placeholder={ name }
										maxLength={ 60 }
										onChange={ ( value ) =>
											setEvent( { label: value } )
										}
									/>
								</FormField>
								<Toggle
									size="sm"
									checked={ ! event.hidden }
									onChange={ ( on ) =>
										setEvent( { hidden: ! on } )
									}
									label={ __( 'Show', 'editorialorbit' ) }
								/>
							</div>
						);
					} ) }
				</Card>
			) }

			<Fold title={ __( 'Advanced', 'editorialorbit' ) }>
				<div className="eo-analytics-settings__fields">
					<div className="eo-analytics-settings__inline">
						<FormField
							label={ __(
								'Days to re-check: Google Analytics',
								'editorialorbit'
							) }
							error={ errors.refetch_days_ga4 }
						>
							<Input
								inputMode="numeric"
								value={ String( values.refetch_days_ga4 ?? 3 ) }
								onChange={ ( text ) =>
									setValue(
										'refetch_days_ga4',
										toInt( text )
									)
								}
							/>
						</FormField>
						<FormField
							label={ __(
								'Days to re-check: Search Console',
								'editorialorbit'
							) }
							error={ errors.refetch_days_gsc }
						>
							<Input
								inputMode="numeric"
								value={ String( values.refetch_days_gsc ?? 5 ) }
								onChange={ ( text ) =>
									setValue(
										'refetch_days_gsc',
										toInt( text )
									)
								}
							/>
						</FormField>
						<FormField
							label={ __(
								'History to load first (days)',
								'editorialorbit'
							) }
							error={ errors.backfill_days }
							help={ __(
								'Up to 480 days (Search Console keeps 16 months).',
								'editorialorbit'
							) }
						>
							<Input
								inputMode="numeric"
								value={ String( values.backfill_days ?? 90 ) }
								onChange={ ( text ) =>
									setValue( 'backfill_days', toInt( text ) )
								}
							/>
						</FormField>
					</div>
					<Toggle
						checked={ !! values.archive_enabled }
						disabled={ ! status.archive?.available }
						onChange={ ( on ) => setValue( 'archive_enabled', on ) }
						label={ __(
							'Keep the raw data in your storage bucket',
							'editorialorbit'
						) }
						description={
							status.archive?.available
								? __(
										'Each update saves Google’s answers to analytics/{date}/{source}.json.',
										'editorialorbit'
								  )
								: __(
										'Configure Storage & CDN first',
										'editorialorbit'
								  )
						}
					/>
					{ status.archive?.last_error && (
						<Banner kind="warning">
							{ status.archive.last_error }
						</Banner>
					) }
					<table className="eo-analytics-settings__log">
						<caption>
							{ __( 'Update log (last 50)', 'editorialorbit' ) }
						</caption>
						<thead>
							<tr>
								<th scope="col">
									{ __( 'When', 'editorialorbit' ) }
								</th>
								<th scope="col">
									{ __( 'Source', 'editorialorbit' ) }
								</th>
								<th scope="col">
									{ __( 'Days', 'editorialorbit' ) }
								</th>
								<th scope="col">
									{ __( 'Rows', 'editorialorbit' ) }
								</th>
								<th scope="col">
									{ __( 'Posts', 'editorialorbit' ) }
								</th>
								<th scope="col">
									{ __( 'Took', 'editorialorbit' ) }
								</th>
								<th scope="col">
									{ __( 'Result', 'editorialorbit' ) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ status.log.length === 0 && (
								<tr>
									<td colSpan={ 7 }>
										{ __(
											'No syncs yet.',
											'editorialorbit'
										) }
									</td>
								</tr>
							) }
							{ status.log.map( ( entry, index ) => (
								<tr key={ index }>
									<td>{ when( entry.at ) }</td>
									<td>
										{ entry.source === 'ga4'
											? 'Google Analytics'
											: 'Search Console' }
									</td>
									<td>{ entry.days }</td>
									<td>{ entry.rows }</td>
									<td>{ entry.matched }</td>
									<td>
										{ sprintf(
											/* translators: %d: seconds. */ __(
												'%ds',
												'editorialorbit'
											),
											entry.duration
										) }
									</td>
									<td>
										{ entry.error
											? `${ __(
													'Failed',
													'editorialorbit'
											  ) }: ${ entry.error }`
											: __(
													'Updated',
													'editorialorbit'
											  ) }
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			</Fold>

			{ disconnecting && (
				<Dialog
					open
					onOpenChange={ ( open ) =>
						! open && setDisconnecting( false )
					}
					title={ __( 'Disconnect Google?', 'editorialorbit' ) }
					description={ __(
						'Reports stop updating. The numbers you already have stay.',
						'editorialorbit'
					) }
					size="sm"
					primaryAction={ {
						label: __( 'Disconnect Google', 'editorialorbit' ),
						tone: 'danger',
						onAction: async () => {
							try {
								await api( '/analytics/connection', {
									method: 'DELETE',
									data: { confirm: true },
								} );
								toast.show( {
									message: __(
										'Disconnected',
										'editorialorbit'
									),
								} );
								setDisconnecting( false );
								setProperties( null );
								loadStatus();
							} catch ( failed ) {
								toast.show( {
									variant: 'error',
									message: errorMessage( failed ),
								} );
							}
						},
					} }
				/>
			) }
		</div>
	);
}
