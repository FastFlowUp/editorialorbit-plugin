/**
 * Set up two-step verification (SCR-AUTH-05): 1 Scan · 2 Enter code · 3 Save backup codes.
 * The QR code is the server's inline SVG (drawn on the site; the key never leaves it).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Checkbox,
	Dialog,
	FormField,
	Input,
	SkeletonText,
	Stepper,
} from '@editorialorbit/ui';
import { BackupCodes } from './BackupCodes';
import { digits } from './utils';

/**
 * @param {Object}   props
 * @param {boolean}  props.open     Open.
 * @param {Function} props.onClose  Close (with `true` when two-step turned on).
 * @param {Function} props.api      REST fetcher.
 * @param {string}   props.siteName Site name.
 * @param {boolean}  props.required Role requires it.
 */
export function TwoStepSetupDialog( {
	open,
	onClose,
	api,
	siteName,
	required,
} ) {
	const [ step, setStep ] = useState( 'scan' );
	const [ setup, setSetup ] = useState( null );
	const [ password, setPassword ] = useState( '' );
	const [ needPassword, setNeedPassword ] = useState( false );
	const [ code, setCode ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ codes, setCodes ] = useState( [] );
	const [ saved, setSaved ] = useState( false );
	const [ copied, setCopied ] = useState( false );
	const codeRef = useRef( null );
	// The dialog's primary action closes it when it resolves; after Turn on the codes must stay.
	const shownCodes = useRef( false );

	const start = async ( withPassword = '' ) => {
		setBusy( true );
		setError( '' );
		try {
			const data = await api( '/me/two-step/setup', {
				method: 'POST',
				data: withPassword ? { password: withPassword } : {},
			} );
			setSetup( data );
			setNeedPassword( false );
			setStep( 'scan' );
		} catch ( failure ) {
			if ( failure?.code === 'eorb_reauth_required' ) {
				setNeedPassword( true );
				if ( withPassword ) {
					setError(
						__( 'That password didn’t work.', 'editorialorbit' )
					);
				}
			} else {
				setError( failure?.message || '' );
			}
		} finally {
			setBusy( false );
		}
	};

	useEffect( () => {
		if ( open ) {
			setStep( 'scan' );
			setSetup( null );
			setCode( '' );
			setCodes( [] );
			shownCodes.current = false;
			setSaved( false );
			setPassword( '' );
			start();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- start once per opening.
	}, [ open ] );

	const confirm = async () => {
		if ( digits( code ).length !== 6 ) {
			setError( __( 'Enter the 6-digit code.', 'editorialorbit' ) );
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			const data = await api( '/me/two-step/confirm', {
				method: 'POST',
				data: { code: digits( code ) },
			} );
			shownCodes.current = true;
			setCodes( data.backup_codes || [] );
			setStep( 'codes' );
		} catch ( failure ) {
			if ( failure?.code === 'eorb_setup_expired' ) {
				setError( failure.message );
				start();
			} else {
				setError(
					failure?.message ||
						__(
							'That code didn’t work. Check the time on your phone and try the newest code.',
							'editorialorbit'
						)
				);
			}
		} finally {
			setBusy( false );
		}
	};

	const keyText = setup ? setup.key_groups.join( ' ' ) : '';
	const copyKey = () => {
		window.navigator.clipboard?.writeText( keyText.replace( /\s+/g, '' ) );
		setCopied( true );
		window.setTimeout( () => setCopied( false ), 2000 );
	};

	const steps = [
		{ id: 'scan', label: __( 'Scan', 'editorialorbit' ) },
		{ id: 'code', label: __( 'Enter code', 'editorialorbit' ) },
		{ id: 'codes', label: __( 'Save backup codes', 'editorialorbit' ) },
	];
	const current = step === 'codes' ? 'codes' : 'code';
	const isCodes = step === 'codes';

	return (
		<Dialog
			open={ open }
			onOpenChange={ ( next ) => {
				if ( next ) {
					return;
				}
				if ( shownCodes.current && ! saved ) {
					return;
				}
				onClose( shownCodes.current );
			} }
			title={ __( 'Set up two-step verification', 'editorialorbit' ) }
			size="md"
			dismissOnScrim={ ! isCodes }
			cancelLabel={
				isCodes ? undefined : __( 'Cancel', 'editorialorbit' )
			}
			initialFocus={ isCodes ? undefined : codeRef }
			primaryAction={
				isCodes
					? {
							label: __( 'Done', 'editorialorbit' ),
							// The dialog closes itself after the action; onOpenChange reports it.
							onAction: () => {},
							disabledReason: saved
								? undefined
								: __(
										'Tick “I’ve saved my backup codes” first.',
										'editorialorbit'
								  ),
					  }
					: {
							label: __( 'Turn on', 'editorialorbit' ),
							onAction: confirm,
							disabledReason:
								! setup || busy
									? __(
											'Wait for the QR code.',
											'editorialorbit'
									  )
									: undefined,
					  }
			}
			className="eo-two-step-setup"
		>
			<Stepper
				steps={ steps }
				current={ current }
				label={ __( 'Set-up steps', 'editorialorbit' ) }
				className="eo-two-step-setup__stepper"
			/>
			{ required && ! isCodes && (
				<Banner kind="info">
					{ sprintf(
						/* translators: %s: site name. */
						__(
							'%s asks everyone in your role to use two-step verification.',
							'editorialorbit'
						),
						siteName
					) }
				</Banner>
			) }
			{ needPassword && ! isCodes && (
				<form
					className="eo-two-step-setup__password"
					onSubmit={ ( event ) => {
						event.preventDefault();
						start( password );
					} }
				>
					<FormField
						label={ __( 'Your password', 'editorialorbit' ) }
						help={ __(
							'For your safety, enter your password to continue.',
							'editorialorbit'
						) }
						error={ error }
					>
						<Input
							type="password"
							value={ password }
							onChange={ setPassword }
							autoComplete="current-password"
						/>
					</FormField>
					<Button type="submit" variant="secondary" loading={ busy }>
						{ __( 'Continue', 'editorialorbit' ) }
					</Button>
				</form>
			) }
			{ ! needPassword && ! isCodes && ! setup && (
				<SkeletonText
					lines={ 4 }
					label={ __( 'Making your QR code', 'editorialorbit' ) }
				/>
			) }
			{ ! isCodes && setup && (
				<div className="eo-two-step-setup__scan">
					<div
						className="eo-two-step-setup__qr"
						// The server's own SVG: fixed markup and numbers, label escaped (QrSvg).
						// eslint-disable-next-line react/no-danger
						dangerouslySetInnerHTML={ { __html: setup.qr_svg } }
					/>
					<div className="eo-two-step-setup__key">
						<p className="eo-two-step-setup__lead">
							{ __(
								'Scan this with your authenticator app: Google Authenticator, Microsoft Authenticator, 1Password or Authy.',
								'editorialorbit'
							) }
						</p>
						<p className="eo-two-step-setup__account">
							{ setup.account_name }
						</p>
						<p className="eo-two-step-setup__hint">
							{ __(
								'Can’t scan it? Enter this key',
								'editorialorbit'
							) }
						</p>
						<p className="eo-two-step-setup__key-row">
							<code className="eo-two-step-setup__key-value">
								{ keyText }
							</code>
							<Button
								variant="tertiary"
								size="sm"
								onClick={ copyKey }
							>
								{ copied
									? __( 'Copied', 'editorialorbit' )
									: __( 'Copy', 'editorialorbit' ) }
							</Button>
						</p>
					</div>
					<FormField
						label={ __(
							'Enter the 6-digit code',
							'editorialorbit'
						) }
						error={ error }
						className="eo-two-step-setup__code"
					>
						<Input
							ref={ codeRef }
							value={ code }
							onChange={ ( value ) => {
								setCode( value );
								setError( '' );
							} }
							onKeyDown={ ( event ) => {
								if ( event.key === 'Enter' ) {
									event.preventDefault();
									confirm();
								}
							} }
							inputMode="numeric"
							autoComplete="one-time-code"
							maxLength={ 9 }
							width="auto"
						/>
					</FormField>
				</div>
			) }
			{ isCodes && (
				<div className="eo-two-step-setup__codes">
					<Banner kind="success">
						{ __(
							'Two-step verification is on.',
							'editorialorbit'
						) }
					</Banner>
					<BackupCodes codes={ codes } siteName={ siteName } />
					<Checkbox
						checked={ saved }
						onChange={ setSaved }
						label={ __(
							'I’ve saved my backup codes',
							'editorialorbit'
						) }
					/>
				</div>
			) }
		</Dialog>
	);
}
