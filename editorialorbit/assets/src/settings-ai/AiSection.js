/**
 * Settings › AI (SCR-SET-06 with the R48 UX pass).
 *
 * The provider, keys, cap and switches save with the shell's `useSettingsForm( 'ai' )`
 * (`GET|PUT /settings/ai`), so the sticky save bar and the leave prompt work as on every other
 * section. Keys are write-only: the masks come from `secrets`, and a key is sent only when
 * someone types one. The brand voice card saves on its own (`PUT /ai/brand-voice`), the
 * usage card reads `GET /ai/usage`.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	Fold,
	Input,
	RadioGroup,
	SegmentedControl,
	Select,
	SettingsRow,
	SkeletonText,
	StatusPill,
	Toggle,
} from '@editorialorbit/ui';
import { apiFromBoot, errorMessage } from '../common/api';
import { BrandVoiceCard } from './BrandVoiceCard';
import { UsageCard } from './UsageCard';
import {
	FEATURES,
	capError,
	capText,
	featureNames,
	keyField,
	maskedKey,
	providerOptions,
	vendorName,
} from './model';

/**
 * A stand-in when the Settings shell didn't share its form hook.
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
 * The key masks from `GET /settings/ai`.
 *
 * @param {Function} api   REST client.
 * @param {boolean}  ready The form loaded.
 * @return {[Object, Function]} Masks and a reload.
 */
