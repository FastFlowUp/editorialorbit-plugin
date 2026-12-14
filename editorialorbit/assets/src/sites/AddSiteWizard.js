/**
 * Sites & feeds › Add a site (SCR-HUB-02, M2-T34, EO-HUB-008, EO-HUB-017): 1 Site address
 * (address, name, Production or Staging) → 2 Connect the site (connection code, single
 * use, 10 minutes; waits until the site pairs) → 3 Defaults (what was found there, default
 * category, author, status and images) → 4 Done.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Breadcrumb,
	Button,
	Card,
	FormField,
	IconSuccess,
	Input,
	RadioGroup,
	Select,
	Spinner,
	Stepper,
	useToast,
} from '@editorialorbit/ui';
import { fieldErrors } from '../common/api';
import {
	mediaOptions,
	pairingError,
	seoPluginName,
	statusOptions,
	viewUrl,
} from './model';
import { PairingCode } from './PairingCode';
import { SiteCell } from './SitesList';

const STEPS = [ 'address', 'install', 'defaults', 'done' ];
const POLL_MS = 3000;

/**
 * Stepper data.
 *
 * @param {string} current Current step.
 * @return {Array<{id: string, label: string, status: string}>} Steps.
 */
export function wizardSteps( current ) {
	const labels = {
		address: __( 'Site address', 'editorialorbit' ),
		install: __( 'Connect the site', 'editorialorbit' ),
		defaults: __( 'Defaults', 'editorialorbit' ),
		done: __( 'Done', 'editorialorbit' ),
	};
	const at = STEPS.indexOf( current );
	const statusOf = ( index ) => {
		if ( index < at ) {
			return 'done';
		}
		return index === at ? 'current' : 'upcoming';
	};
	return STEPS.map( ( id, index ) => ( {
		id,
		label: labels[ id ],
		status: statusOf( index ),
	} ) );
}

/**
 * Options of a structure list (`{id, name}`).
 *
 * @param {Array}  list  List.
 * @param {string} empty Label of "none".
 * @return {Array<{value: string, label: string}>} Options.
 */
export function structureOptions( list, empty ) {
	return [
		{ value: '0', label: empty },
		...( list || [] ).map( ( item ) => ( {
			value: String( item.id ),
			label: item.name,
		} ) ),
	];
}

/**
 * @param {Object}   props
 * @param {Function} props.api REST client.
 * @param {Function} props.go  `( view, site? ) => void`.
 */
