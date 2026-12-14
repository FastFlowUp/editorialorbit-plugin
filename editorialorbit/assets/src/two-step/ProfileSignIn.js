/**
 * Users › Profile: **Two-step verification** (SCR-AUTH-05, EO-AUTH-016…019) and **Ways to sign
 * in** (EO-AUTH-013). Talks to `/me/two-step*` and `/me/sign-in-methods`.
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
	FormField,
	Input,
	SkeletonText,
	useToast,
} from '@editorialorbit/ui';
import { BackupCodes } from './BackupCodes';
import { TwoStepSetupDialog } from './TwoStepSetupDialog';
import {
	backupLeftText,
	digits,
	formatDate,
	normaliseStatus,
	returnMessage,
} from './utils';

/**
 * A dialog that asks for a code (current app code or a backup code), then runs an action.
 *
 * @param {Object}   props
 * @param {boolean}  props.open        Open.
 * @param {Function} props.onClose     Close.
 * @param {string}   props.title       Title.
 * @param {string}   props.description Description.
 * @param {string}   props.action      Primary label.
 * @param {string}   props.tone        `danger` or `default`.
 * @param {Function} props.onCode      `async ( code ) => void`; throws `{message}` to show.
 * @param {boolean}  props.password    Also accept the password instead.
 */
function CodeDialog( {
	open,
	onClose,
	title,
	description,
	action,
	tone = 'default',
	onCode,
	password = false,
} ) {
	const [ value, setValue ] = useState( '' );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		if ( open ) {
			setValue( '' );
			setError( '' );
		}
	}, [ open ] );

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			title={ title }
			description={ description }
			size="sm"
			primaryAction={ {
				label: action,
				tone,
				onAction: async () => {
					if ( ! value.trim() ) {
						setError(
							password
								? __(
										'Enter your password or a code.',
										'editorialorbit'
								  )
								: __( 'Enter a code.', 'editorialorbit' )
						);
						throw new Error( 'empty' );
					}
					try {
						await onCode( value.trim() );
					} catch ( failure ) {
						setError(
							failure?.message ||
								__(
									'That didn’t work. Try again.',
									'editorialorbit'
								)
						);
						throw failure;
					}
				},
			} }
		>
			<FormField
				label={
					password
						? __( 'Password or two-step code', 'editorialorbit' )
						: __(
								'Code from your app, or a backup code',
								'editorialorbit'
						  )
				}
				error={ error }
			>
				<Input
					type={ password ? 'password' : 'text' }
					value={ value }
					onChange={ ( next ) => {
						setValue( next );
						setError( '' );
					} }
					autoComplete={
						password ? 'current-password' : 'one-time-code'
					}
				/>
			</FormField>
		</Dialog>
	);
}

/**
 * Two-step verification.
 *
 * @param {Object}   props
 * @param {Function} props.api      REST fetcher.
 * @param {Object}   props.initial  Status from the page.
 * @param {string}   props.siteName Site name.
 */
