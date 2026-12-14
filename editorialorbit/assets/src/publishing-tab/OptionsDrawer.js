/**
 * Options for one site (SCR-WF-19, M2-T39, M2-T58, EO-HUB-011, EO-HUB-012, EO-WF-042): what this
 * site gets differently from the task. Untouched fields follow the task; a changed field says
 * so and offers "Reset to task value". The featured image can be this site's own (alt text
 * required). Search details show which SEO plugin the site uses. The original page address
 * is folded under Advanced. Removing the site asks whether to leave or unpublish the post.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Combobox,
	Dialog,
	Drawer,
	Fold,
	FormField,
	Input,
	Select,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { DatePicker } from '@editorialorbit/ui/date';
import { toWall, wallToIso } from '../task/publish/model';
import { errorMessage } from '../common/api';
import { drawerErrors, overrideChanges, seoPluginSentence } from './model';

/**
 * A row that follows the task until changed.
 *
 * @param {Object}   props
 * @param {string}   props.label    Label.
 * @param {boolean}  props.own      Changed for this site.
 * @param {string}   props.follows  "uses the task title" text.
 * @param {string}   props.value    The task's value, shown while it follows.
 * @param {Function} props.onChange Start changing.
 * @param {Function} props.onReset  Reset to the task's value.
 * @param {string}   [props.error]  Error.
 * @param {Element}  props.children The control while changed.
 */
function FollowField( {
	label,
	own,
	follows,
	value,
	onChange,
	onReset,
	error,
	children,
} ) {
	return (
		<div className="eo-options__field">
			<div className="eo-options__field-head">
				<span className="eo-options__label">
					{ label }
					<span className="eo-options__follows">
						{ own
							? __( '· changed for this site', 'editorialorbit' )
							: ` · ${ follows }` }
					</span>
				</span>
				{ own ? (
					<Button size="sm" variant="link" onClick={ onReset }>
						{ __( 'Reset to task value', 'editorialorbit' ) }
					</Button>
				) : (
					<Button size="sm" variant="link" onClick={ onChange }>
						{ __( 'Change for this site only', 'editorialorbit' ) }
					</Button>
				) }
			</div>
			{ own ? (
				children
			) : (
				<span className="eo-options__value">{ value || '—' }</span>
			) }
			{ error && (
				<span className="eo-options__error" role="alert">
					{ error }
				</span>
			) }
		</div>
	);
}

/**
 * Open the WordPress media library for one image, when it is on the page.
 *
 * @param {Function} onPick `( {id, alt, url} ) => void`.
 * @return {boolean} Whether the library opened.
 */
function pickImage( onPick ) {
	const media = window.wp?.media;
	if ( typeof media !== 'function' ) {
		return false;
	}
	const frame = media( {
		title: __( 'Choose featured image', 'editorialorbit' ),
		library: { type: 'image' },
		multiple: false,
	} );
	frame.on( 'select', () => {
		const picked = frame.state().get( 'selection' ).first()?.toJSON();
		if ( picked ) {
			onPick( {
				id: picked.id,
				alt: picked.alt || '',
				url: picked.sizes?.thumbnail?.url || picked.url,
			} );
		}
	} );
	frame.open();
	return true;
}

/**
 * @param {Object}      props
 * @param {Function}    props.api        REST client.
 * @param {Object}      props.task       Task.
 * @param {Object|null} props.target     Target; null closes.
 * @param {boolean}     props.canPublish The person may publish.
 * @param {Function}    props.onClose    Close.
 * @param {Function}    props.onSaved    After saving or removing.
 */
