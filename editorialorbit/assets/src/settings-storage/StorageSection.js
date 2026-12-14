/**
 * Settings › Publishing › Storage & CDN (SCR-SET-05 with the R48 UX pass; EO-SET-009,
 * EO-STO-001…009, EO-CORE-011).
 *
 * The form (`GET|PUT /settings/storage`) goes through the shell's `useSettingsForm`, so the
 * sticky save bar and the leave prompt work as on every other section. The access key and
 * secret are write-only: the section reads their masks (`secrets`) itself and sends a key only
 * when someone types one. Connection, moving files, errors and copy back use `/storage/*`
 * and poll `GET /storage/status` every few seconds while a job runs.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	EmptyState,
	Fold,
	FormField,
	IconError,
	IconSuccess,
	IconMinus,
	Input,
	ProgressBar,
	RadioGroup,
	Select,
	SettingsRow,
	SkeletonText,
	StatusPill,
	Toggle,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { apiFromBoot, errorMessage } from '../common/api';
import { readBoot } from '../common/boot';
import ErrorsDialog from './ErrorsDialog';
import {
	advancedHasError,
	connectionSummary,
	errorSummaryTitle,
	errorsText,
	fieldId,
	jobProgress,
	jobRunning,
	localFilesText,
	maskedSecret,
	pausedBanner,
	prefillFor,
	providerName,
	providerOptions,
	regionChanges,
	stepRows,
	summaryItems,
	testValues,
} from './model';

/** How often the status is read while a job runs. */
export const POLL_MS = 4000;

/**
 * A settings row that holds more than one control (status, progress): the same look as
 * SettingsRow, without a `<label>` pointing at one input.
 *
 * @param {Object} props
 * @param {string} props.label    Row name.
 * @param {*}      [props.help]   Sentence under the name.
 * @param {*}      props.children Row content.
 */
function InfoRow( { label, help, children } ) {
	return (
		<div className="eo-form-field eo-form-field--settings-row eo-storage__info-row">
			<div className="eo-form-field__aside">
				<div className="eo-form-field__header">
					<span className="eo-form-field__label">{ label }</span>
				</div>
				{ help && <p className="eo-form-field__help">{ help }</p> }
			</div>
			<div className="eo-form-field__main">{ children }</div>
		</div>
	);
}

/**
 * The connection status pill.
 *
 * @param {Object} props
 * @param {Object} props.summary connectionSummary().
 */
function ConnectionPill( { summary } ) {
	if ( summary.state === 'connected' ) {
		return <StatusPill status="approved" label={ summary.label } />;
	}
	if ( summary.state === 'failed' || summary.state === 'keys' ) {
		return <StatusPill flag="couldnt-publish" label={ summary.label } />;
	}
	return <StatusPill status="draft" label={ summary.label } />;
}

const STEP_ICONS = {
	passed: IconSuccess,
	failed: IconError,
	skipped: IconMinus,
};

/**
 * What the last check found, shown only when a step failed (R48).
 *
 * @param {Object} props
 * @param {Array}  props.steps `steps` from `POST /storage/test`.
 */
function TestSteps( { steps } ) {
	const rows = stepRows( steps );
	return (
		<ol
			className="eo-storage__steps"
			aria-label={ __( 'Connection check', 'editorialorbit' ) }
		>
			{ rows.map( ( row ) => {
				const Icon = STEP_ICONS[ row.state ];
				return (
					<li
						key={ row.id }
						className={ `eo-storage__step eo-storage__step--${ row.state }` }
					>
						<Icon
							size={ 16 }
							aria-hidden="true"
							className="eo-storage__step-icon"
						/>
						<div className="eo-storage__step-body">
							<span className="eo-storage__step-name">
								{ row.name }
								<span className="eo-storage__step-word">
									{ row.word }
								</span>
								{ row.state === 'failed' && row.code && (
									<code className="eo-storage__code">
										{ row.code }
									</code>
								) }
							</span>
							{ row.state === 'failed' &&
								( row.message || row.hint ) && (
									<span className="eo-storage__step-hint">
										{ [ row.message, row.hint ]
											.filter( Boolean )
											.join( ' ' ) }
									</span>
								) }
						</div>
					</li>
				);
			} ) }
		</ol>
	);
}