function TwoStepSection( { api, initial, siteName } ) {
	const toast = useToast();
	const [ status, setStatus ] = useState( initial );
	const [ setupOpen, setSetupOpen ] = useState( false );
	const [ dialog, setDialog ] = useState( '' );
	const [ newCodes, setNewCodes ] = useState( [] );

	const reload = useCallback( async () => {
		try {
			setStatus( normaliseStatus( await api( '/me/two-step' ) ) );
		} catch {
			// Keep what we have.
		}
	}, [ api ] );

	if ( status.handledBy ) {
		return (
			<Banner kind="info">
				{ sprintf(
					/* translators: %s: plugin name. */
					__(
						'Two-step verification is handled by %s.',
						'editorialorbit'
					),
					status.handledBy
				) }
			</Banner>
		);
	}

	const graceLine =
		status.required && ! status.enabled
			? sprintf(
					/* translators: %s: site name. */
					__(
						'%s asks everyone in your role to use two-step verification.',
						'editorialorbit'
					),
					siteName
			  )
			: '';

	return (
		<div className="eo-profile-sign-in__two-step">
			{ graceLine && (
				<Banner kind="warning" title={ graceLine }>
					{ status.graceDaysLeft
						? sprintf(
								/* translators: %d: days left. */
								__(
									'Set it up in the next %d days. After that, it’s needed before wp-admin opens.',
									'editorialorbit'
								),
								status.graceDaysLeft
						  )
						: __(
								'Set it up now to keep using wp-admin.',
								'editorialorbit'
						  ) }
				</Banner>
			) }
			{ ! status.enabled && (
				<div className="eo-profile-sign-in__off">
					<p className="eo-profile-sign-in__lead">
						{ __(
							'Add an authenticator app to your account, so a stolen password isn’t enough to sign in as you.',
							'editorialorbit'
						) }
					</p>
					<Button
						variant="primary"
						onClick={ () => setSetupOpen( true ) }
					>
						{ __(
							'Set up two-step verification',
							'editorialorbit'
						) }
					</Button>
				</div>
			) }
			{ status.enabled && (
				<DescriptionList
					variant="divided"
					items={ [
						{
							term: __( 'Status', 'editorialorbit' ),
							value: (
								<span className="eo-profile-sign-in__status">
									<Badge tone="ok">
										{ __( 'On', 'editorialorbit' ) }
									</Badge>
									{ status.enabledAt &&
										sprintf(
											/* translators: %s: date. */
											__( 'since %s', 'editorialorbit' ),
											formatDate( status.enabledAt )
										) }
								</span>
							),
							action: status.canTurnOff && (
								<Button
									variant="danger-secondary"
									size="sm"
									onClick={ () => setDialog( 'off' ) }
								>
									{ __( 'Turn off', 'editorialorbit' ) }
								</Button>
							),
						},
						{
							term: __( 'Backup codes', 'editorialorbit' ),
							value: backupLeftText(
								status.backupLeft,
								status.backupTotal
							),
							action: (
								<Button
									variant="secondary"
									size="sm"
									onClick={ () => setDialog( 'codes' ) }
								>
									{ __(
										'Make new backup codes',
										'editorialorbit'
									) }
								</Button>
							),
						},
						{
							term: __( 'Remembered devices', 'editorialorbit' ),
							value: status.devices.length
								? status.devices
										.map( ( device ) => device.label )
										.join( ', ' )
								: __( 'None', 'editorialorbit' ),
							action: status.devices.length > 0 && (
								<Button
									variant="secondary"
									size="sm"
									onClick={ async () => {
										await api( '/me/two-step/devices', {
											method: 'DELETE',
										} );
										toast.show( {
											variant: 'success',
											message: __(
												'Remembered devices forgotten.',
												'editorialorbit'
											),
										} );
										reload();
									} }
								>
									{ __(
										'Forget remembered devices',
										'editorialorbit'
									) }
								</Button>
							),
						},
					] }
				/>
			) }
			{ status.enabled && status.required && (
				<p className="eo-profile-sign-in__note">
					{ __(
						'Your role requires two-step verification, so it can’t be turned off.',
						'editorialorbit'
					) }
				</p>
			) }

			<TwoStepSetupDialog
				open={ setupOpen }
				api={ api }
				siteName={ siteName }
				required={ status.required }
				onClose={ ( turnedOn ) => {
					setSetupOpen( false );
					if ( turnedOn ) {
						toast.show( {
							variant: 'success',
							message: __(
								'Two-step verification is on.',
								'editorialorbit'
							),
						} );
					}
					reload();
				} }
			/>
			<CodeDialog
				open={ dialog === 'off' }
				onClose={ () => setDialog( '' ) }
				title={ __(
					'Turn off two-step verification?',
					'editorialorbit'
				) }
				description={ __(
					'Your key, backup codes and remembered devices are deleted. A stolen password would be enough to sign in as you.',
					'editorialorbit'
				) }
				action={ __( 'Turn off', 'editorialorbit' ) }
				tone="danger"
				onCode={ async ( code ) => {
					await api( '/me/two-step', {
						method: 'DELETE',
						data: { code },
					} );
					setDialog( '' );
					toast.show( {
						variant: 'success',
						message: __(
							'Two-step verification is off.',
							'editorialorbit'
						),
					} );
					reload();
				} }
			/>
			<CodeDialog
				open={ dialog === 'codes' }
				onClose={ () => setDialog( '' ) }
				title={ __( 'Make new backup codes?', 'editorialorbit' ) }
				description={ __(
					'Your old backup codes stop working.',
					'editorialorbit'
				) }
				action={ __( 'Make new codes', 'editorialorbit' ) }
				onCode={ async ( code ) => {
					const data = await api( '/me/two-step/backup-codes', {
						method: 'POST',
						data: {
							code:
								digits( code ).length === 6
									? digits( code )
									: code,
						},
					} );
					setDialog( '' );
					setNewCodes( data.backup_codes || [] );
					reload();
				} }
			/>
			<Dialog
				open={ newCodes.length > 0 }
				onOpenChange={ ( next ) => ! next && setNewCodes( [] ) }
				title={ __( 'Your new backup codes', 'editorialorbit' ) }
				size="md"
				primaryAction={ {
					label: __( 'Done', 'editorialorbit' ),
					onAction: () => setNewCodes( [] ),
				} }
			>
				<BackupCodes codes={ newCodes } siteName={ siteName } />
			</Dialog>
		</div>
	);
}

