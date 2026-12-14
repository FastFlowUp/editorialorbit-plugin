/**
 * Settings › Admin › Sign-in (SCR-AUTH-07; EO-AUTH-006, EO-AUTH-007, EO-AUTH-020; M1-T141).
 *
 * Saves `eorb_settings_auth` through `GET|PUT /settings/auth` with the shell's save bar, and
 * lists **Locked right now** with Unlock (`GET /auth/lockouts`, `DELETE /auth/lockouts/{key}`).
 * The attempt limits and the list stay when the Sign-in page module is off (R98); the
 * page-look parts (ways to sign in, Keep me signed in) go with the module. With
 * `EORB_AUTH_DISABLE` the page is read-only. M5 (R500): Continue with Google and Microsoft
 * with the site's own app registrations (set-up at `&section=google|microsoft`), sign-in
 * links, who can sign in, two-step verification and the emergency admin. Single sign-on
 * keeps its tier label here and is set up on its own tab.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	EmptyState,
	Fold,
	Input,
	SettingsRow,
	SkeletonText,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { useSettings } from '../settings/context';
import { errorMessage } from '../settings/api';
import { useSettingsForm } from '../settings/useSettingsForm';
import {
	CloudBrokerRow,
	DomainsCard,
	EmergencyCard,
	LinkRolesRow,
	ProviderSetup,
	TwoStepCard,
} from './M5Sections';
import {
	canTurnOffPassword,
	providerReady,
	lockScope,
	lockTime,
	methodRows,
	readContext,
	toInt,
} from './sign-in-utils';
import './sign-in.scss';

/**
 * One row of **Ways to sign in**.
 *
 * @param {Object}   props
 * @param {Object}   props.method   Row from methodRows().
 * @param {Object}   props.values   Form values.
 * @param {Object}   props.errors   Field errors.
 * @param {boolean}  props.readOnly Page is read-only.
 * @param {Function} props.setValue Form setter.
 * @param {Object}   props.context  Screen context.
 * @param {Object}   props.secrets  Secret masks.
 * @param {Function} props.onSetUp  Opens a provider's set-up.
 */