export default function AddSiteWizard( { api, go } ) {
	const toast = useToast();
	const [ step, setStep ] = useState( 'address' );
	const [ form, setForm ] = useState( {
		url: '',
		name: '',
		environment: 'production',
	} );
	const [ errors, setErrors ] = useState( {} );
	const [ problem, setProblem ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ site, setSite ] = useState( null );
	const [ pairing, setPairing ] = useState( null );
	const [ settings, setSettings ] = useState( null );
	const heading = useRef( null );

	useEffect( () => {
		heading.current?.focus();
	}, [ step ] );

	const create = async () => {
		setBusy( true );
		setErrors( {} );
		setProblem( '' );
		try {
			const result = await api( '/sites', {
				method: 'POST',
				data: form,
			} );
			setSite( result.site );
			setPairing( result.pairing );
			setStep( 'install' );
		} catch ( error ) {
			const fields = fieldErrors( error );
			if ( fields ) {
				setErrors( fields );
			} else {
				setProblem( pairingError( error ) );
			}
		}
		setBusy( false );
	};

	const renew = useCallback( async () => {
		try {
			setPairing(
				await api( `/sites/${ site.id }/pairing-code`, {
					method: 'POST',
				} )
			);
		} catch ( error ) {
			toast.show( { variant: 'error', message: pairingError( error ) } );
		}
	}, [ api, site, toast ] );

	const loadSite = useCallback( async () => {
		const fresh = await api( `/sites/${ site.id }` );
		setSite( fresh );
		return fresh;
	}, [ api, site ] );

	// Step 2: wait until the site pairs.
	useEffect( () => {
		if ( step !== 'install' || ! site ) {
			return undefined;
		}
		const timer = window.setInterval( async () => {
			try {
				const fresh = await loadSite();
				if (
					fresh.status === 'paired' ||
					fresh.status === 'outdated'
				) {
					setSettings( { ...fresh.settings } );
					setStep( 'defaults' );
				}
			} catch {
				// Keep waiting.
			}
		}, POLL_MS );
		return () => window.clearInterval( timer );
	}, [ step, site, loadSite ] );

	const refresh = async () => {
		setBusy( true );
		try {
			await api( `/sites/${ site.id }/refresh`, { method: 'POST' } );
			const fresh = await loadSite();
			setSettings( ( current ) => ( { ...fresh.settings, ...current } ) );
		} catch ( error ) {
			toast.show( { variant: 'error', message: pairingError( error ) } );
		}
		setBusy( false );
	};

	const finish = async () => {
		setBusy( true );
		try {
			const fresh = await api( `/sites/${ site.id }`, {
				method: 'PATCH',
				data: {
					settings: {
						default_status: settings.default_status,
						media_mode: settings.media_mode,
						default_category: Number(
							settings.default_category || 0
						),
						default_author: Number( settings.default_author || 0 ),
					},
				},
			} );
			setSite( fresh );
			setStep( 'done' );
		} catch ( error ) {
			toast.show( { variant: 'error', message: pairingError( error ) } );
		}
		setBusy( false );
	};

	const host = site?.host || '';
	const health = site?.health || {};

	return (
		<div className="eo-sites-wizard">
			<Breadcrumb
				items={ [
					{
						label: __( 'Sites & feeds', 'editorialorbit' ),
						href: viewUrl( window.location.href, 'sites' ),
					},
					{ label: __( 'Add a site', 'editorialorbit' ) },
				] }
			/>
			<Stepper
				steps={ wizardSteps( step ) }
				current={ step }
				label={ __( 'Add a site', 'editorialorbit' ) }
			/>
			<Card padding="md" className="eo-sites-wizard__card">
				{ step === 'address' && (
					<>
						<h2
							className="eo-sites-wizard__title"
							ref={ heading }
							tabIndex={ -1 }
						>
							{ __(
								'Which site do you want to publish to?',
								'editorialorbit'
							) }
						</h2>
						<p className="eo-sites__intro">
							{ __(
								'It needs WordPress 6.6 or later. You can add staging and production copies of the same site as separate sites.',
								'editorialorbit'
							) }
						</p>
						{ problem && <Banner kind="error">{ problem }</Banner> }
						<FormField
							label={ __( 'Site address', 'editorialorbit' ) }
							error={ errors.url }
							required
						>
							<Input
								type="url"
								value={ form.url }
								placeholder="https://blog.example.com"
								onChange={ ( url ) =>
									setForm( { ...form, url } )
								}
								width="wide"
							/>
						</FormField>
						<FormField
							label={ __( 'Name', 'editorialorbit' ) }
							error={ errors.name }
							optional
						>
							<Input
								value={ form.name }
								onChange={ ( name ) =>
									setForm( { ...form, name } )
								}
								width="wide"
							/>
						</FormField>
						<RadioGroup
							label={ __( 'Environment', 'editorialorbit' ) }
							variant="card"
							value={ form.environment }
							onChange={ ( environment ) =>
								setForm( { ...form, environment } )
							}
							options={ [
								{
									value: 'production',
									label: __( 'Production', 'editorialorbit' ),
									description: __(
										'Scheduled tasks publish here automatically.',
										'editorialorbit'
									),
								},
								{
									value: 'staging',
									label: __( 'Staging', 'editorialorbit' ),
									description: __(
										'For testing. Nothing publishes here unless someone publishes to it by hand.',
										'editorialorbit'
									),
								},
							] }
						/>
						<div className="eo-sites-wizard__actions">
							<Button
								variant="tertiary"
								onClick={ () => go( 'sites' ) }
							>
								{ __( 'Cancel', 'editorialorbit' ) }
							</Button>
							<Button
								variant="primary"
								loading={ busy }
								disabled={ ! form.url.trim() }
								onClick={ create }
							>
								{ __( 'Continue', 'editorialorbit' ) }
							</Button>
						</div>
					</>
				) }

				{ step === 'install' && pairing && (
					<>
						<h2
							className="eo-sites-wizard__title"
							ref={ heading }
							tabIndex={ -1 }
						>
							{ sprintf(
								/* translators: %s: site address. */
								__(
									'Connect %s to this site',
									'editorialorbit'
								),
								host
							) }
						</h2>
						<p className="eo-sites__intro">
							{ __(
								'That site needs EditorialOrbit, free on wordpress.org, set to “Connect this site to a main site”. It then receives posts from this site and nothing else.',
								'editorialorbit'
							) }
						</p>
						<PairingCode
							site={ site }
							pairing={ pairing }
							onRenew={ renew }
						/>
						<p className="eo-sites-wizard__waiting" role="status">
							<Spinner size="sm" />{ ' ' }
							{ sprintf(
								/* translators: %s: site address. */
								__(
									'Waiting for %s to connect…',
									'editorialorbit'
								),
								host
							) }
						</p>
						<div className="eo-sites-wizard__actions">
							<Button
								variant="tertiary"
								onClick={ () => go( 'sites' ) }
							>
								{ __( 'Finish later', 'editorialorbit' ) }
							</Button>
						</div>
					</>
				) }

				{ step === 'defaults' && settings && (
					<>
						<h2
							className="eo-sites-wizard__title"
							ref={ heading }
							tabIndex={ -1 }
						>
							{ __(
								'Connected. Choose the defaults for this site',
								'editorialorbit'
							) }
						</h2>
						<p className="eo-sites__intro">
							{ sprintf(
								/* translators: %s: site address. */
								__(
									'Each task can change these for its own copy on %s.',
									'editorialorbit'
								),
								host
							) }
						</p>
						<ul className="eo-sites__checks">
							<li className="eo-sites__check" data-state="ok">
								<IconSuccess
									className="eo-sites__check-icon"
									aria-hidden="true"
								/>
								<span className="eo-sites__check-title">
									{ sprintf(
										/* translators: 1: WordPress version, 2: PHP version, 3: version of EditorialOrbit's connection on that site. */
										__(
											'WordPress %1$s · PHP %2$s · Connection %3$s',
											'editorialorbit'
										),
										health.wp_version || '—',
										health.php_version || '—',
										site?.connector_version || '—'
									) }
								</span>
							</li>
							<li className="eo-sites__check" data-state="ok">
								<IconSuccess
									className="eo-sites__check-icon"
									aria-hidden="true"
								/>
								<span className="eo-sites__check-title">
									{ site?.seo_plugin
										? sprintf(
												/* translators: %s: SEO plugin. */
												__(
													'%s found · search titles and descriptions will go there',
													'editorialorbit'
												),
												seoPluginName( site.seo_plugin )
										  )
										: __(
												'No SEO plugin · EditorialOrbit adds search details itself',
												'editorialorbit'
										  ) }
								</span>
							</li>
							{ site?.timezone && (
								<li className="eo-sites__check" data-state="ok">
									<IconSuccess
										className="eo-sites__check-icon"
										aria-hidden="true"
									/>
									<span className="eo-sites__check-title">
										{ sprintf(
											/* translators: %s: time zone. */
											__(
												'Time zone %s',
												'editorialorbit'
											),
											site.timezone
										) }
									</span>
								</li>
							) }
						</ul>
						{ ! site?.structure?.categories?.length && (
							<Banner
								kind="info"
								actions={
									<Button
										size="sm"
										variant="secondary"
										loading={ busy }
										onClick={ refresh }
									>
										{ __( 'Refresh', 'editorialorbit' ) }
									</Button>
								}
							>
								{ __(
									'Still reading the site’s categories and authors.',
									'editorialorbit'
								) }
							</Banner>
						) }
						<FormField
							label={ __( 'Default category', 'editorialorbit' ) }
						>
							<Select
								value={ String(
									settings.default_category || 0
								) }
								options={ structureOptions(
									site?.structure?.categories,
									__(
										'The site’s own default',
										'editorialorbit'
									)
								) }
								onChange={ ( value ) =>
									setSettings( {
										...settings,
										default_category: Number( value ),
									} )
								}
							/>
						</FormField>
						<FormField
							label={ __( 'Default author', 'editorialorbit' ) }
						>
							<Select
								value={ String( settings.default_author || 0 ) }
								options={ structureOptions(
									site?.structure?.authors,
									__(
										'The user posts are created as on that site',
										'editorialorbit'
									)
								) }
								onChange={ ( value ) =>
									setSettings( {
										...settings,
										default_author: Number( value ),
									} )
								}
							/>
						</FormField>
						<FormField
							label={ __(
								'When a task is approved',
								'editorialorbit'
							) }
						>
							<Select
								value={ settings.default_status }
								options={ statusOptions() }
								onChange={ ( value ) =>
									setSettings( {
										...settings,
										default_status: value,
									} )
								}
							/>
						</FormField>
						<FormField label={ __( 'Images', 'editorialorbit' ) }>
							<Select
								value={ settings.media_mode }
								options={ mediaOptions() }
								onChange={ ( value ) =>
									setSettings( {
										...settings,
										media_mode: value,
									} )
								}
							/>
						</FormField>
						<div className="eo-sites-wizard__actions">
							<Button
								variant="primary"
								loading={ busy }
								onClick={ finish }
							>
								{ __( 'Finish', 'editorialorbit' ) }
							</Button>
						</div>
					</>
				) }

				{ step === 'done' && (
					<>
						<h2
							className="eo-sites-wizard__title"
							ref={ heading }
							tabIndex={ -1 }
						>
							{ sprintf(
								/* translators: %s: site address. */
								__( '%s is connected', 'editorialorbit' ),
								host
							) }
						</h2>
						<p className="eo-sites__intro">
							{ __(
								'Tasks can now publish to it. Match categories and authors so posts land in the right place.',
								'editorialorbit'
							) }
						</p>
						{ site && <SiteCell site={ site } /> }
						<div className="eo-sites-wizard__actions">
							<Button
								variant="tertiary"
								onClick={ () => go( 'sites' ) }
							>
								{ __(
									'Back to Sites & feeds',
									'editorialorbit'
								) }
							</Button>
							<Button
								variant="primary"
								onClick={ () => go( 'site', site.id ) }
							>
								{ __(
									'Match categories and authors',
									'editorialorbit'
								) }
							</Button>
						</div>
					</>
				) }
			</Card>
		</div>
	);
}