/**
 * A background job's progress with its buttons.
 *
 * @param {Object}   props
 * @param {Object}   props.job      `{state, done, remaining, failed, eta_seconds}`.
 * @param {string}   props.label    ProgressBar name.
 * @param {string}   props.verb     "moved" or "copied".
 * @param {string}   props.busy     The action in flight, or ''.
 * @param {Function} props.onAction `( action ) => void`.
 */
function JobProgress( { job, label, verb, busy, onAction } ) {
	const progress = jobProgress( job, verb );
	return (
		<div className="eo-storage__job">
			<div className="eo-storage__meter">
				<ProgressBar
					label={ label }
					value={ progress.value }
					max={ Math.max( 1, progress.max ) }
					valueText={ progress.valueText }
					tone={ progress.paused ? 'paused' : 'default' }
					variant={
						job.state === 'done' && ! job.failed
							? 'success'
							: 'default'
					}
					className="eo-storage__bar"
				/>
				<span className="eo-storage__meter-text">
					{ progress.line }
				</span>
			</div>
			{ ( progress.running || progress.paused ) && (
				<div className="eo-storage__actions">
					{ progress.running ? (
						<Button
							variant="secondary"
							size="sm"
							loading={ busy === 'pause' }
							onClick={ () => onAction( 'pause' ) }
						>
							{ __( 'Pause', 'editorialorbit' ) }
						</Button>
					) : (
						<Button
							variant="secondary"
							size="sm"
							loading={ busy === 'resume' }
							onClick={ () => onAction( 'resume' ) }
						>
							{ __( 'Resume', 'editorialorbit' ) }
						</Button>
					) }
					<Button
						variant="tertiary"
						size="sm"
						loading={ busy === 'cancel' }
						onClick={ () => onAction( 'cancel' ) }
					>
						{ __( 'Stop', 'editorialorbit' ) }
					</Button>
				</div>
			) }
		</div>
	);
}

/**
 * A write-only key field: shows `••••••••3F9A` until someone types a new one; read-only
 * with "Set in wp-config.php" when a constant sets it (EO-STO-002, EO-STO-003).
 *
 * @param {Object}   props
 * @param {string}   props.name       Field key.
 * @param {string}   props.label      Label.
 * @param {Object}   props.mask       `{set, last4, locked, unavailable}`.
 * @param {boolean}  props.locked     Set by a constant.
 * @param {string}   props.value      Typed value.
 * @param {string}   [props.error]    Inline error.
 * @param {Function} props.onChange   `( text ) => void`.
 * @param {Object}   [props.inputRef] Ref for focus.
 */
function SecretField( {
	name,
	label,
	mask,
	locked,
	value,
	error,
	onChange,
	inputRef,
} ) {
	const masked = maskedSecret( mask );
	let help;
	if ( locked ) {
		help = __( 'Set in wp-config.php', 'editorialorbit' );
	} else if ( mask?.unavailable ) {
		help = __(
			'The saved key can’t be read since the site’s security keys changed. Enter it again.',
			'editorialorbit'
		);
	} else if ( mask?.set ) {
		help = __(
			'Saved. Leave it empty to keep it, or type a new one.',
			'editorialorbit'
		);
	} else {
		help = __(
			'Stored encrypted. It’s never shown again.',
			'editorialorbit'
		);
	}
	return (
		<SettingsRow
			label={ label }
			help={ help }
			error={ error }
			id={ fieldId( name ) }
		>
			<Input
				ref={ inputRef }
				type={ locked ? 'text' : 'password' }
				variant="mono"
				autoComplete="new-password"
				spellCheck={ false }
				value={ locked ? masked : value || '' }
				placeholder={ locked ? '' : masked }
				readOnly={ locked }
				invalid={ Boolean( error ) }
				suffix={
					locked ? (
						<Badge tone="neutral">
							{ __( 'wp-config.php', 'editorialorbit' ) }
						</Badge>
					) : undefined
				}
				onChange={ ( text ) => onChange( text || undefined ) }
			/>
		</SettingsRow>
	);
}

/**
 * Masks of the write-only keys, read again after every save.
 *
 * @param {Function} api   REST client.
 * @param {boolean}  ready The form has loaded.
 * @return {[Object, Function]} Masks and reload.
 */
function useSecrets( api, ready ) {
	const [ secrets, setSecrets ] = useState( {} );
	const load = useCallback( async () => {
		try {
			const response = await api( '/settings/storage' );
			setSecrets( response?.secrets || {} );
		} catch {
			// The form shows the load error.
		}
	}, [ api ] );
	useEffect( () => {
		if ( ready ) {
			load();
		}
	}, [ ready, load ] );
	return [ secrets, load ];
}