function MethodRow( {
	method,
	values,
	errors,
	readOnly,
	setValue,
	context,
	secrets,
	onSetUp,
} ) {
	const key = `methods.${ method.key }`;

	if (
		context.m5 &&
		[ 'google', 'microsoft', 'sign_in_link' ].includes( method.key )
	) {
		const isProvider = method.key !== 'sign_in_link';
		const ownApp =
			! isProvider ||
			providerReady(
				method.key,
				values,
				secrets,
				Boolean( context.secretConstants?.[ method.key ] )
			);
		// Without an app of its own, a provider can go through EditorialOrbit Cloud (R683).
		const broker =
			isProvider && ! ownApp && !! context.cloudBroker?.available;
		const ready = ownApp || broker;
		const on = values[ key ] === true;
		let help = errors[ key ] || method.description;
		if ( ! errors[ key ] && isProvider && ! ready && ! on ) {
			help = __( 'Set it up first.', 'editorialorbit' );
		} else if ( ! errors[ key ] && broker ) {
			help = __(
				'Through EditorialOrbit Cloud: no app to register. Set up your own app to use it instead.',
				'editorialorbit'
			);
		}

		return (
			<li className="eo-sign-in__method" data-method={ method.key }>
				<Toggle
					variant="trailing"
					label={ method.name }
					description={ help }
					checked={ on }
					disabled={ readOnly || ( ! ready && ! on ) }
					onChange={ ( next ) => setValue( key, next ) }
				/>
				{ isProvider && (
					<Button
						variant="secondary"
						size="sm"
						onClick={ () => onSetUp( method.key ) }
						aria-label={ sprintf(
							/* translators: %s: "Continue with Google" or "Continue with Microsoft". */
							__( 'Set up %s', 'editorialorbit' ),
							method.name
						) }
					>
						{ __( 'Set up', 'editorialorbit' ) }
					</Button>
				) }
			</li>
		);
	}

	if ( method.key === 'password' ) {
		const locked = readOnly || ! canTurnOffPassword( values );
		const lockedHelp = __(
			'Turn on another way to sign in and choose an emergency admin first.',
			'editorialorbit'
		);
		const help =
			errors[ key ] ||
			( locked && ! readOnly ? lockedHelp : method.description );

		return (
			<li className="eo-sign-in__method" data-method={ method.key }>
				<Toggle
					variant="trailing"
					label={ method.name }
					description={
						locked && ! readOnly ? (
							<>
								<span className="eo-sign-in__method-line">
									{ method.description }
								</span>
								<span className="eo-sign-in__method-helper">
									{ help }
								</span>
							</>
						) : (
							help
						)
					}
					checked={ values[ key ] !== false }
					disabled={ locked }
					onChange={ ( on ) => setValue( key, on ) }
				/>
			</li>
		);
	}

	let status;
	if ( ! method.available ) {
		status = __( 'Available on the Enterprise plan', 'editorialorbit' );
	} else if ( method.tier === 'enterprise' ) {
		status = __( 'Set up in Single sign-on.', 'editorialorbit' );
	} else {
		status = __( 'Set up arrives in a later update.', 'editorialorbit' );
	}

	return (
		<li
			className="eo-sign-in__method eo-sign-in__method--tier"
			data-method={ method.key }
		>
			<div className="eo-sign-in__method-text">
				<span className="eo-sign-in__method-name">
					{ method.name }
					{ ! method.available && method.tier === 'enterprise' && (
						<Badge tone="accent">
							{ __( 'Enterprise', 'editorialorbit' ) }
						</Badge>
					) }
				</span>
				<span className="eo-sign-in__method-line">
					{ method.description }
				</span>
			</div>
			<span className="eo-sign-in__method-status">{ status }</span>
		</li>
	);
}

/**
 * **Locked right now** with Unlock.
 *
 * @param {Object}      props
 * @param {Function}    props.api      REST fetcher.
 * @param {string|null} props.deferTo  Plugin that handles lockout instead, or null.
 * @param {boolean}     props.readOnly Page is read-only.
 */
