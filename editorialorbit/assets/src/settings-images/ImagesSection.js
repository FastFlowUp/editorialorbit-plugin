/**
 * Settings › Publishing › Images (SCR-IMG-01; EO-IMG-001…006, 010, 011, 012, 014).
 *
 * Saves `eorb_settings_images` through `GET|PUT /settings/images` with the shell's save bar.
 * Server tools, image sizes and existing images load on their own, so a slow capability check
 * (AVIF test encodes) never blocks the form. With another optimiser active the body is
 * SCR-IMG-06 instead.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	Checkbox,
	Fold,
	Input,
	SegmentedControl,
	Select,
	SettingsRow,
	SkeletonText,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { apiFromBoot, errorMessage } from '../common/api';
import ConflictBody from './ConflictBody';
import ExistingImages from './ExistingImages';
import ImageSizes from './ImageSizes';
import ServerTools from './ServerTools';
import { cantWrite, FORMATS, LABELS, qualityHelp, resizeErrors } from './utils';

/**
 * Boot data printed by the server (`window.eorbImages`).
 *
 * @return {Object} Boot.
 */
function readBoot() {
	const boot = window.eorbImages || {};
	return {
		moduleOn: Boolean( boot.moduleOn ),
		conflict: boot.conflict || null,
		activePlugin: boot.activePlugin || null,
		pluginsUrl: boot.pluginsUrl || 'plugins.php',
		roles: Array.isArray( boot.roles ) ? boot.roles : [],
		helpUrl: boot.helpUrl || '',
	};
}

/**
 * The form, once the module is on.
 *
 * @param {Object} props
 * @param {Object} props.boot Boot data.
 * @param {Object} props.api  REST client.
 */
