/**
 * Sites & feeds › one site's settings (SCR-HUB-03, M2-T37, EO-HUB-009): which category or tag
 * a post gets there based on its categories, tags and labels here; which author there for
 * each person here; and the defaults (status, time zone, images, original page address,
 * tags). Matches whose category or author no longer exists there are flagged; new posts use
 * the site's defaults for them.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Breadcrumb,
	Button,
	Card,
	EmptyState,
	FormField,
	IconArrowRight,
	IconButton,
	IconClose,
	IconPlus,
	Select,
	SkeletonText,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage, fieldErrors } from '../common/api';
import {
	canonicalOptions,
	healthLabel,
	healthTone,
	mediaOptions,
	statusOptions,
	imageSizeOptions,
	imagesOn,
	siteName,
	tagOptions,
	viewUrl,
} from './model';
import { ConnectionCheck } from './ConnectionCheck';

/**
 * Whether a match is in `broken_mappings`.
 *
 * @param {Array}  broken `broken_mappings`.
 * @param {string} type   `term` or `author`.
 * @param {number} id     Term taxonomy ID or user ID here.
 * @return {boolean} Broken.
 */
export function isBroken( broken, type, id ) {
	return ( broken || [] ).some(
		( item ) => item.type === type && Number( item.id ) === Number( id )
	);
}

/**
 * Options for the site's categories and tags: `category:4`, `post_tag:9`.
 *
 * @param {Object} structure `structure` of `GET /sites/{id}`.
 * @return {Array<{value: string, label: string, group: string}>} Options.
 */
export function remoteTermOptions( structure ) {
	const categories = ( structure?.categories || [] ).map( ( term ) => ( {
		value: `category:${ term.id }`,
		label: term.name,
		group: __( 'Categories', 'editorialorbit' ),
	} ) );
	const tags = ( structure?.tags || [] ).map( ( term ) => ( {
		value: `post_tag:${ term.id }`,
		label: term.name,
		group: __( 'Tags', 'editorialorbit' ),
	} ) );
	return [ ...categories, ...tags ];
}

/**
 * Common time zones, plus the current one.
 *
 * @param {string} current Current value.
 * @return {Array<{value: string, label: string}>} Options.
 */
function zoneOptions( current ) {
	let zones = [];
	try {
		zones = Intl.supportedValuesOf( 'timeZone' );
	} catch {
		zones = [
			'UTC',
			'Europe/London',
			'Europe/Berlin',
			'America/New_York',
			'Asia/Dhaka',
		];
	}
	if ( current && ! zones.includes( current ) ) {
		zones = [ current, ...zones ];
	}
	return [
		{
			value: '',
			label: __( 'The site’s own time zone', 'editorialorbit' ),
		},
		...zones.map( ( zone ) => ( { value: zone, label: zone } ) ),
	];
}

/**
 * @param {Object}   props
 * @param {Function} props.api    REST client.
 * @param {number}   props.siteId Site.
 * @param {Function} props.go     `( view, site? ) => void`.
 */