function LocksTable( { api, deferTo, readOnly } ) {
	const toast = useToast();
	const [ locks, setLocks ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busyKey, setBusyKey ] = useState( '' );

	const load = useCallback( async () => {
		setError( '' );
		try {
			const rows = await api( '/auth/lockouts?per_page=100' );
			setLocks( Array.isArray( rows ) ? rows : [] );
		} catch ( failure ) {
			setLocks( [] );
			setError( errorMessage( failure ) );
		}
	}, [ api ] );

	useEffect( () => {
		if ( ! deferTo ) {
			load();
		}
	}, [ load, deferTo ] );

	const unlock = useCallback(
		async ( lock ) => {
			setBusyKey( lock.key );
			try {
				await api(
					`/auth/lockouts/${ encodeURIComponent( lock.key ) }`,
					{
						method: 'DELETE',
					}
				);
				setLocks( ( current ) =>
					( current || [] ).filter( ( row ) => row.key !== lock.key )
				);
				toast.show( {
					variant: 'success',
					message: sprintf(
						/* translators: %s: the account and address, e.g. "maya · 203.0.113.x". */
						__( 'Unlocked %s.', 'editorialorbit' ),
						lock.label
					),
				} );
			} catch ( failure ) {
				toast.show( {
					variant: 'error',
					message: errorMessage( failure ),
				} );
			} finally {
				setBusyKey( '' );
			}
		},
		[ api, toast ]
	);

	const columns = useMemo(
		() => [
			{
				id: 'who',
				header: __( 'Account or address', 'editorialorbit' ),
				minWidth: 220,
				cell: ( { row } ) => (
					<span className="eo-sign-in__lock">
						<span className="eo-sign-in__lock-label">
							{ row.original.label }
						</span>
						<span className="eo-sign-in__lock-scope">
							{ lockScope( row.original ) }
						</span>
					</span>
				),
			},
			{
				id: 'since',
				header: __( 'Since', 'editorialorbit' ),
				minWidth: 96,
				cell: ( { row } ) => lockTime( row.original.since ),
			},
			{
				id: 'until',
				header: __( 'Until', 'editorialorbit' ),
				minWidth: 96,
				cell: ( { row } ) => lockTime( row.original.until ),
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
				cell: ( { row } ) => (
					<Button
						variant="secondary"
						size="sm"
						disabled={ readOnly || busyKey === row.original.key }
						aria-label={ sprintf(
							/* translators: %s: the account and address, e.g. "maya · 203.0.113.x". */
							__( 'Unlock %s', 'editorialorbit' ),
							row.original.label
						) }
						onClick={ () => unlock( row.original ) }
					>
						{ __( 'Unlock', 'editorialorbit' ) }
					</Button>
				),
			},
		],
		[ busyKey, readOnly, unlock ]
	);

	if ( deferTo ) {
		return null;
	}

	return (
		<div className="eo-sign-in__locks">
			<div className="eo-sign-in__locks-head">
				<h3 className="eo-sign-in__subhead">
					{ __( 'Locked right now', 'editorialorbit' ) }
				</h3>
				{ locks && locks.length > 0 && (
					<span className="eo-sign-in__count">
						{ sprintf(
							/* translators: %d: number of active locks. */
							_n(
								'%d lock',
								'%d locks',
								locks.length,
								'editorialorbit'
							),
							locks.length
						) }
					</span>
				) }
			</div>
			<DataTable
				className="eo-sign-in__locks-table"
				caption={ __( 'Locked right now', 'editorialorbit' ) }
				columns={ columns }
				data={ locks || [] }
				getRowId={ ( row ) => row.key }
				busy={ locks === null }
				error={
					error ? (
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
					) : undefined
				}
				empty={
					<EmptyState
						size="inline"
						message={ __(
							'Nobody is locked out.',
							'editorialorbit'
						) }
					/>
				}
				virtualize={ false }
			/>
		</div>
	);
}

/**
 * The section.
 */