function ImagesForm( { boot, api } ) {
	const toast = useToast();
	const useSettingsForm = window.editorialOrbit.settings.useSettingsForm;
	const form = useSettingsForm( 'images' );
	const { values, errors, setValue } = form;

	const [ caps, setCaps ] = useState( null );
	const [ checking, setChecking ] = useState( true );
	const [ presets, setPresets ] = useState( null );

	const check = useCallback(
		async ( refresh ) => {
			setChecking( true );
			try {
				const result = await api(
					refresh
						? '/images/capabilities/refresh'
						: '/images/capabilities',
					{ method: refresh ? 'POST' : 'GET' }
				);
				setCaps( result );
				if ( refresh ) {
					toast.show( {
						variant: 'success',
						message: __(
							'Checked this server’s image tools',
							'editorialorbit'
						),
					} );
				}
			} catch ( failure ) {
				setCaps( { error: true, formats: {} } );
				if ( refresh ) {
					toast.show( {
						variant: 'error',
						message: errorMessage( failure ),
					} );
				}
			} finally {
				setChecking( false );
			}
		},
		[ api, toast ]
	);

	useEffect( () => {
		check( false );
		api( '/images/presets' )
			.then( setPresets )
			.catch( () => setPresets( [] ) );
	}, [ api, check ] );

	const localResizeErrors = useMemo(
		() => resizeErrors( values.resize ),
		[ values.resize ]
	);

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
			<div className="eo-img">
				<ServerTools
					caps={ caps }
					checking={ checking }
					onCheck={ () => check( true ) }
				/>
				<Card>
					<SkeletonText
						lines={ 8 }
						label={ __( 'Loading settings', 'editorialorbit' ) }
					/>
				</Card>
			</div>
		);
	}

	const formats = values.formats || {};
	const resize = values.resize || {};
	const strip = values.strip || {};
	const can = ( key, what ) => Boolean( caps?.formats?.[ key ]?.[ what ] );
	const known = caps && ! checking && ! caps.error;
	const serverMb = caps?.server_upload_mb;
	const setFormat = ( key ) => ( checked ) =>
		setValue( 'formats', { ...formats, [ key ]: checked } );
	const setResize = ( key ) => ( value ) =>
		setValue( 'resize', {
			...resize,
			[ key ]: key === 'on' ? value : parseInt( value, 10 ) || value,
		} );

	const formatHelp = ( key ) => {
		if ( ! known ) {
			return undefined;
		}
		if ( key === 'heic' && ! can( 'heic', 'read' ) ) {
			return __(
				'Your server can’t read HEIC photos.',
				'editorialorbit'
			);
		}
		if ( key === 'avif' && ! can( 'avif', 'read' ) ) {
			return __( 'This server can’t read AVIF files.', 'editorialorbit' );
		}
		return undefined;
	};

	const toggleHelp = ( key, normal ) => {
		if ( known && ! can( key, 'write' ) ) {
			return (
				<>
					{ cantWrite( key ) }{ ' ' }
					{ boot.helpUrl && (
						<a
							href={ boot.helpUrl }
							target="_blank"
							rel="noreferrer"
						>
							{ __( 'How to fix this', 'editorialorbit' ) }
						</a>
					) }
				</>
			);
		}
		if ( key === 'avif' && caps?.formats?.avif?.slow ) {
			return __(
				'AVIF is slow on this server. New uploads will get AVIF versions a few minutes later.',
				'editorialorbit'
			);
		}
		return normal;
	};

	return (
		<div className="eo-img">
			<ServerTools
				caps={ caps }
				checking={ checking }
				onCheck={ () => check( true ) }
			/>

			<Card
				as="section"
				title={ __( 'Uploads', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-img__card"
			>
				<SettingsRow
					label={ __( 'Allowed formats', 'editorialorbit' ) }
					help={
						formats.heic
							? __(
									'HEIC photos from phones are changed to JPEG when they’re uploaded.',
									'editorialorbit'
							  )
							: undefined
					}
					error={ errors.formats }
				>
					<ul className="eo-img__formats">
						{ FORMATS.map( ( key ) => {
							const unreadable =
								( key === 'heic' || key === 'avif' ) &&
								known &&
								! can( key, 'read' );
							return (
								<li key={ key }>
									<Checkbox
										label={ LABELS[ key ] }
										description={ formatHelp( key ) }
										checked={
											Boolean( formats[ key ] ) &&
											! unreadable
										}
										disabled={ unreadable }
										onChange={ setFormat( key ) }
									/>
								</li>
							);
						} ) }
					</ul>
				</SettingsRow>
				<SettingsRow
					label={ __( 'Largest upload', 'editorialorbit' ) }
					help={
						serverMb
							? sprintf(
									/* translators: %d: megabytes. */
									__(
										'Your server allows up to %d MB.',
										'editorialorbit'
									),
									serverMb
							  )
							: undefined
					}
					error={ errors.max_upload_mb }
				>
					<Input
						type="number"
						inputMode="numeric"
						min={ 1 }
						max={ Math.min( 200, serverMb || 200 ) }
						width="auto"
						suffix="MB"
						value={ String( values.max_upload_mb ?? '' ) }
						onChange={ ( text ) =>
							setValue(
								'max_upload_mb',
								parseInt( text, 10 ) || text
							)
						}
					/>
				</SettingsRow>
			</Card>

			<Card
				as="section"
				title={ __( 'Size and quality', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-img__card"
			>
				<Toggle
					variant="trailing"
					label={ __( 'Resize large images', 'editorialorbit' ) }
					description={ __(
						'Bigger images are made smaller when they’re uploaded. The original is kept.',
						'editorialorbit'
					) }
					checked={ Boolean( resize.on ) }
					onChange={ setResize( 'on' ) }
				/>
				<div className="eo-img__dims">
					<SettingsRow
						label={ __( 'Largest width', 'editorialorbit' ) }
						error={ localResizeErrors.max_width || errors.resize }
					>
						<Input
							type="number"
							inputMode="numeric"
							min={ 640 }
							max={ 8000 }
							width="auto"
							suffix="px"
							disabled={ ! resize.on }
							value={ String( resize.max_width ?? '' ) }
							onChange={ setResize( 'max_width' ) }
						/>
					</SettingsRow>
					<SettingsRow
						label={ __( 'Largest height', 'editorialorbit' ) }
						error={ localResizeErrors.max_height || errors.resize }
					>
						<Input
							type="number"
							inputMode="numeric"
							min={ 640 }
							max={ 8000 }
							width="auto"
							suffix="px"
							disabled={ ! resize.on }
							value={ String( resize.max_height ?? '' ) }
							onChange={ setResize( 'max_height' ) }
						/>
					</SettingsRow>
				</div>
				<SettingsRow
					label={ __( 'Quality', 'editorialorbit' ) }
					help={ qualityHelp( values.quality ) }
				>
					<SegmentedControl
						label={ __( 'Quality', 'editorialorbit' ) }
						value={ values.quality || 'balanced' }
						onChange={ ( value ) => setValue( 'quality', value ) }
						options={ [
							{
								value: 'balanced',
								label: __( 'Balanced', 'editorialorbit' ),
							},
							{
								value: 'high',
								label: __( 'High quality', 'editorialorbit' ),
							},
							{
								value: 'smallest',
								label: __( 'Smallest file', 'editorialorbit' ),
							},
						] }
					/>
				</SettingsRow>
			</Card>

			<Card
				as="section"
				title={ __( 'Formats', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-img__card"
			>
				<Toggle
					variant="trailing"
					label={ __( 'Make WebP versions', 'editorialorbit' ) }
					description={ toggleHelp(
						'webp',
						__(
							'Browsers that can’t show WebP get the JPEG or PNG.',
							'editorialorbit'
						)
					) }
					checked={
						Boolean( values.webp ) &&
						( ! known || can( 'webp', 'write' ) )
					}
					disabled={ known && ! can( 'webp', 'write' ) }
					onChange={ ( checked ) => setValue( 'webp', checked ) }
				/>
				<Toggle
					variant="trailing"
					label={ __( 'Make AVIF versions', 'editorialorbit' ) }
					description={ toggleHelp(
						'avif',
						__(
							'AVIF files are smaller still, but take longer to make on this server.',
							'editorialorbit'
						)
					) }
					checked={
						Boolean( values.avif ) &&
						( ! known || can( 'avif', 'write' ) )
					}
					disabled={ known && ! can( 'avif', 'write' ) }
					onChange={ ( checked ) => setValue( 'avif', checked ) }
				/>
				{ errors.webp && <Banner kind="error">{ errors.webp }</Banner> }
				{ errors.avif && <Banner kind="error">{ errors.avif }</Banner> }
			</Card>

			<Card
				as="section"
				title={ __( 'Privacy', 'editorialorbit' ) }
				headingLevel={ 2 }
				className="eo-img__card"
			>
				<Toggle
					variant="trailing"
					label={ __(
						'Remove camera and location details',
						'editorialorbit'
					) }
					description={ __(
						'Photos keep their colours and the right way up. Also called EXIF data.',
						'editorialorbit'
					) }
					checked={ Boolean( strip.on ) }
					onChange={ ( checked ) =>
						setValue( 'strip', { ...strip, on: checked } )
					}
				/>
			</Card>

			<ImageSizes
				presets={ presets }
				setPresets={ setPresets }
				api={ api }
			/>

			<ExistingImages api={ api } />

			<Fold
				title={ __( 'Advanced', 'editorialorbit' ) }
				summary={ __(
					'How images are served, original files, who can upload SVG',
					'editorialorbit'
				) }
				variant="boxed"
				headingLevel={ 2 }
				persistKey="eo-img-advanced"
			>
				<div className="eo-img__advanced">
					<SettingsRow
						label={ __( 'Delivery', 'editorialorbit' ) }
						help={
							values.delivery === 'replace'
								? __(
										'Very old browsers will show no image.',
										'editorialorbit'
								  )
								: __(
										'Each browser picks AVIF, WebP or the original.',
										'editorialorbit'
								  )
						}
					>
						<Select
							value={ values.delivery || 'picture' }
							onChange={ ( value ) =>
								setValue( 'delivery', value )
							}
							options={ [
								{
									value: 'picture',
									label: __(
										'Picture element (recommended)',
										'editorialorbit'
									),
								},
								{
									value: 'replace',
									label: __(
										'Replace the image address',
										'editorialorbit'
									),
								},
							] }
						/>
					</SettingsRow>
					{ values.delivery === 'replace' && (
						<Banner kind="warning">
							{ __(
								'Very old browsers will show no image',
								'editorialorbit'
							) }
						</Banner>
					) }
					<Checkbox
						label={ __(
							'Keep details in the original',
							'editorialorbit'
						) }
						description={ __(
							'For photo archives. Copies on the site still have them removed.',
							'editorialorbit'
						) }
						checked={ Boolean( strip.keep_in_original ) }
						disabled={ ! strip.on }
						onChange={ ( checked ) =>
							setValue( 'strip', {
								...strip,
								keep_in_original: checked,
							} )
						}
					/>
					<Checkbox
						label={ __(
							'Keep a JPEG copy of WebP uploads',
							'editorialorbit'
						) }
						checked={ Boolean( values.webp_keep_jpeg ) }
						onChange={ ( checked ) =>
							setValue( 'webp_keep_jpeg', checked )
						}
					/>
					<SettingsRow
						label={ __(
							'Main format for HEIC photos',
							'editorialorbit'
						) }
					>
						<Select
							value={ values.heic_target || 'jpeg' }
							onChange={ ( value ) =>
								setValue( 'heic_target', value )
							}
							options={ [
								{ value: 'jpeg', label: 'JPEG' },
								{
									value: 'webp',
									label: 'WebP',
									disabled: ! values.webp,
								},
							] }
						/>
					</SettingsRow>
					<SettingsRow
						label={ __( 'Who can upload SVG', 'editorialorbit' ) }
						help={
							formats.svg
								? undefined
								: __(
										'Tick SVG under Allowed formats first.',
										'editorialorbit'
								  )
						}
						error={ errors.svg_roles }
					>
						<ul className="eo-img__roles-list">
							{ boot.roles.map( ( role ) => (
								<li key={ role.slug }>
									<Checkbox
										label={ role.name }
										disabled={ ! formats.svg }
										checked={ (
											values.svg_roles || []
										).includes( role.slug ) }
										onChange={ ( checked ) =>
											setValue(
												'svg_roles',
												checked
													? [
															...( values.svg_roles ||
																[] ),
															role.slug,
													  ]
													: (
															values.svg_roles ||
															[]
													  ).filter(
															( slug ) =>
																slug !==
																role.slug
													  )
											)
										}
									/>
								</li>
							) ) }
						</ul>
					</SettingsRow>
				</div>
			</Fold>

			<p className="eo-img__footnote">
				<Badge size="sm" tone="neutral">
					{ __( 'Private', 'editorialorbit' ) }
				</Badge>{ ' ' }
				{ __(
					'Images are processed on this server. Nothing is sent anywhere.',
					'editorialorbit'
				) }
			</p>
		</div>
	);
}

/**
 * The section.
 */
export default function ImagesSection() {
	const boot = readBoot();
	const api = useMemo( () => apiFromBoot(), [] );

	if ( ! boot.moduleOn || boot.activePlugin ) {
		return <ConflictBody boot={ boot } api={ api } />;
	}

	return <ImagesForm boot={ boot } api={ api } />;
}