/**
 * `GET /storage/status`, polled while a job runs.
 *
 * @param {Function} api REST client.
 * @return {{status: Object|null, error: string, reload: Function}} State.
 */
export function useStorageStatus( api ) {
	const [ status, setStatus ] = useState(
		() => window.eorbStorage?.status || null
	);
	const [ error, setError ] = useState( '' );
	const reload = useCallback( async () => {
		try {
			setStatus( await api( '/storage/status' ) );
			setError( '' );
		} catch ( failure ) {
			setError( errorMessage( failure ) );
		}
	}, [ api ] );

	useEffect( () => {
		reload();
	}, [ reload ] );

	const running = jobRunning( status );
	useEffect( () => {
		if ( ! running ) {
			return undefined;
		}
		const timer = window.setInterval( reload, POLL_MS );
		return () => window.clearInterval( timer );
	}, [ running, reload ] );

	return { status, error, reload };
}

/**
 * A stand-in when the Settings shell didn't share its form hook (shouldn't happen).
 *
 * @return {Object} An error form.
 */
function useMissingForm() {
	return {
		status: 'error',
		values: {},
		locked: {},
		errors: {},
		loadError: __(
			'Settings didn’t finish loading. Reload the page.',
			'editorialorbit'
		),
		saving: false,
		changed: [],
		reload: () => window.location.reload(),
		setValue: () => {},
	};
}

/**
 * The section.
 */