export default function SiteSettings( { api, siteId, go } ) {
	const toast = useToast();
	const [ site, setSite ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ terms, setTerms ] = useState( [] );
	const [ authors, setAuthors ] = useState( [] );
	const [ settings, setSettings ] = useState( {} );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ checking, setChecking ] = useState( false );

	const apply = useCallback( ( fresh ) => {
		setSite( fresh );
		setTerms( fresh.term_map.map( ( row ) => ( { ...row } ) ) );
		setAuthors( fresh.author_map.map( ( row ) => ( { ...row } ) ) );
		setSettings( { ...fresh.settings } );
	}, [] );

	const load = useCallback( async () => {
		try {
			apply( await api( `/sites/${ siteId }` ) );
		} catch ( failed ) {
			setError(
				errorMessage(
					failed,
					__( 'Couldn’t load this site.', 'editorialorbit' )
				)
			);
		}
	}, [ api, apply, siteId ] );

	useEffect( () => {
		load();
	}, [ load ] );

	// The main site's image sizes (EO-IMG-016); the route exists only while Image optimisation
	// is on, so the Images card stays hidden otherwise, and isn't asked for (R953).
	const [ imageSizes, setImageSizes ] = useState( null );
	useEffect( () => {
		let live = true;
		if ( ! imagesOn() ) {
			setImageSizes( null );
			return undefined;
		}
		api( '/images/presets' )
			.then( ( presets ) => {
				if ( live ) {
					setImageSizes( imageSizeOptions( presets ) );
				}
			} )
			.catch( () => live && setImageSizes( null ) );
		return () => {
			live = false;
		};
	}, [ api ] );

	const localTerms = useMemo(
		() =>
			( site?.local?.terms || [] ).map( ( term ) => ( {
				value: String( term.term_taxonomy_id ),
				label: term.name,
				group: term.group,
			} ) ),
		[ site ]
	);
	const localUsers = useMemo(
		() =>
			( site?.local?.users || [] ).map( ( user ) => ( {
				value: String( user.id ),
				label: user.name,
			} ) ),
		[ site ]
	);
	const remoteTerms = useMemo(
		() => remoteTermOptions( site?.structure ),
		[ site ]
	);
	const remoteAuthors = useMemo(
		() =>
			( site?.structure?.authors || [] ).map( ( author ) => ( {
				value: String( author.id ),
				label: author.email
					? `${ author.name } (${ author.email })`
					: author.name,
			} ) ),
		[ site ]
	);

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		try {
			const fresh = await api( `/sites/${ siteId }`, {
				method: 'PATCH',
				data: {
					settings,
					term_map: terms.filter(
						( row ) => row.term_taxonomy_id && row.remote_term_id
					),
					author_map: authors.filter(
						( row ) => row.user_id && row.remote_user_id
					),
				},
			} );
			apply( fresh );
			toast.show( {
				variant: 'success',
				message: __( 'Saved', 'editorialorbit' ),
			} );
		} catch ( failed ) {
			setErrors( fieldErrors( failed ) || {} );
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
		setBusy( false );
	};

	if ( error ) {
		return <Banner kind="error">{ error }</Banner>;
	}
	if ( ! site ) {
		return (
			<SkeletonText
				lines={ 6 }
				label={ __( 'Loading the site', 'editorialorbit' ) }
			/>
		);
	}

	const broken = site.broken_mappings || [];
	const missing = sprintf(
		/* translators: %s: site name. */
		__( 'No longer exists on %s', 'editorialorbit' ),
		siteName( site )
	);

	return (
		<div className="eo-site-settings">
			<Breadcrumb
				items={ [
					{
						label: __( 'Sites & feeds', 'editorialorbit' ),
						href: viewUrl( window.location.href, 'sites' ),
					},
					{ label: site.name },
				] }
			/>
			<div className="eo-site-settings__head">
				<div>
					<h2 className="eo-sites__title">
						{ site.name }{ ' ' }
						<Badge
							variant="result"
							tone={ healthTone( site.health_state ) }
						>
							{ healthLabel( site.health_state ) }
						</Badge>
					</h2>
					<p className="eo-sites__url">{ site.url }</p>
				</div>
				<Button
					variant="secondary"
					onClick={ () => setChecking( true ) }
				>
					{ __( 'Check connection', 'editorialorbit' ) }
				</Button>
			</div>

			{ broken.length > 0 && (
				<Banner kind="warning">
					{ __(
						'Some matches point at a category or author that no longer exists on the site. Posts use the site’s defaults for them until you choose again.',
						'editorialorbit'
					) }
				</Banner>
			) }

			<Card
				as="section"
				title={ __( 'Categories', 'editorialorbit' ) }
				className="eo-site-settings__card"
			>
				<p className="eo-sites__intro">
					{ sprintf(
						/* translators: %s: site name. */
						__(
							'Which category or tag a post gets on %s, based on its categories, tags and labels here.',
							'editorialorbit'
						),
						siteName( site )
					) }
				</p>
				{ ! remoteTerms.length && (
					<EmptyState
						size="inline"
						message={ __(
							'The site’s categories haven’t been read yet. Use Check connection.',
							'editorialorbit'
						) }
					/>
				) }
				<ul className="eo-site-settings__rows">
					{ terms.map( ( row, index ) => (
						<li
							key={ index }
							className="eo-site-settings__row"
							data-broken={
								isBroken(
									broken,
									'term',
									row.term_taxonomy_id
								) || undefined
							}
						>
							<Select
								aria-label={ __( 'Here', 'editorialorbit' ) }
								placeholder={ __(
									'Choose a term here',
									'editorialorbit'
								) }
								value={
									row.term_taxonomy_id
										? String( row.term_taxonomy_id )
										: ''
								}
								options={ localTerms }
								onChange={ ( value ) =>
									setTerms(
										terms.map( ( r, i ) =>
											i === index
												? {
														...r,
														term_taxonomy_id:
															Number( value ),
												  }
												: r
										)
									)
								}
							/>
							<span className="eo-icon-sep" aria-hidden="true">
								<IconArrowRight size={ 16 } />
							</span>
							<Select
								aria-label={ __(
									'On the site',
									'editorialorbit'
								) }
								placeholder={ __(
									'Choose a category',
									'editorialorbit'
								) }
								value={
									row.remote_term_id
										? `${ row.remote_taxonomy }:${ row.remote_term_id }`
										: ''
								}
								options={ remoteTerms }
								invalid={ Boolean(
									errors[ `term_map[${ index }]` ]
								) }
								onChange={ ( value ) => {
									const [ taxonomy, id ] = value.split( ':' );
									setTerms(
										terms.map( ( r, i ) =>
											i === index
												? {
														...r,
														remote_taxonomy:
															taxonomy,
														remote_term_id:
															Number( id ),
												  }
												: r
										)
									);
								} }
							/>
							{ isBroken(
								broken,
								'term',
								row.term_taxonomy_id
							) && (
								<span className="eo-site-settings__broken">
									{ missing }
								</span>
							) }
							<IconButton
								icon={ IconClose }
								size="sm"
								label={ __(
									'Remove this match',
									'editorialorbit'
								) }
								onClick={ () =>
									setTerms(
										terms.filter( ( r, i ) => i !== index )
									)
								}
							/>
						</li>
					) ) }
				</ul>
				<Button
					variant="tertiary"
					size="sm"
					icon={ IconPlus }
					disabled={ ! remoteTerms.length }
					onClick={ () =>
						setTerms( [
							...terms,
							{
								term_taxonomy_id: 0,
								remote_taxonomy: 'category',
								remote_term_id: 0,
							},
						] )
					}
				>
					{ __( 'Add a match', 'editorialorbit' ) }
				</Button>
			</Card>

			<Card
				as="section"
				title={ __( 'Authors', 'editorialorbit' ) }
				className="eo-site-settings__card"
			>
				<p className="eo-sites__intro">
					{ __(
						'Who a post is by on the site, for each person here. People without a match use the default author.',
						'editorialorbit'
					) }
				</p>
				<ul className="eo-site-settings__rows">
					{ authors.map( ( row, index ) => (
						<li
							key={ index }
							className="eo-site-settings__row"
							data-broken={
								isBroken( broken, 'author', row.user_id ) ||
								undefined
							}
						>
							<Select
								aria-label={ __(
									'Person here',
									'editorialorbit'
								) }
								placeholder={ __(
									'Choose a person',
									'editorialorbit'
								) }
								value={
									row.user_id ? String( row.user_id ) : ''
								}
								options={ localUsers }
								onChange={ ( value ) =>
									setAuthors(
										authors.map( ( r, i ) =>
											i === index
												? {
														...r,
														user_id:
															Number( value ),
												  }
												: r
										)
									)
								}
							/>
							<span className="eo-icon-sep" aria-hidden="true">
								<IconArrowRight size={ 16 } />
							</span>
							<Select
								aria-label={ __(
									'Author on the site',
									'editorialorbit'
								) }
								placeholder={ __(
									'Choose an author',
									'editorialorbit'
								) }
								value={
									row.remote_user_id
										? String( row.remote_user_id )
										: ''
								}
								options={ remoteAuthors }
								invalid={ Boolean(
									errors[ `author_map[${ index }]` ]
								) }
								onChange={ ( value ) =>
									setAuthors(
										authors.map( ( r, i ) =>
											i === index
												? {
														...r,
														remote_user_id:
															Number( value ),
												  }
												: r
										)
									)
								}
							/>
							{ isBroken( broken, 'author', row.user_id ) && (
								<span className="eo-site-settings__broken">
									{ missing }
								</span>
							) }
							<IconButton
								icon={ IconClose }
								size="sm"
								label={ __(
									'Remove this match',
									'editorialorbit'
								) }
								onClick={ () =>
									setAuthors(
										authors.filter(
											( r, i ) => i !== index
										)
									)
								}
							/>
						</li>
					) ) }
				</ul>
				<Button
					variant="tertiary"
					size="sm"
					icon={ IconPlus }
					disabled={ ! remoteAuthors.length }
					onClick={ () =>
						setAuthors( [
							...authors,
							{ user_id: 0, remote_user_id: 0 },
						] )
					}
				>
					{ __( 'Add a match', 'editorialorbit' ) }
				</Button>
			</Card>

			<Card
				as="section"
				title={ __( 'Defaults', 'editorialorbit' ) }
				className="eo-site-settings__card"
			>
				<FormField
					label={ __( 'When a task is approved', 'editorialorbit' ) }
					error={ errors[ 'settings.default_status' ] }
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
				<FormField label={ __( 'Default category', 'editorialorbit' ) }>
					<Select
						value={ String( settings.default_category || 0 ) }
						options={ [
							{
								value: '0',
								label: __(
									'The site’s own default',
									'editorialorbit'
								),
							},
							...( site.structure?.categories || [] ).map(
								( c ) => ( {
									value: String( c.id ),
									label: c.name,
								} )
							),
						] }
						onChange={ ( value ) =>
							setSettings( {
								...settings,
								default_category: Number( value ),
							} )
						}
					/>
				</FormField>
				<FormField label={ __( 'Default author', 'editorialorbit' ) }>
					<Select
						value={ String( settings.default_author || 0 ) }
						options={ [
							{
								value: '0',
								label: __(
									'The user posts are created as on that site',
									'editorialorbit'
								),
							},
							...remoteAuthors,
						] }
						onChange={ ( value ) =>
							setSettings( {
								...settings,
								default_author: Number( value ),
							} )
						}
					/>
				</FormField>
				<FormField
					label={ __( 'Time zone', 'editorialorbit' ) }
					help={ __(
						'Publish times on cards are shown in this zone.',
						'editorialorbit'
					) }
					error={ errors[ 'settings.timezone' ] }
				>
					<Select
						value={ settings.timezone || '' }
						options={ zoneOptions( settings.timezone ) }
						onChange={ ( value ) =>
							setSettings( { ...settings, timezone: value } )
						}
					/>
				</FormField>
				<FormField label={ __( 'Images', 'editorialorbit' ) }>
					<Select
						value={ settings.media_mode }
						options={ mediaOptions() }
						onChange={ ( value ) =>
							setSettings( { ...settings, media_mode: value } )
						}
					/>
				</FormField>
				<FormField
					label={ __( 'Original page address', 'editorialorbit' ) }
					help={ __(
						'Where search engines are told the post first appeared.',
						'editorialorbit'
					) }
				>
					<Select
						value={ settings.canonical }
						options={ canonicalOptions() }
						onChange={ ( value ) =>
							setSettings( { ...settings, canonical: value } )
						}
					/>
				</FormField>
				<FormField
					label={ __( 'When a task has tags', 'editorialorbit' ) }
					help={ __(
						'Default: copy tags and create any that are missing.',
						'editorialorbit'
					) }
				>
					<Select
						value={ settings.tags }
						options={ tagOptions() }
						onChange={ ( value ) =>
							setSettings( { ...settings, tags: value } )
						}
					/>
				</FormField>
			</Card>

			{ imageSizes && (
				<Card
					as="section"
					title={ __( 'Images', 'editorialorbit' ) }
					className="eo-site-settings__card"
				>
					{ [
						[
							'featured_size',
							__( 'Featured image size', 'editorialorbit' ),
							sprintf(
								/* translators: %s: site name. */
								__(
									'The size %s gets as the featured image, cut around the focal point.',
									'editorialorbit'
								),
								siteName( site )
							),
						],
						[
							'share_size',
							__( 'Share image size', 'editorialorbit' ),
							__(
								'The image used when the post is shared on social media.',
								'editorialorbit'
							),
						],
					].map( ( [ key, label, help ] ) => (
						<FormField
							key={ key }
							label={ label }
							help={ help }
							error={ errors[ `settings.images.${ key }` ] }
						>
							<Select
								value={ settings.images?.[ key ] || '' }
								options={ imageSizes }
								onChange={ ( value ) =>
									setSettings( {
										...settings,
										images: {
											featured_size: null,
											share_size: null,
											...( settings.images || {} ),
											[ key ]: value || null,
										},
									} )
								}
							/>
						</FormField>
					) ) }
				</Card>
			) }

			<Card
				as="section"
				title={ __( 'Custom fields', 'editorialorbit' ) }
				className="eo-site-settings__card"
			>
				<Toggle
					label={ __( 'Send custom fields', 'editorialorbit' ) }
					description={ sprintf(
						/* translators: %s: site name. */
						__(
							'Each custom field goes to %s under the same key and is saved with the post. Switch this off to keep the site’s own values.',
							'editorialorbit'
						),
						siteName( site )
					) }
					checked={ false !== settings.sync_fields }
					onChange={ ( checked ) =>
						setSettings( { ...settings, sync_fields: checked } )
					}
				/>
			</Card>

			<div className="eo-site-settings__save">
				<span className="eo-sites__intro">
					{ sprintf(
						/* translators: %s: site name. */
						__(
							'Changes apply to the next post sent to %s.',
							'editorialorbit'
						),
						siteName( site )
					) }
				</span>
				<Button variant="tertiary" onClick={ () => go( 'sites' ) }>
					{ __( 'Back', 'editorialorbit' ) }
				</Button>
				<Button variant="primary" loading={ busy } onClick={ save }>
					{ __( 'Save changes', 'editorialorbit' ) }
				</Button>
			</div>

			<ConnectionCheck
				api={ api }
				site={ checking ? site : null }
				onClose={ () => setChecking( false ) }
				onChanged={ load }
			/>
		</div>
	);
}