export default function SignInSection() {
	const { api, boot } = useSettings();
	const context = readContext( window.eorbSignInSettings );
	const form = useSettingsForm( 'auth', {
		savedMessage: __( 'Sign-in settings saved.', 'editorialorbit' ),
	} );
	const { values, errors, setValue } = form;
	const readOnly = context.disabledByConstant;
	const methods = methodRows( context );
	const lockoutDeferred = context.lockoutHandledBy;
	const [ section, setSection ] = useState( () => {
		const value = new window.URLSearchParams( window.location.search ).get(
			'section'
		);
		return [ 'google', 'microsoft' ].includes( value ) ? value : '';
	} );
	const [ secrets, setSecrets ] = useState( {} );
	const savedKey = JSON.stringify( form.saved );

	useEffect( () => {
		if ( ! context.m5 ) {
			return;
		}
		api( '/settings/auth' ).then(
			( response ) => setSecrets( response?.secrets || {} ),
			() => {}
		);
	}, [ api, context.m5, savedKey ] );

	const openSection = useCallback( ( next ) => {
		const url = new window.URL( window.location.href );
		if ( next ) {
			url.searchParams.set( 'section', next );
		} else {
			url.searchParams.delete( 'section' );
		}
		window.history.replaceState( null, '', url.toString() );
		setSection( next );
		window.scrollTo( 0, 0 );
	}, [] );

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
					lines={ 6 }
					label={ __( 'Loading settings', 'editorialorbit' ) }
				/>
			</Card>
		);
	}

	if ( section && context.m5 && context.moduleOn ) {
		return (
			<ProviderSetup
				provider={ section }
				form={ form }
				secrets={ secrets }
				context={ context }
				api={ api }
				readOnly={ readOnly }
				onBack={ () => openSection( '' ) }
			/>
		);
	}

	const socialOn =
		values[ 'methods.google' ] === true ||
		values[ 'methods.microsoft' ] === true;
	const number = ( key ) => ( text ) => setValue( key, toInt( text ) );
	const modulesUrl = `${
		boot.adminUrl || ''
	}admin.php?page=eorb-settings&tab=modules`;

	return (
		<div className="eo-sign-in">
			{ readOnly && (
				<Banner
					kind="warning"
					title={ __(
						'Sign-in rules are turned off in wp-config.php.',
						'editorialorbit'
					) }
				>
					{ __(
						'EORB_AUTH_DISABLE is set, so people see the plain WordPress login page and nothing limits sign-in attempts. Remove it from wp-config.php to change these settings.',
						'editorialorbit'
					) }
				</Banner>
			) }

			{ ! readOnly && ! context.moduleOn && (
				<Banner
					kind="info"
					actions={
						<Button
							variant="secondary"
							// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
							render={ <a href={ modulesUrl } /> }
						>
							{ __( 'Open Modules', 'editorialorbit' ) }
						</Button>
					}
				>
					{ __(
						'The Sign-in page module is off, so people see the plain WordPress login page. Attempt limits and lockout below still apply.',
						'editorialorbit'
					) }
				</Banner>
			) }

			{ Object.entries( context.notices )
				.filter(
					( [ area ] ) =>
						area !== 'lockout' &&
						! (
							context.m5 &&
							[ 'two_step', 'social' ].includes( area )
						)
				)
				.map( ( [ area, text ] ) => (
					<Banner kind="info" key={ area } data-area={ area }>
						{ text }
					</Banner>
				) ) }

			{ context.moduleOn && (
				<Card
					as="section"
					title={ __( 'Ways to sign in', 'editorialorbit' ) }
					headingLevel={ 2 }
					className="eo-sign-in__card"
				>
					<p className="eo-sign-in__lead">
						{ __(
							'People see a button for each way that’s on, above the password form.',
							'editorialorbit'
						) }
					</p>
					<ul className="eo-sign-in__methods">
						{ methods.map( ( method ) => (
							<MethodRow
								key={ method.key }
								method={ method }
								values={ values }
								errors={ errors }
								readOnly={ readOnly }
								setValue={ setValue }
								context={ context }
								secrets={ secrets }
								onSetUp={ openSection }
							/>
						) ) }
						{ context.m5 && <CloudBrokerRow context={ context } /> }
					</ul>
					{ context.m5 && socialOn && context.socialHandledBy && (
						<Banner kind="warning" data-area="social">
							{ sprintf(
								/* translators: %s: plugin name. */
								__(
									'%s also shows a Google button. Turn one of them off so people see one.',
									'editorialorbit'
								),
								context.socialHandledBy
							) }
						</Banner>
					) }
				</Card>
			) }

			{ context.moduleOn && context.m5 && (
				<>
					<DomainsCard
						form={ form }
						context={ context }
						readOnly={ readOnly }
					/>
					<TwoStepCard
						form={ form }
						context={ context }
						readOnly={ readOnly }
					/>
				</>
			) }

			<Card
				as="section"
				title={
					context.moduleOn
						? __(
								'Staying signed in and lockout',
								'editorialorbit'
						  )
						: __( 'Lockout', 'editorialorbit' )
				}
				headingLevel={ 2 }
				className="eo-sign-in__card"
			>
				{ lockoutDeferred && (
					<Banner kind="info" data-area="lockout">
						{ context.notices.lockout ||
							sprintf(
								/* translators: %s: plugin name. */
								__(
									'%s limits sign-in attempts.',
									'editorialorbit'
								),
								lockoutDeferred
							) }{ ' ' }
						{ __(
							'EditorialOrbit’s own lockout is off while it does.',
							'editorialorbit'
						) }
					</Banner>
				) }
				<div className="eo-sign-in__rows">
					{ context.moduleOn && (
						<SettingsRow
							label={ __(
								'Keep me signed in for',
								'editorialorbit'
							) }
							help={ __(
								'When someone ticks Keep me signed in. Otherwise they’re signed out when the browser closes. 1 to 90 days.',
								'editorialorbit'
							) }
							error={ errors.keep_signed_in_days }
						>
							<Input
								type="number"
								inputMode="numeric"
								min={ 1 }
								max={ 90 }
								width="auto"
								suffix={ __( 'days', 'editorialorbit' ) }
								value={ String(
									values.keep_signed_in_days ?? ''
								) }
								disabled={ readOnly }
								onChange={ number( 'keep_signed_in_days' ) }
							/>
						</SettingsRow>
					) }
					<SettingsRow
						label={ __( 'Lock after', 'editorialorbit' ) }
						help={ __(
							'Failed sign-ins for one account from one address in 15 minutes. 3 to 20.',
							'editorialorbit'
						) }
						error={ errors[ 'lockout.attempts' ] }
					>
						<Input
							type="number"
							inputMode="numeric"
							min={ 3 }
							max={ 20 }
							width="auto"
							suffix={ __( 'failed sign-ins', 'editorialorbit' ) }
							value={ String(
								values[ 'lockout.attempts' ] ?? ''
							) }
							disabled={ readOnly || Boolean( lockoutDeferred ) }
							onChange={ number( 'lockout.attempts' ) }
						/>
					</SettingsRow>
					<SettingsRow
						label={ __( 'Lock for', 'editorialorbit' ) }
						help={ __(
							'Each repeat doubles the time, up to a day. 5 to 1,440 minutes.',
							'editorialorbit'
						) }
						error={ errors[ 'lockout.minutes' ] }
					>
						<Input
							type="number"
							inputMode="numeric"
							min={ 5 }
							max={ 1440 }
							width="auto"
							suffix={ __( 'minutes', 'editorialorbit' ) }
							value={ String(
								values[ 'lockout.minutes' ] ?? ''
							) }
							disabled={ readOnly || Boolean( lockoutDeferred ) }
							onChange={ number( 'lockout.minutes' ) }
						/>
					</SettingsRow>
				</div>
				<LocksTable
					api={ api }
					deferTo={ lockoutDeferred }
					readOnly={ readOnly }
				/>
			</Card>

			{ context.moduleOn && context.m5 && (
				<EmergencyCard
					form={ form }
					context={ context }
					readOnly={ readOnly }
				/>
			) }

			<Fold
				title={ __( 'Advanced', 'editorialorbit' ) }
				summary={ __(
					'Sign-in link roles, trusted proxies and other sign-in plugins',
					'editorialorbit'
				) }
				headingLevel={ 2 }
				persistKey="eorb-settings-sign-in-advanced"
				className="eo-sign-in__advanced"
			>
				{ context.moduleOn && context.m5 && (
					<div className="eo-sign-in__rows">
						<LinkRolesRow
							form={ form }
							context={ context }
							readOnly={ readOnly }
						/>
					</div>
				) }
				<dl className="eo-sign-in__facts">
					<div>
						<dt>{ __( 'Trusted proxies', 'editorialorbit' ) }</dt>
						<dd>
							{ context.trustedProxies
								? __(
										'EORB_TRUSTED_PROXIES is set: addresses come from X-Forwarded-For when a request arrives through one of them.',
										'editorialorbit'
								  )
								: __(
										'Not set. Behind a proxy or CDN such as Cloudflare, add its addresses to EORB_TRUSTED_PROXIES in wp-config.php so lockout sees the real address.',
										'editorialorbit'
								  ) }
						</dd>
					</div>
					<div>
						<dt>
							{ __( 'Other sign-in plugins', 'editorialorbit' ) }
						</dt>
						<dd>
							{ Object.keys( context.notices ).length
								? Object.values( context.notices ).join( ' ' )
								: __(
										'No other sign-in plugin found. EditorialOrbit styles the sign-in page and handles lockout.',
										'editorialorbit'
								  ) }
						</dd>
					</div>
				</dl>
			</Fold>
		</div>
	);
}