export function OptionsDrawer( {
	api,
	task,
	target,
	canPublish,
	onClose,
	onSaved,
} ) {
	const toast = useToast();
	const [ draft, setDraft ] = useState( null );
	const [ canonical, setCanonical ] = useState( 'self' );
	const [ structure, setStructure ] = useState( null );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ imageField, setImageField ] = useState( false );
	const [ imageUrl, setImageUrl ] = useState( null );
	const [ removing, setRemoving ] = useState( false );

	useEffect( () => {
		if ( ! target ) {
			return;
		}
		setDraft( {
			overrides: { ...( target.overrides || {} ) },
			seo_overrides: { ...( target.seo_overrides || {} ) },
		} );
		setCanonical( target.canonical || 'self' );
		setErrors( {} );
		setImageUrl( null );
		setStructure( null );
		if ( window.eorbSites?.canManage ) {
			api( `/sites/${ target.site.id }` )
				.then( ( site ) => setStructure( site.structure ) )
				.catch( () => setStructure( null ) );
		}
	}, [ api, target ] );

	const effective = target?.effective || {};
	const zone = target?.site?.timezone || 'UTC';
	const over = draft?.overrides || {};
	const seo = draft?.seo_overrides || {};

	const setOver = ( key, value ) =>
		setDraft( ( current ) => ( {
			...current,
			overrides: { ...current.overrides, [ key ]: value },
		} ) );
	const dropOver = ( ...keys ) =>
		setDraft( ( current ) => {
			const next = { ...current.overrides };
			keys.forEach( ( key ) => delete next[ key ] );
			return { ...current, overrides: next };
		} );
	const setSeo = ( key, value ) =>
		setDraft( ( current ) => ( {
			...current,
			seo_overrides: { ...current.seo_overrides, [ key ]: value },
		} ) );

	const authorOptions = useMemo(
		() => [
			{
				value: '',
				label: target?.names?.author
					? sprintf(
							/* translators: %s: author name. */
							__( 'The matched author (%s)', 'editorialorbit' ),
							target.names.author
					  )
					: __( 'The matched or default author', 'editorialorbit' ),
			},
			...( structure?.authors || [] ).map( ( a ) => ( {
				value: String( a.id ),
				label: a.name,
			} ) ),
		],
		[ structure, target ]
	);
	const categoryOptions = useMemo(
		() =>
			( structure?.categories || [] ).map( ( c ) => ( {
				value: String( c.id ),
				label: c.name,
			} ) ),
		[ structure ]
	);

	const save = async () => {
		setBusy( true );
		setErrors( {} );
		const changes = overrideChanges(
			{
				overrides: target.overrides || {},
				seo_overrides: target.seo_overrides || {},
			},
			draft
		);
		const entry = { site_id: target.site.id, ...changes };
		if ( canonical !== target.canonical ) {
			entry.canonical = canonical;
		}
		try {
			await api( `/tasks/${ task.id }/targets`, {
				method: 'PUT',
				data: { targets: [ entry ] },
			} );
			toast.show( {
				variant: 'success',
				message: __( 'Saved', 'editorialorbit' ),
			} );
			onSaved();
			onClose();
		} catch ( error ) {
			const fields = drawerErrors( error );
			setErrors( fields );
			if ( ! Object.keys( fields ).length ) {
				toast.show( {
					variant: 'error',
					message: errorMessage( error ),
				} );
			}
		}
		setBusy( false );
	};

	const remove = async ( remote ) => {
		try {
			await api( `/tasks/${ task.id }/targets/${ target.id }`, {
				method: 'DELETE',
				query: { remote },
			} );
			toast.show( {
				message:
					remote === 'unpublish'
						? __(
								'Removed. The post is unpublished there.',
								'editorialorbit'
						  )
						: __(
								'Removed. The post stays on the site.',
								'editorialorbit'
						  ),
			} );
			setRemoving( false );
			onSaved();
			onClose();
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		}
	};

	const scheduledIso = over.scheduled_at || effective.scheduled_at || null;

	return (
		<Drawer
			open={ Boolean( target ) }
			onOpenChange={ ( open ) => ! open && onClose() }
			title={ target ? target.site.name : '' }
			size="md"
			footer={
				<div className="eo-options__footer">
					<Button
						variant="danger-secondary"
						onClick={ () => setRemoving( true ) }
					>
						{ __( 'Remove from this task', 'editorialorbit' ) }
					</Button>
					<span className="eo-options__spacer" />
					<Button variant="tertiary" onClick={ onClose }>
						{ __( 'Cancel', 'editorialorbit' ) }
					</Button>
					<Button variant="primary" loading={ busy } onClick={ save }>
						{ __( 'Save', 'editorialorbit' ) }
					</Button>
				</div>
			}
		>
			{ target && draft && (
				<div className="eo-options">
					<h3 className="eo-options__section">
						{ __( 'Options for this site', 'editorialorbit' ) }
					</h3>
					{ errors._form && (
						<Banner kind="error">{ errors._form }</Banner>
					) }

					<FollowField
						label={ __( 'Title', 'editorialorbit' ) }
						own={ over.title !== undefined }
						follows={ __(
							'uses the task title',
							'editorialorbit'
						) }
						value={ effective.title }
						onChange={ () =>
							setOver(
								'title',
								task.title || effective.title || ''
							)
						}
						onReset={ () => dropOver( 'title' ) }
						error={ errors.title }
					>
						<Input
							value={ over.title || '' }
							onChange={ ( v ) => setOver( 'title', v ) }
							width="full"
							aria-label={ __( 'Title', 'editorialorbit' ) }
						/>
					</FollowField>

					<div className="eo-options__field">
						<div className="eo-options__field-head">
							<span className="eo-options__label">
								{ __( 'Featured image', 'editorialorbit' ) }
								<span className="eo-options__follows">
									{ over.featured_media
										? __(
												'· own image for this site',
												'editorialorbit'
										  )
										: __(
												'· uses the task’s image',
												'editorialorbit'
										  ) }
								</span>
							</span>
							{ over.featured_media ? (
								<Button
									size="sm"
									variant="link"
									onClick={ () =>
										dropOver(
											'featured_media',
											'featured_alt',
											'featured_caption'
										)
									}
								>
									{ __(
										'Reset to task image',
										'editorialorbit'
									) }
								</Button>
							) : (
								<Button
									size="sm"
									variant="link"
									onClick={ () => {
										if (
											! pickImage( ( image ) => {
												setOver(
													'featured_media',
													image.id
												);
												setOver(
													'featured_alt',
													image.alt
												);
												setImageUrl( image.url );
											} )
										) {
											setImageField( true );
										}
									} }
								>
									{ __(
										'Use a different image for this site',
										'editorialorbit'
									) }
								</Button>
							) }
						</div>
						{ ( imageUrl || effective.featured_thumb_url ) && (
							<img
								className="eo-options__image"
								src={ imageUrl || effective.featured_thumb_url }
								alt=""
							/>
						) }
						{ ( imageField || over.featured_media ) && (
							<>
								{ imageField && (
									<FormField
										label={ __(
											'Image ID in the Media Library',
											'editorialorbit'
										) }
										error={ errors.featured_media }
									>
										<Input
											type="number"
											value={
												over.featured_media
													? String(
															over.featured_media
													  )
													: ''
											}
											onChange={ ( v ) =>
												setOver(
													'featured_media',
													Number( v ) || null
												)
											}
										/>
									</FormField>
								) }
								<FormField
									label={ __(
										'Describe the image',
										'editorialorbit'
									) }
									help={ __(
										'For people who can’t see it.',
										'editorialorbit'
									) }
									error={ errors.featured_alt }
									required
								>
									<Input
										value={ over.featured_alt || '' }
										maxLength={ 250 }
										onChange={ ( v ) =>
											setOver( 'featured_alt', v )
										}
										width="full"
									/>
								</FormField>
							</>
						) }
					</div>

					<FormField
						label={ __( 'Web address', 'editorialorbit' ) }
						error={ errors.slug }
						help={
							over.slug
								? undefined
								: sprintf(
										/* translators: %s: slug. */ __(
											'Uses %s',
											'editorialorbit'
										),
										effective.slug || ''
								  )
						}
					>
						<Input
							value={ over.slug || '' }
							placeholder={ effective.slug }
							onChange={ ( v ) => setOver( 'slug', v ) }
							width="full"
						/>
					</FormField>

					<FormField
						label={ __( 'Author on this site', 'editorialorbit' ) }
						error={ errors.author }
					>
						<Select
							value={ over.author ? String( over.author ) : '' }
							options={ authorOptions }
							onChange={ ( v ) =>
								v
									? setOver( 'author', Number( v ) )
									: dropOver( 'author' )
							}
						/>
					</FormField>

					{ categoryOptions.length > 0 && (
						<FormField
							label={ __( 'Categories', 'editorialorbit' ) }
							help={
								over.categories
									? undefined
									: ( target.names?.categories || [] ).join(
											', '
									  ) ||
									  __(
											'From the matches in the site’s settings',
											'editorialorbit'
									  )
							}
							error={ errors.categories }
						>
							<Combobox
								multiple
								value={ ( over.categories || [] ).map(
									String
								) }
								options={ categoryOptions }
								onChange={ ( value ) =>
									Array.isArray( value ) && value.length
										? setOver(
												'categories',
												value.map( Number )
										  )
										: dropOver( 'categories' )
								}
							/>
						</FormField>
					) }

					<FormField
						label={ __( 'Tags', 'editorialorbit' ) }
						help={ __(
							'Separate tags with commas.',
							'editorialorbit'
						) }
						error={ errors.tags }
					>
						<Input
							value={ ( over.tags || [] ).join( ', ' ) }
							placeholder={ ( effective.tags || [] )
								.filter( ( t ) => typeof t === 'string' )
								.join( ', ' ) }
							onChange={ ( v ) => {
								const tags = v
									.split( ',' )
									.map( ( t ) => t.trim() )
									.filter( Boolean );
								return tags.length
									? setOver( 'tags', tags )
									: dropOver( 'tags' );
							} }
							width="full"
						/>
					</FormField>

					<FormField
						label={ __( 'Publish on', 'editorialorbit' ) }
						help={ sprintf(
							/* translators: %s: time zone. */
							__(
								'In this site’s time zone (%s).',
								'editorialorbit'
							),
							zone
						) }
						error={ errors.scheduled_at }
					>
						<DatePicker
							mode="datetime"
							size="sm"
							value={ toWall( scheduledIso, zone ) }
							clearable={ Boolean( over.scheduled_at ) }
							disabled={
								target.status === 'live' && ! canPublish
							}
							onChange={ ( next ) => {
								if ( ! next ) {
									dropOver( 'scheduled_at' );
									return;
								}
								const wall = String( next ).includes( 'T' )
									? next
									: `${ next }T09:00`;
								const iso = wallToIso( wall, zone );
								if ( iso ) {
									setOver( 'scheduled_at', iso );
								}
							} }
						/>
					</FormField>

					<h3 className="eo-options__section">
						{ __(
							'Search title and description',
							'editorialorbit'
						) }
					</h3>
					<p className="eo-options__hint">
						{ seoPluginSentence( target.site.seo_plugin ) }
					</p>
					<FormField
						label={ __( 'Search title', 'editorialorbit' ) }
						counter={ {
							value: ( seo.title || effective.seo?.title || '' )
								.length,
							max: 60,
						} }
						error={ errors[ 'seo.title' ] }
					>
						<Input
							value={ seo.title || '' }
							placeholder={ effective.seo?.title || '' }
							onChange={ ( v ) => setSeo( 'title', v ) }
							width="full"
						/>
					</FormField>
					<FormField
						label={ __( 'Search description', 'editorialorbit' ) }
						counter={ {
							value: (
								seo.description ||
								effective.seo?.description ||
								''
							).length,
							max: 155,
						} }
						error={ errors[ 'seo.description' ] }
					>
						<Textarea
							value={ seo.description || '' }
							placeholder={ effective.seo?.description || '' }
							rows={ 3 }
							onChange={ ( v ) => setSeo( 'description', v ) }
						/>
					</FormField>
					<FormField
						label={ __( 'Focus keyphrase', 'editorialorbit' ) }
						error={ errors[ 'seo.focus_keyword' ] }
					>
						<Input
							value={ seo.focus_keyword || '' }
							placeholder={ effective.seo?.focus_keyword || '' }
							onChange={ ( v ) => setSeo( 'focus_keyword', v ) }
						/>
					</FormField>

					<Fold
						title={ __( 'Advanced', 'editorialorbit' ) }
						summary={ __(
							'Original page · where search details are saved',
							'editorialorbit'
						) }
						variant="plain"
						headingLevel={ 3 }
					>
						<FormField
							label={ __( 'Original page', 'editorialorbit' ) }
							help={ __(
								'Where search engines are told the post first appeared.',
								'editorialorbit'
							) }
						>
							<Select
								value={ canonical }
								onChange={ setCanonical }
								options={ [
									{
										value: 'self',
										label: __(
											'This site’s own address',
											'editorialorbit'
										),
									},
									{
										value: 'master',
										label: __(
											'The main site’s address',
											'editorialorbit'
										),
									},
									{
										value: 'custom',
										label: __(
											'An address I choose',
											'editorialorbit'
										),
									},
								] }
							/>
						</FormField>
						{ canonical === 'custom' && (
							<FormField
								label={ __(
									'Original page address',
									'editorialorbit'
								) }
								error={
									errors.canonical ||
									errors[ 'seo.canonical' ]
								}
							>
								<Input
									type="url"
									value={ over.canonical || '' }
									onChange={ ( v ) =>
										setOver( 'canonical', v )
									}
									width="full"
								/>
							</FormField>
						) }
					</Fold>
				</div>
			) }
			<Dialog
				open={ removing }
				onOpenChange={ setRemoving }
				title={
					target
						? sprintf(
								/* translators: %s: site name. */
								__(
									'Remove %s from this task?',
									'editorialorbit'
								),
								target.site.name
						  )
						: ''
				}
				description={ __(
					'Choose what happens to the post already there.',
					'editorialorbit'
				) }
				size="sm"
				footerStart={
					<Button
						variant="tertiary"
						onClick={ () => remove( 'keep' ) }
					>
						{ __( 'Leave the post on the site', 'editorialorbit' ) }
					</Button>
				}
				primaryAction={ {
					label: __( 'Unpublish it there', 'editorialorbit' ),
					tone: 'danger',
					onAction: () => remove( 'unpublish' ),
					disabledReason: canPublish
						? undefined
						: __(
								'Only people who can publish can unpublish',
								'editorialorbit'
						  ),
				} }
			/>
		</Drawer>
	);
}