function useSecrets( api, ready ) {
	const [ secrets, setSecrets ] = useState( {} );
	const load = useCallback( async () => {
		try {
			const response = await api( '/settings/ai' );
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
 * The models a provider offers (`GET /ai/models`).
 *
 * @param {Function} api      REST client.
 * @param {string}   provider Provider.
 * @param {number}   version  Changes to reload.
 * @return {{models: Array, error: string, loading: boolean}} State.
 */
function useModels( api, provider, version ) {
	const [ state, setState ] = useState( {
		models: [],
		error: '',
		loading: true,
	} );
	useEffect( () => {
		let alive = true;
		setState( ( current ) => ( { ...current, loading: true, error: '' } ) );
		api( `/ai/models?provider=${ encodeURIComponent( provider ) }` )
			.then( ( models ) => {
				if ( alive ) {
					setState( {
						models: Array.isArray( models ) ? models : [],
						error: '',
						loading: false,
					} );
				}
			} )
			.catch( ( failure ) => {
				if ( alive ) {
					setState( {
						models: [],
						error: errorMessage( failure ),
						loading: false,
					} );
				}
			} );
		return () => {
			alive = false;
		};
	}, [ api, provider, version ] );
	return state;
}

/**
 * The key row.
 *
 * @param {Object}   props
 * @param {string}   props.field    `anthropic_key` or `openai_key`.
 * @param {Object}   props.mask     `{set, last4, locked, unavailable}`.
 * @param {boolean}  props.locked   Set by a constant.
 * @param {string}   props.value    Typed value.
 * @param {string}   props.error    Inline error.
 * @param {Function} props.onChange Setter.
 */
function KeyRow( { field, mask, locked, value, error, onChange } ) {
	const masked = maskedKey( mask );
	let help = __(
		'Stored encrypted. It’s never shown again.',
		'editorialorbit'
	);
	if ( locked ) {
		help = __( 'Set in wp-config.php', 'editorialorbit' );
	} else if ( mask?.unavailable ) {
		help = __(
			'The saved key can’t be read since the site’s security keys changed. Re-enter your keys.',
			'editorialorbit'
		);
	} else if ( mask?.set ) {
		help = __(
			'Saved. Leave it empty to keep it, or paste a new one.',
			'editorialorbit'
		);
	}
	return (
		<SettingsRow
			label={ __( 'Your API key', 'editorialorbit' ) }
			help={ help }
			error={ error }
			id={ `eo-ai-${ field }` }
		>
			<Input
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
 * The section.
 */
export default function AiSection() {
	const api = useMemo( () => apiFromBoot(), [] );
	const boot = useMemo( () => window.eorbAi || {}, [] );
	const useSettingsForm =
		window.editorialOrbit?.settings?.useSettingsForm || useMissingForm;
	const form = useSettingsForm( 'ai', {
		savedMessage: __( 'Settings saved', 'editorialorbit' ),
	} );
	const { values, locked, errors, setValue } = form;
	const ready = form.status === 'ready';
	const [ secrets, reloadSecrets ] = useSecrets( api, ready );
	const [ test, setTest ] = useState( { busy: false, result: null } );
	const [ modelsVersion, setModelsVersion ] = useState( 0 );
	const [ usageVersion, setUsageVersion ] = useState( 0 );
	const provider = values.provider || 'anthropic';
	const models = useModels( api, provider, modelsVersion );

	// After a save: masks, models and the meter again.
	const [ wasSaving, setWasSaving ] = useState( false );
	useEffect( () => {
		if ( wasSaving && ! form.saving ) {
			reloadSecrets();
			setModelsVersion( ( n ) => n + 1 );
			setUsageVersion( ( n ) => n + 1 );
		}
		setWasSaving( form.saving );
	}, [ form.saving, wasSaving, reloadSecrets ] );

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
			<div className="eo-ai-settings">
				<Card>
					<SkeletonText lines={ 4 } />
				</Card>
				<Card>
					<SkeletonText lines={ 3 } />
				</Card>
			</div>
		);
	}

	const isLocked = ( key ) =>
		Object.prototype.hasOwnProperty.call( locked || {}, key );
	const key = keyField( provider );
	const keyMask = key ? secrets[ key ] : null;
	const keyLocked = key
		? isLocked( key ) || Boolean( keyMask?.locked )
		: false;
	const hasKey =
		! key ||
		keyLocked ||
		Boolean( keyMask?.set ) ||
		Boolean( values[ key ] );
	const unsaved = form.changed?.length > 0;
	const names = featureNames();

	const runTest = async () => {
		setTest( { busy: true, result: null } );
		try {
			const result = await api( '/ai/test', {
				method: 'POST',
				data: { provider },
			} );
			setTest( { busy: false, result } );
		} catch ( failure ) {
			setTest( {
				busy: false,
				result: { connected: false, message: errorMessage( failure ) },
			} );
		}
	};

	const modelOptions = models.models.map( ( model ) => ( {
		value: model.id,
		label:
			model.name +
			( model.supports_images
				? ''
				: ` · ${ __( 'no images', 'editorialorbit' ) }` ),
	} ) );
	const modelFor = ( feature ) =>
		values.models?.[ feature ]?.[ provider ] || '';
	const setModel = ( feature, model ) =>
		setValue( 'models', {
			...( values.models || {} ),
			[ feature ]: {
				...( values.models?.[ feature ] || {} ),
				[ provider ]: model,
			},
		} );
	const capType = values.cap_type || 'none';
	const capValueError = errors.cap_value || capError( values.cap_value );

	return (
		<div className="eo-ai-settings">
			{ ! hasKey && (
				<Banner kind="info">
					{ __(
						'No AI account connected. Add your API key to turn on AI suggestions.',
						'editorialorbit'
					) }
				</Banner>
			) }

			<Card
				title={ __( 'AI provider', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-ai-settings__card"
			>
				<RadioGroup
					label={ __( 'Who answers', 'editorialorbit' ) }
					variant="card"
					value={ provider }
					onChange={ ( next ) => {
						setValue( 'provider', next );
						setTest( { busy: false, result: null } );
					} }
					options={ providerOptions( boot ) }
				/>
				{ key && (
					<KeyRow
						field={ key }
						mask={ keyMask }
						locked={ keyLocked }
						value={ values[ key ] }
						error={ errors[ key ] }
						onChange={ ( next ) => setValue( key, next ) }
					/>
				) }
				<div className="eo-ai-settings__test">
					<Button
						variant="secondary"
						onClick={ runTest }
						loading={ test.busy }
						disabled={ unsaved || ! hasKey }
						disabledReason={
							unsaved
								? __(
										'Save your changes, then test.',
										'editorialorbit'
								  )
								: undefined
						}
					>
						{ __( 'Test', 'editorialorbit' ) }
					</Button>
					{ test.result?.connected && (
						<StatusPill
							status="approved"
							label={ sprintf(
								/* translators: %s: model name. */
								__( 'Connected · %s', 'editorialorbit' ),
								test.result.model
							) }
						/>
					) }
					{ test.result && ! test.result.connected && (
						<span className="eo-ai-settings__error" role="alert">
							{ test.result.message }
						</span>
					) }
				</div>
				<p className="eo-ai-settings__privacy">
					{ sprintf(
						/* translators: %s: the AI company or service. */
						__(
							'AI calls send only the content you select to %s. Nothing is published without a person.',
							'editorialorbit'
						),
						vendorName( provider )
					) }{ ' ' }
					{ boot.privacyUrl && (
						<a href={ boot.privacyUrl }>
							{ __( 'Privacy policy', 'editorialorbit' ) }
						</a>
					) }
				</p>
			</Card>

			<BrandVoiceCard
				api={ api }
				tones={ boot.tones || [] }
				checkOnSubmit={ values.check_on_submit !== false }
				onCheckOnSubmit={ ( on ) => setValue( 'check_on_submit', on ) }
			/>

			<Card
				title={ __( 'Monthly spending limit', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-ai-settings__card"
			>
				<SettingsRow
					label={ __( 'Limit by', 'editorialorbit' ) }
					help={ lockHelp(
						isLocked( 'cap_type' ),
						__(
							'Counted from the 1st of each month in the site’s time zone. AI stops for the month when it’s reached.',
							'editorialorbit'
						)
					) }
					id="eo-ai-cap-type"
				>
					<SegmentedControl
						label={ __( 'Limit by', 'editorialorbit' ) }
						value={ capType }
						disabled={ isLocked( 'cap_type' ) }
						onChange={ ( next ) => setValue( 'cap_type', next ) }
						options={ [
							{
								value: 'none',
								label: __( 'No limit', 'editorialorbit' ),
							},
							{
								value: 'cost',
								label: __( 'US dollars', 'editorialorbit' ),
							},
							{
								value: 'tokens',
								label: __( 'Tokens', 'editorialorbit' ),
							},
						] }
					/>
				</SettingsRow>
				{ capType === 'none' ? (
					<Banner kind="warning">
						{ __(
							'No limit: AI use is only limited by your provider account. Set a monthly limit so costs never surprise you.',
							'editorialorbit'
						) }
					</Banner>
				) : (
					<SettingsRow
						label={
							capType === 'cost'
								? __( 'Limit in US dollars', 'editorialorbit' )
								: __( 'Limit in tokens', 'editorialorbit' )
						}
						help={ lockHelp( isLocked( 'cap_value' ), '' ) }
						error={ capValueError || undefined }
						id="eo-ai-cap-value"
					>
						<Input
							type="number"
							min={ 0 }
							step={ capType === 'cost' ? '0.01' : '1000' }
							value={ String( values.cap_value ?? '' ) }
							readOnly={ isLocked( 'cap_value' ) }
							invalid={ Boolean( capValueError ) }
							onChange={ ( text ) =>
								setValue(
									'cap_value',
									text === '' ? 0 : Number( text )
								)
							}
						/>
					</SettingsRow>
				) }
				{ boot.provider === 'wp_core' && capType === 'cost' && (
					<Banner kind="warning">
						{ __(
							'Cost isn’t reported by WordPress core AI; use a token cap.',
							'editorialorbit'
						) }
					</Banner>
				) }
				<UsageCard
					api={ api }
					version={ usageVersion }
					capText={ capText }
				/>
			</Card>

			<Fold
				title={ __( 'Advanced', 'editorialorbit' ) }
				summary={ __(
					'Model for each feature, image thumbnails, request limits',
					'editorialorbit'
				) }
				headingLevel={ 2 }
				className="eo-ai-settings__advanced"
			>
				{ models.error && (
					<Banner kind="error">{ models.error }</Banner>
				) }
				<div className="eo-ai-settings__models">
					{ FEATURES.map( ( feature ) => (
						<SettingsRow
							key={ feature }
							label={ names[ feature ] }
							help={
								feature === 'alt_text'
									? __(
											'Needs a model that reads images.',
											'editorialorbit'
									  )
									: undefined
							}
							id={ `eo-ai-model-${ feature }` }
						>
							<Select
								value={ modelFor( feature ) }
								onChange={ ( next ) =>
									setModel( feature, next )
								}
								options={ modelOptions }
								loading={ models.loading }
								disabled={
									! modelOptions.length ||
									provider === 'wp_core'
								}
								placeholder={ __(
									'Choose a model',
									'editorialorbit'
								) }
							/>
						</SettingsRow>
					) ) }
				</div>
				<Toggle
					variant="trailing"
					label={ __(
						'Send small thumbnails with featured image ideas',
						'editorialorbit'
					) }
					description={ __(
						'512-pixel copies help the AI pick, when the model reads images. Off sends titles and image descriptions only.',
						'editorialorbit'
					) }
					checked={ Boolean( values.send_image_thumbnails ) }
					onChange={ ( on ) =>
						setValue( 'send_image_thumbnails', on )
					}
				/>
				<SettingsRow
					label={ __(
						'Requests a minute, per person',
						'editorialorbit'
					) }
					error={ errors.rate_limit_user_per_min }
					id="eo-ai-rate-user"
				>
					<Input
						type="number"
						min={ 1 }
						max={ 120 }
						value={ String( values.rate_limit_user_per_min ?? 10 ) }
						onChange={ ( text ) =>
							setValue(
								'rate_limit_user_per_min',
								Number( text )
							)
						}
					/>
				</SettingsRow>
				<SettingsRow
					label={ __(
						'Requests a minute, whole site',
						'editorialorbit'
					) }
					error={ errors.rate_limit_site_per_min }
					id="eo-ai-rate-site"
				>
					<Input
						type="number"
						min={ 1 }
						max={ 600 }
						value={ String( values.rate_limit_site_per_min ?? 60 ) }
						onChange={ ( text ) =>
							setValue(
								'rate_limit_site_per_min',
								Number( text )
							)
						}
					/>
				</SettingsRow>
			</Fold>
		</div>
	);
}

/**
 * Help that says when a constant locks the field.
 *
 * @param {boolean} isLocked Locked by wp-config.php.
 * @param {string}  help     Normal help.
 * @return {string} Help text.
 */
function lockHelp( isLocked, help ) {
	return isLocked
		? __( 'Set in wp-config.php', 'editorialorbit' )
		: help || undefined;
}