export default function StorageSection() {
	const api = useMemo( () => apiFromBoot(), [] );
	const boot = useMemo( () => readBoot(), [] );
	const toast = useToast();
	const confirm = useConfirm();
	const useSettingsForm =
		window.editorialOrbit?.settings?.useSettingsForm || useMissingForm;
	const form = useSettingsForm( 'storage', {
		savedMessage: __( 'Settings saved', 'editorialorbit' ),
	} );
	const { values, locked, errors, setValue } = form;
	const ready = form.status === 'ready';
	const [ secrets, reloadSecrets ] = useSecrets( api, ready );
	const { status, error: statusError, reload } = useStorageStatus( api );

	const [ test, setTest ] = useState( { busy: false, result: null } );
	const [ busy, setBusy ] = useState( '' );
	const [ errorsOpen, setErrorsOpen ] = useState( false );
	const [ advancedOpen, setAdvancedOpen ] = useState( false );
	const accessKeyRef = useRef( null );

	// After a save: read the key masks and the status again.
	const wasSaving = useRef( false );
	useEffect( () => {
		if ( wasSaving.current && ! form.saving ) {
			reloadSecrets();
			reload();
		}
		wasSaving.current = form.saving;
	}, [ form.saving, reloadSecrets, reload ] );

	// Errors in the Advanced fields open it.
	const advancedError = advancedHasError( errors );
	useEffect( () => {
		if ( advancedError ) {
			setAdvancedOpen( true );
		}
	}, [ advancedError ] );

	const isLocked = ( key ) =>
		Object.prototype.hasOwnProperty.call( locked || {}, key );
	const setMany = ( changes ) => {
		for ( const [ key, value ] of Object.entries( changes ) ) {
			setValue( key, value );
		}
	};

	const runTest = async () => {
		setTest( { busy: true, result: null } );
		try {
			const result = await api( '/storage/test', {
				method: 'POST',
				data: { values: testValues( values, form.changed ) },
			} );
			setTest( { busy: false, result } );
			if ( result?.passed ) {
				toast.show( {
					variant: 'success',
					message: __( 'Connection works', 'editorialorbit' ),
				} );
			}
		} catch ( failure ) {
			setTest( { busy: false, result: null } );
			toast.show( {
				variant: 'error',
				message: errorMessage( failure ),
			} );
		}
		reload();
	};

	const act = async ( path, action, done ) => {
		setBusy( `${ path }:${ action }` );
		try {
			await api( path, { method: 'POST', data: { action } } );
			if ( done ) {
				toast.show( { variant: 'success', message: done } );
			}
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message:
					failure?.code === 'eorb_test_required'
						? __( 'Run Test connection first', 'editorialorbit' )
						: errorMessage( failure ),
			} );
		} finally {
			setBusy( '' );
			reload();
		}
	};

	const bulk = ( action ) =>
		act(
			'/storage/bulk-offload',
			action,
			action === 'start'
				? __( 'Move existing files started', 'editorialorbit' )
				: ''
		);

	const copyBack = async ( action ) => {
		if ( action === 'start' ) {
			const ok = await confirm( {
				title: __(
					'Copy files back to this server?',
					'editorialorbit'
				),
				description: __(
					'Every file that’s only in storage is downloaded to this server in the background. Files stay in storage and their addresses keep working.',
					'editorialorbit'
				),
				confirmLabel: __( 'Copy back', 'editorialorbit' ),
			} );
			if ( ! ok ) {
				return;
			}
		}
		await act(
			'/storage/copy-back',
			action,
			action === 'start'
				? __( 'Copy back started', 'editorialorbit' )
				: ''
		);
	};

	const resume = async () => {
		setBusy( 'resume' );
		try {
			await api( '/storage/resume', { method: 'POST' } );
			toast.show( {
				variant: 'success',
				message: __( 'Moving files resumed', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message:
					failure?.code === 'eorb_test_required'
						? __( 'Run Test connection first', 'editorialorbit' )
						: errorMessage( failure ),
			} );
		} finally {
			setBusy( '' );
			reload();
		}
	};

	const reenterKeys = () => {
		setAdvancedOpen( true );
		window.setTimeout( () => accessKeyRef.current?.focus(), 50 );
	};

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

	if ( ! ready ) {
		return (
			<div className="eo-storage">
				<Card>
					<SkeletonText
						lines={ 4 }
						label={ __( 'Loading settings', 'editorialorbit' ) }
					/>
				</Card>
				<Card>
					<SkeletonText lines={ 5 } />
				</Card>
			</div>
		);
	}

	const provider = values.provider || 'aws';
	const summary = connectionSummary( status, provider );
	const testPassed = Boolean( status?.last_test?.passed );
	const offloadLockedOff = ! testPassed && ! values.offload_enabled;
	const failedSteps =
		test.result && ! test.result.passed ? test.result.steps : null;
	const paused = pausedBanner( status );
	const bulkJob = status?.bulk || { state: 'idle' };
	const copyJob = status?.copy_back || { state: 'idle' };
	const showBulk = [ 'running', 'paused' ].includes( bulkJob.state );
	const localOnly = Number( status?.totals?.local_only ) || 0;
	const showCopyBack =
		localOnly > 0 || [ 'running', 'paused' ].includes( copyJob.state );
	const errorCount = Number( status?.errors ) || 0;
	const labels = {
		provider: __( 'Storage provider', 'editorialorbit' ),
		offload_enabled: __( 'Move new uploads to storage', 'editorialorbit' ),
		offload_mode: __( 'Keep a copy on this server', 'editorialorbit' ),
		access_key: __( 'Access key', 'editorialorbit' ),
		secret: __( 'Secret key', 'editorialorbit' ),
		bucket: __( 'Storage space name', 'editorialorbit' ),
		endpoint: __( 'Storage address', 'editorialorbit' ),
		region: __( 'Region', 'editorialorbit' ),
		path_prefix: __( 'Folder in storage', 'editorialorbit' ),
		path_style: __( 'Path-style addresses', 'editorialorbit' ),
		send_acl: __( 'Mark files as public', 'editorialorbit' ),
		cdn_url: __( 'CDN address', 'editorialorbit' ),
		cache_control: __( 'Cache-Control header', 'editorialorbit' ),
	};
	const summaryList = summaryItems( errors, labels );
	const privacyUrl = `${ boot.adminUrl || '' }options-privacy.php`;
	const text = ( key, extra = {} ) => (
		<Input
			variant="mono"
			value={ String( values[ key ] ?? '' ) }
			readOnly={ isLocked( key ) }
			invalid={ Boolean( errors[ key ] ) }
			spellCheck={ false }
			suffix={
				isLocked( key ) ? (
					<Badge tone="neutral">
						{ __( 'wp-config.php', 'editorialorbit' ) }
					</Badge>
				) : undefined
			}
			onChange={ ( next ) => setValue( key, next ) }
			{ ...extra }
		/>
	);
	const lockHelp = ( key, help ) =>
		isLocked( key ) ? __( 'Set in wp-config.php', 'editorialorbit' ) : help;

	return (
		<div className="eo-storage">
			{ summaryList.length > 0 && (
				<FormField.ErrorSummary
					title={ errorSummaryTitle( summaryList.length ) }
					errors={ summaryList }
				/>
			) }

			{ statusError && (
				<Banner
					kind="error"
					actions={
						<Button variant="secondary" onClick={ reload }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ statusError }
				</Banner>
			) }

			{ paused && (
				<Banner
					kind="error"
					title={ paused.title }
					actions={
						paused.reenter ? (
							<Button variant="secondary" onClick={ reenterKeys }>
								{ __( 'Re-enter your keys', 'editorialorbit' ) }
							</Button>
						) : (
							<>
								<Button
									variant="secondary"
									onClick={ reenterKeys }
								>
									{ __(
										'Check your keys',
										'editorialorbit'
									) }
								</Button>
								<Button
									variant="tertiary"
									loading={ busy === 'resume' }
									onClick={ resume }
								>
									{ __( 'Resume', 'editorialorbit' ) }
								</Button>
							</>
						)
					}
				>
					{ paused.text }
				</Banner>
			) }

			<Card
				as="section"
				title={ __( 'Connection', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-storage__card"
			>
				<InfoRow
					label={ __( 'Status', 'editorialorbit' ) }
					help={ __(
						'We upload, read and delete a small test file to make sure it works.',
						'editorialorbit'
					) }
				>
					{ summary.state === 'incomplete' && ! status?.configured ? (
						<EmptyState
							size="inline"
							message={ __(
								'Storage isn’t connected yet. Add your storage details to move media off this server.',
								'editorialorbit'
							) }
							action={
								<Button
									variant="secondary"
									onClick={ reenterKeys }
								>
									{ __(
										'Connect storage',
										'editorialorbit'
									) }
								</Button>
							}
						/>
					) : (
						<div className="eo-storage__status" aria-live="polite">
							<ConnectionPill summary={ summary } />
							<span className="eo-storage__muted">
								{ summary.detail }
							</span>
						</div>
					) }
					<div className="eo-storage__actions">
						<Button
							variant="secondary"
							size="sm"
							loading={ test.busy }
							onClick={ runTest }
						>
							{ __( 'Check connection', 'editorialorbit' ) }
						</Button>
					</div>
					{ failedSteps && <TestSteps steps={ failedSteps } /> }
				</InfoRow>
				<SettingsRow
					label={ labels.provider }
					help={ lockHelp(
						'provider',
						__(
							'Amazon S3 and other S3-compatible services also work.',
							'editorialorbit'
						)
					) }
					error={ errors.provider }
					id={ fieldId( 'provider' ) }
				>
					<Select
						value={ provider }
						options={ providerOptions() }
						disabled={ isLocked( 'provider' ) }
						invalid={ Boolean( errors.provider ) }
						onChange={ ( next ) => {
							if ( next !== 'cloud' ) {
								setMany( prefillFor( next, values, locked ) );
							}
						} }
					/>
				</SettingsRow>
			</Card>

			<Card
				as="section"
				title={ __( 'Files', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-storage__card"
			>
				<SettingsRow
					label={ labels.offload_enabled }
					help={
						offloadLockedOff
							? __(
									'Run Test connection first',
									'editorialorbit'
							  )
							: __(
									'New images and files go to storage as they’re uploaded.',
									'editorialorbit'
							  )
					}
					error={ errors.offload_enabled }
					id={ fieldId( 'offload_enabled' ) }
				>
					<Toggle
						label={
							values.offload_enabled
								? __( 'On', 'editorialorbit' )
								: __( 'Off', 'editorialorbit' )
						}
						checked={ Boolean( values.offload_enabled ) }
						disabled={ offloadLockedOff }
						onChange={ ( on ) => setValue( 'offload_enabled', on ) }
					/>
				</SettingsRow>
				<SettingsRow
					label={ labels.offload_mode }
					help={ __(
						'Removing copies saves space on your server.',
						'editorialorbit'
					) }
					error={ errors.offload_mode }
					id={ fieldId( 'offload_mode' ) }
				>
					<RadioGroup
						aria-label={ labels.offload_mode }
						value={ values.offload_mode || 'keep_local' }
						onChange={ ( next ) =>
							setValue( 'offload_mode', next )
						}
						options={ [
							{
								value: 'keep_local',
								label: __(
									'Yes, keep a copy',
									'editorialorbit'
								),
							},
							{
								value: 'remove_local',
								label: __(
									'No, remove it after it’s moved',
									'editorialorbit'
								),
							},
						] }
					/>
				</SettingsRow>
				<InfoRow
					label={ __(
						'Files already on this server',
						'editorialorbit'
					) }
					help={ __(
						'Moving runs in the background. You can keep working.',
						'editorialorbit'
					) }
				>
					{ showBulk ? (
						<JobProgress
							job={ bulkJob }
							label={ __( 'Moving files', 'editorialorbit' ) }
							verb="moved"
							busy={
								busy.startsWith( '/storage/bulk-offload:' )
									? busy.split( ':' )[ 1 ]
									: ''
							}
							onAction={ bulk }
						/>
					) : (
						<div className="eo-storage__job">
							<span className="eo-storage__muted">
								{ localFilesText( status?.totals ) }
							</span>
							<div className="eo-storage__actions">
								<Button
									variant="secondary"
									size="sm"
									loading={
										busy === '/storage/bulk-offload:start'
									}
									disabled={ ! testPassed }
									disabledReason={ __(
										'Run Test connection first',
										'editorialorbit'
									) }
									onClick={ () => bulk( 'start' ) }
								>
									{ __(
										'Move existing files',
										'editorialorbit'
									) }
								</Button>
							</div>
						</div>
					) }
					{ errorCount > 0 && (
						<p className="eo-storage__errors-line">
							{ errorsText( errorCount ) }
							{ ' · ' }
							<Button
								variant="link"
								onClick={ () => setErrorsOpen( true ) }
							>
								{ __( 'See why', 'editorialorbit' ) }
							</Button>
						</p>
					) }
				</InfoRow>
				{ showCopyBack && (
					<InfoRow
						label={ __( 'Copy back to server', 'editorialorbit' ) }
						help={ __(
							'Bring files that are only in storage back to this server, for example before you turn storage off.',
							'editorialorbit'
						) }
					>
						{ [ 'running', 'paused' ].includes( copyJob.state ) ? (
							<JobProgress
								job={ copyJob }
								label={ __(
									'Copying files back',
									'editorialorbit'
								) }
								verb="copied"
								busy={
									busy.startsWith( '/storage/copy-back:' )
										? busy.split( ':' )[ 1 ]
										: ''
								}
								onAction={ copyBack }
							/>
						) : (
							<div className="eo-storage__job">
								<span className="eo-storage__muted">
									{ sprintf(
										/* translators: %s: number of files. */
										__(
											'%s files are only in storage.',
											'editorialorbit'
										),
										new Intl.NumberFormat().format(
											localOnly
										)
									) }
								</span>
								<div className="eo-storage__actions">
									<Button
										variant="secondary"
										size="sm"
										loading={
											busy === '/storage/copy-back:start'
										}
										onClick={ () => copyBack( 'start' ) }
									>
										{ __(
											'Copy back to server',
											'editorialorbit'
										) }
									</Button>
								</div>
							</div>
						) }
					</InfoRow>
				) }
			</Card>

			<Fold
				title={ __( 'Advanced', 'editorialorbit' ) }
				summary={ __(
					'Access keys, storage space, addresses',
					'editorialorbit'
				) }
				headingLevel={ 2 }
				open={ advancedOpen }
				onOpenChange={ setAdvancedOpen }
				className="eo-storage__advanced"
			>
				<div className="eo-storage__rows">
					<SecretField
						name="access_key"
						label={ labels.access_key }
						mask={ secrets.access_key }
						locked={
							isLocked( 'access_key' ) ||
							Boolean( secrets.access_key?.locked )
						}
						value={ values.access_key }
						error={ errors.access_key }
						inputRef={ accessKeyRef }
						onChange={ ( next ) => setValue( 'access_key', next ) }
					/>
					<SecretField
						name="secret"
						label={ labels.secret }
						mask={ secrets.secret }
						locked={
							isLocked( 'secret' ) ||
							Boolean( secrets.secret?.locked )
						}
						value={ values.secret }
						error={ errors.secret }
						onChange={ ( next ) => setValue( 'secret', next ) }
					/>
					<SettingsRow
						label={ labels.bucket }
						help={ lockHelp(
							'bucket',
							__(
								'The bucket your files go into. 3 to 63 lower-case letters, numbers, dots or hyphens.',
								'editorialorbit'
							)
						) }
						error={ errors.bucket }
						id={ fieldId( 'bucket' ) }
					>
						{ text( 'bucket' ) }
					</SettingsRow>
					<SettingsRow
						label={ labels.endpoint }
						help={ lockHelp(
							'endpoint',
							provider === 'r2'
								? __(
										'Replace <account> with your Cloudflare account ID.',
										'editorialorbit'
								  )
								: __(
										'The https:// address of your storage service.',
										'editorialorbit'
								  )
						) }
						error={ errors.endpoint }
						id={ fieldId( 'endpoint' ) }
					>
						{ text( 'endpoint', {
							type: 'url',
							width: 'wide',
							placeholder: 'https://',
						} ) }
					</SettingsRow>
					<SettingsRow
						label={ labels.region }
						help={ lockHelp(
							'region',
							__(
								'For example eu-west-2, or auto for Cloudflare R2.',
								'editorialorbit'
							)
						) }
						error={ errors.region }
						id={ fieldId( 'region' ) }
					>
						<Input
							variant="mono"
							width="auto"
							value={ String( values.region ?? '' ) }
							readOnly={ isLocked( 'region' ) }
							invalid={ Boolean( errors.region ) }
							spellCheck={ false }
							onChange={ ( next ) =>
								setMany( regionChanges( next, values, locked ) )
							}
						/>
					</SettingsRow>
					<SettingsRow
						label={ labels.path_prefix }
						help={ lockHelp(
							'path_prefix',
							__(
								'Files are stored under this folder. Leave empty for wp-content/uploads/.',
								'editorialorbit'
							)
						) }
						error={ errors.path_prefix }
						id={ fieldId( 'path_prefix' ) }
					>
						{ text( 'path_prefix', {
							placeholder: 'wp-content/uploads/',
						} ) }
					</SettingsRow>
					<SettingsRow
						label={ labels.path_style }
						help={ lockHelp(
							'path_style',
							__(
								'Put the storage space name in the path instead of the host name. Cloudflare R2 and MinIO need it.',
								'editorialorbit'
							)
						) }
						error={ errors.path_style }
						id={ fieldId( 'path_style' ) }
					>
						<Toggle
							label={
								values.path_style
									? __( 'On', 'editorialorbit' )
									: __( 'Off', 'editorialorbit' )
							}
							checked={ Boolean( values.path_style ) }
							disabled={ isLocked( 'path_style' ) }
							onChange={ ( on ) => setValue( 'path_style', on ) }
						/>
					</SettingsRow>
					<SettingsRow
						label={ labels.send_acl }
						help={ __(
							'Sends a public-read flag with each file. Turn it off when the storage space is public already or doesn’t allow flags (Cloudflare R2).',
							'editorialorbit'
						) }
						error={ errors.send_acl }
						id={ fieldId( 'send_acl' ) }
					>
						<Toggle
							label={
								values.send_acl
									? __( 'On', 'editorialorbit' )
									: __( 'Off', 'editorialorbit' )
							}
							checked={ Boolean( values.send_acl ) }
							onChange={ ( on ) => setValue( 'send_acl', on ) }
						/>
					</SettingsRow>
					<SettingsRow
						label={ labels.cdn_url }
						help={ lockHelp(
							'cdn_url',
							__(
								'Files are served from this address. Leave empty to use the storage address.',
								'editorialorbit'
							)
						) }
						error={ errors.cdn_url }
						id={ fieldId( 'cdn_url' ) }
					>
						{ text( 'cdn_url', {
							type: 'url',
							width: 'wide',
							placeholder: 'https://',
						} ) }
					</SettingsRow>
					<SettingsRow
						label={ labels.cache_control }
						help={ __(
							'How long browsers and the CDN keep each file.',
							'editorialorbit'
						) }
						error={ errors.cache_control }
						id={ fieldId( 'cache_control' ) }
					>
						{ text( 'cache_control', {
							width: 'wide',
							maxLength: 200,
						} ) }
					</SettingsRow>
				</div>
			</Fold>

			<p className="eo-storage__privacy">
				{ sprintf(
					/* translators: %s: storage provider, e.g. "Cloudflare R2". */
					__(
						'Media files are sent to %s. Mention this on your privacy page.',
						'editorialorbit'
					),
					providerName( provider )
				) }{ ' ' }
				<a href={ privacyUrl }>
					{ __( 'Privacy page', 'editorialorbit' ) }
				</a>
			</p>

			<ErrorsDialog
				open={ errorsOpen }
				onOpenChange={ setErrorsOpen }
				api={ api }
				onChanged={ reload }
			/>
		</div>
	);
}