/**
 * Ways to sign in.
 *
 * @param {Object}   props
 * @param {Function} props.api     REST fetcher.
 * @param {Object}   props.message Return message.
 */
function MethodsSection( { api, message } ) {
	const toast = useToast();
	const [ data, setData ] = useState( null );
	const [ removing, setRemoving ] = useState( '' );

	const load = useCallback( async () => {
		try {
			setData( await api( '/me/sign-in-methods' ) );
		} catch {
			setData( { password: true, providers: [] } );
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const banner = returnMessage( message );

	if ( ! data ) {
		return (
			<SkeletonText
				lines={ 3 }
				label={ __( 'Loading ways to sign in', 'editorialorbit' ) }
			/>
		);
	}

	const providers = ( data.providers || [] ).filter(
		( provider ) => provider.available || provider.linked
	);
	const items = [
		{
			term: __( 'Email and password', 'editorialorbit' ),
			value: data.password
				? __( 'Your WordPress password', 'editorialorbit' )
				: __( 'No password chosen yet', 'editorialorbit' ),
		},
		...providers.map( ( provider ) => {
			const linked = data[ provider.key ];
			return {
				term: provider.name,
				value: linked ? (
					<span className="eo-profile-sign-in__linked">
						<Badge tone="ok">
							{ __( 'Linked', 'editorialorbit' ) }
						</Badge>
						{ linked.email }
					</span>
				) : (
					__( 'Not linked', 'editorialorbit' )
				),
				action: linked ? (
					<Button
						variant="secondary"
						size="sm"
						onClick={ () => setRemoving( provider.key ) }
					>
						{ __( 'Remove', 'editorialorbit' ) }
					</Button>
				) : (
					provider.add_url && (
						<Button
							variant="secondary"
							size="sm"
							// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
							render={ <a href={ provider.add_url } /> }
						>
							{ sprintf(
								/* translators: %s: Google or Microsoft. */
								__( 'Add %s', 'editorialorbit' ),
								provider.name
							) }
						</Button>
					)
				),
			};
		} ),
	];
	const removingName =
		providers.find( ( provider ) => provider.key === removing )?.name || '';

	return (
		<div className="eo-profile-sign-in__methods">
			{ banner && <Banner kind={ banner.kind }>{ banner.text }</Banner> }
			<DescriptionList variant="divided" items={ items } />
			<CodeDialog
				open={ removing !== '' }
				onClose={ () => setRemoving( '' ) }
				title={ sprintf(
					/* translators: %s: Google or Microsoft. */
					__( 'Remove %s?', 'editorialorbit' ),
					removingName
				) }
				description={ sprintf(
					/* translators: %s: Google or Microsoft. */
					__(
						'You won’t be able to sign in with %s until you add it again.',
						'editorialorbit'
					),
					removingName
				) }
				action={ __( 'Remove', 'editorialorbit' ) }
				tone="danger"
				password
				onCode={ async ( value ) => {
					const isCode = /^[\d\s-]{6,9}$/.test( value );
					await api( `/me/sign-in-methods/${ removing }`, {
						method: 'DELETE',
						data: isCode ? { code: value } : { password: value },
					} );
					setRemoving( '' );
					toast.show( {
						variant: 'success',
						message: sprintf(
							/* translators: %s: Google or Microsoft. */
							__( '%s removed.', 'editorialorbit' ),
							removingName
						),
					} );
					load();
				} }
			/>
		</div>
	);
}

/**
 * Both profile sections.
 *
 * @param {Object}   props
 * @param {Function} props.api     REST fetcher.
 * @param {Object}   props.context From readProfileContext().
 */
export function ProfileSignIn( { api, context } ) {
	return (
		<div className="eo-profile-sign-in__cards">
			<Card
				as="section"
				id="eo-two-step"
				title={ __( 'Two-step verification', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<TwoStepSection
					api={ api }
					initial={ context.twoStep }
					siteName={ context.siteName }
				/>
			</Card>
			<Card
				as="section"
				id="eo-sign-in-methods"
				title={ __( 'Ways to sign in', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<MethodsSection api={ api } message={ context.message } />
			</Card>
		</div>
	);
}
