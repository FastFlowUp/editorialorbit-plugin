/**
 * Settings › Admin › Branding (SCR-SET-08; EO-SET-012, EO-ADM-001…008; M5-T07).
 *
 * Saves `eorb_settings_branding` through `GET|PUT /settings/branding` with the shell's save bar.
 * The grids read the menus, dashboard widgets and admin bar items from
 * `GET /branding/admin-items` (the snapshot of an administrator's last admin page). A tick means
 * "this role sees it"; Administrators always see everything, so their column is locked.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	Checkbox,
	ColorPicker,
	Fold,
	IconButton,
	IconChevronDown,
	IconChevronUp,
	Input,
	Select,
	SettingsRow,
	SkeletonText,
	Textarea,
	Toggle,
} from '@editorialorbit/ui';
import { useSettings } from '../settings/context';
import { useSettingsForm } from '../settings/useSettingsForm';
import {
	DEFAULT_BACKGROUND,
	buttonContrast,
	gridItems,
	greetingPreview,
	isHex,
	isOwnWidget,
	landingRows,
	landingValue,
	moveRow,
	readContext,
	setAllowed,
	setShown,
	shows,
} from './branding-utils';
import './branding.scss';

const LOGO_TYPES = [ 'image/png', 'image/jpeg', 'image/svg+xml', 'image/webp' ];
const FAVICON_TYPES = [
	'image/png',
	'image/x-icon',
	'image/vnd.microsoft.icon',
	'image/svg+xml',
];

/**
 * Open the Media Library to choose one image.
 *
 * @param {Object}   options
 * @param {string}   options.title    Frame title.
 * @param {string}   options.button   Button text.
 * @param {Function} options.onSelect Gets `{id, url, name, mime, size}`.
 * @return {boolean} Whether the frame opened.
 */
function chooseImage( { title, button, onSelect } ) {
	if ( typeof window.wp?.media !== 'function' ) {
		return false;
	}
	const frame = window.wp.media( {
		title,
		button: { text: button },
		library: { type: 'image' },
		multiple: false,
	} );
	frame.on( 'select', () => {
		const picked = frame.state().get( 'selection' ).first()?.toJSON();
		if ( picked?.id ) {
			onSelect( {
				id: picked.id,
				url: picked.url,
				name: picked.filename || picked.title || '',
				mime: picked.mime || '',
				size: picked.filesizeInBytes || 0,
			} );
		}
	} );
	frame.open();
	return true;
}

/**
 * A role × item grid of checkboxes.
 *
 * @param {Object}   props
 * @param {string}   props.caption   Table caption (screen readers).
 * @param {string}   props.itemLabel First column heading.
 * @param {Array}    props.items     `{key, title}`.
 * @param {Array}    props.roles     `{key, name}`.
 * @param {Function} props.isOn      `( role, item ) => boolean`.
 * @param {Function} props.onToggle  `( role, item, on ) => void`.
 * @param {Function} props.cellLabel `( role, item ) => string`.
 */
function RoleGrid( {
	caption,
	itemLabel,
	items,
	roles,
	isOn,
	onToggle,
	cellLabel,
} ) {
	return (
		<div className="eo-branding__grid-wrap">
			<table className="eo-branding__grid">
				<caption className="screen-reader-text">{ caption }</caption>
				<thead>
					<tr>
						<th scope="col">{ itemLabel }</th>
						<th scope="col" className="eo-branding__grid-role">
							{ __( 'Administrator', 'editorialorbit' ) }
						</th>
						{ roles.map( ( role ) => (
							<th
								scope="col"
								key={ role.key }
								className="eo-branding__grid-role"
							>
								{ role.name }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ items.map( ( item ) => (
						<tr key={ item.key }>
							<th scope="row">{ item.title }</th>
							<td className="eo-branding__grid-cell">
								<Checkbox
									variant="row-select"
									checked
									disabled
									label={ sprintf(
										/* translators: %s: menu or item name. */
										__(
											'Administrators always see %s',
											'editorialorbit'
										),
										item.title
									) }
								/>
							</td>
							{ roles.map( ( role ) => (
								<td
									key={ role.key }
									className="eo-branding__grid-cell"
								>
									<Checkbox
										variant="row-select"
										checked={ isOn( role.key, item.key ) }
										label={ cellLabel( role, item ) }
										onChange={ ( on ) =>
											onToggle( role.key, item.key, on )
										}
									/>
								</td>
							) ) }
						</tr>
					) ) }
				</tbody>
			</table>
		</div>
	);
}

/**
 * Logo or favicon picker.
 *
 * @param {Object}   props
 * @param {Object}   props.image    `{id, url, name}` or null.
 * @param {string}   props.empty    Text when nothing is chosen.
 * @param {string}   props.title    Media frame title.
 * @param {Function} props.onChange Gets the image or null.
 * @param {Array}    props.types    Allowed MIME types.
 * @param {number}   props.maxBytes Largest size.
 * @param {string}   props.tooBig   Message for a wrong type or size.
 */
function ImagePicker( {
	image,
	empty,
	title,
	onChange,
	types,
	maxBytes,
	tooBig,
} ) {
	const [ problem, setProblem ] = useState( '' );
	const pick = () =>
		chooseImage( {
			title,
			button: __( 'Use this image', 'editorialorbit' ),
			onSelect: ( picked ) => {
				if (
					( picked.mime && ! types.includes( picked.mime ) ) ||
					( picked.size && picked.size > maxBytes )
				) {
					setProblem( tooBig );
					return;
				}
				setProblem( '' );
				onChange( picked );
			},
		} );

	return (
		<div className="eo-branding__image">
			<div className="eo-branding__image-row">
				<span className="eo-branding__image-thumb">
					{ image?.url ? (
						<img src={ image.url } alt="" />
					) : (
						<span className="eo-branding__image-empty">
							{ empty }
						</span>
					) }
				</span>
				<Button variant="secondary" size="sm" onClick={ pick }>
					{ image
						? __( 'Replace', 'editorialorbit' )
						: __( 'Choose image', 'editorialorbit' ) }
				</Button>
				{ image && (
					<Button
						variant="ghost"
						size="sm"
						onClick={ () => onChange( null ) }
					>
						{ __( 'Remove', 'editorialorbit' ) }
					</Button>
				) }
			</div>
			{ problem && (
				<p className="eo-branding__problem" role="alert">
					{ problem }
				</p>
			) }
		</div>
	);
}

/**
 * One colour: the compact picker and its hex field; empty means WordPress's own colour.
 *
 * @param {Object}   props
 * @param {string}   props.label    Field label.
 * @param {string}   props.value    `#rrggbb` or ''.
 * @param {string}   props.fallback Colour shown while empty.
 * @param {string}   props.error    Inline error.
 * @param {Function} props.onChange Setter.
 */
function ColorField( { label, value, fallback, error, onChange } ) {
	const [ text, setText ] = useState( value || '' );
	useEffect( () => setText( value || '' ), [ value ] );

	return (
		<div className="eo-branding__color">
			<span className="eo-branding__color-label">{ label }</span>
			<div className="eo-branding__color-controls">
				<ColorPicker
					variant="compact"
					allowCustom
					value={ isHex( value ) ? value : fallback }
					onChange={ ( hex ) => onChange( hex.toUpperCase() ) }
				/>
				<Input
					size="sm"
					value={ text }
					placeholder={ fallback }
					aria-label={ sprintf(
						/* translators: %s: colour name, e.g. Background. */
						__( '%s colour as hex', 'editorialorbit' ),
						label
					) }
					invalid={ Boolean( error ) }
					maxLength={ 7 }
					onChange={ ( next ) => {
						setText( next );
						onChange( next.trim() === '' ? '' : next.trim() );
					} }
				/>
			</div>
			{ error && (
				<span className="eo-branding__problem" role="alert">
					{ error }
				</span>
			) }
		</div>
	);
}

/**
 * The static login preview (updates as you type; SCR-SET-08 "Login preview").
 *
 * @param {Object} props
 * @param {Object} props.values  Form values.
 * @param {Object} props.logo    Chosen logo or null.
 * @param {Object} props.context Screen context.
 */
function LoginPreview( { values, logo, context } ) {
	const contrast = buttonContrast( values );
	const background = isHex( values.login_bg_color )
		? values.login_bg_color
		: DEFAULT_BACKGROUND;
	const mark = logo?.url || context.siteIconUrl;

	return (
		<figure
			className="eo-branding__preview"
			aria-label={ __( 'Login page preview', 'editorialorbit' ) }
		>
			<div
				className="eo-branding__preview-canvas"
				style={ { background } }
			>
				<div className="eo-branding__preview-brand">
					{ mark ? (
						<img
							src={ mark }
							alt=""
							className={ logo?.url ? 'is-logo' : 'is-icon' }
						/>
					) : (
						<span
							className="eo-branding__preview-mark"
							aria-hidden="true"
						/>
					) }
					{ ! logo?.url && <span>{ context.siteName }</span> }
				</div>
				<div className="eo-branding__preview-card">
					<span className="eo-branding__preview-title">
						{ __( 'Sign in', 'editorialorbit' ) }
					</span>
					<span className="eo-branding__preview-field" />
					<span className="eo-branding__preview-field" />
					<span
						className="eo-branding__preview-button"
						style={ {
							background: contrast.button,
							color: contrast.text,
						} }
					>
						{ __( 'Sign in', 'editorialorbit' ) }
					</span>
				</div>
			</div>
			<figcaption>{ __( 'Preview', 'editorialorbit' ) }</figcaption>
		</figure>
	);
}

/**
 * The section.
 */
export default function BrandingSection() {
	const { api, boot } = useSettings();
	const context = useMemo(
		() => readContext( window.eorbBrandingSettings ),
		[]
	);
	const form = useSettingsForm( 'branding', {
		savedMessage: __( 'Settings saved', 'editorialorbit' ),
	} );
	const { values, errors, setValue } = form;
	const [ items, setItems ] = useState( null );
	const [ logo, setLogo ] = useState( context.logo );
	const [ favicon, setFavicon ] = useState( context.favicon );

	useEffect( () => {
		let live = true;
		api( '/branding/admin-items' )
			.then( ( response ) => live && setItems( response ) )
			.catch( () => live && setItems( { menus: [] } ) );
		return () => {
			live = false;
		};
	}, [ api ] );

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

	const roles = context.roles;
	const menus = gridItems( items?.menus );
	const widgets = gridItems( items?.dashboard_widgets ).filter(
		( widget ) => ! isOwnWidget( widget.key )
	);
	const barNodes = gridItems( items?.admin_bar_nodes, context.lockedBar );
	const rows = landingRows( values.landing, roles );
	const contrast = buttonContrast( values );
	const userName = boot?.user?.name || '';

	const screenOptions = [
		{
			value: '',
			label: __( 'WordPress decides', 'editorialorbit' ),
		},
		{ value: 'home', label: __( 'Home', 'editorialorbit' ) },
		{
			value: 'calendar',
			label: __( 'Plan · Calendar', 'editorialorbit' ),
		},
		{ value: 'board', label: __( 'Plan · Board', 'editorialorbit' ) },
		{ value: 'dashboard', label: __( 'Dashboard', 'editorialorbit' ) },
	];
	const optionsFor = ( screen ) =>
		screen && ! screenOptions.some( ( option ) => option.value === screen )
			? [ ...screenOptions, { value: screen, label: screen } ]
			: screenOptions;
	const setRows = ( next ) => setValue( 'landing', landingValue( next ) );

	return (
		<div className="eo-branding">
			<Card
				as="section"
				title={ __( 'Simpler wp-admin', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<Toggle
					variant="trailing"
					label={ __( 'Focused admin', 'editorialorbit' ) }
					description={ __(
						'Each role sees only the menus it needs, and your login page, texts and email sender apply. Administrators always see everything. Turning it off keeps your choices.',
						'editorialorbit'
					) }
					checked={ values.enabled === true }
					onChange={ ( on ) => setValue( 'enabled', on ) }
				/>
			</Card>

			{ values.enabled !== true && (
				<Banner kind="info">
					{ __(
						'Focused admin is off, so nothing below changes wp-admin or the login page yet. You can still set things up and switch it on when you’re ready.',
						'editorialorbit'
					) }
				</Banner>
			) }

			<Card
				as="section"
				title={ __( 'Menus each role sees', 'editorialorbit' ) }
				headingLevel={ 2 }
				padding="none"
				className="eo-branding__card-table"
			>
				<p className="eo-branding__lead">
					{ __(
						'Hiding a menu doesn’t remove access; roles decide that.',
						'editorialorbit'
					) }
				</p>
				{ errors.hidden_menus && (
					<p className="eo-branding__problem" role="alert">
						{ errors.hidden_menus }
					</p>
				) }
				{ items === null ? (
					<div className="eo-branding__pad">
						<SkeletonText
							lines={ 4 }
							label={ __( 'Loading menus', 'editorialorbit' ) }
						/>
					</div>
				) : (
					<RoleGrid
						caption={ __(
							'Menus each role sees',
							'editorialorbit'
						) }
						itemLabel={ __( 'Menu', 'editorialorbit' ) }
						items={ menus }
						roles={ roles }
						isOn={ ( role, item ) =>
							shows( values.hidden_menus, role, item )
						}
						onToggle={ ( role, item, on ) =>
							setValue(
								'hidden_menus',
								setShown( values.hidden_menus, role, item, on )
							)
						}
						cellLabel={ ( role, item ) =>
							sprintf(
								/* translators: 1: role name, 2: menu name. */
								__( '%1$s sees %2$s', 'editorialorbit' ),
								role.name,
								item.title
							)
						}
					/>
				) }
			</Card>

			<Card
				as="section"
				title={ __( 'After logging in', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<p className="eo-branding__lead">
					{ __(
						'Where each role lands. Someone with several roles gets the first one in this list. A link that asks for a page still wins.',
						'editorialorbit'
					) }
				</p>
				{ errors.landing && (
					<p className="eo-branding__problem" role="alert">
						{ errors.landing }
					</p>
				) }
				{ ! context.planOn && (
					<Banner kind="warning">
						{ __(
							'Plan is turned off, so Home and Plan send people to the Dashboard.',
							'editorialorbit'
						) }
					</Banner>
				) }
				<ol className="eo-branding__landing">
					{ rows.map( ( row, index ) => (
						<li
							key={ row.role }
							className="eo-branding__landing-row"
						>
							<span className="eo-branding__landing-role">
								{ row.name }
							</span>
							<Select
								aria-label={ sprintf(
									/* translators: %s: role name. */
									__( '%s lands on', 'editorialorbit' ),
									row.name
								) }
								options={ optionsFor( row.screen ) }
								value={ row.screen }
								onChange={ ( screen ) =>
									setRows(
										rows.map( ( item, at ) =>
											at === index
												? { ...item, screen }
												: item
										)
									)
								}
							/>
							<span className="eo-branding__landing-move">
								<IconButton
									icon={ IconChevronUp }
									size="sm"
									label={ sprintf(
										/* translators: %s: role name. */
										__( 'Move %s up', 'editorialorbit' ),
										row.name
									) }
									disabled={ index === 0 || ! row.screen }
									onClick={ () =>
										setRows( moveRow( rows, index, -1 ) )
									}
								/>
								<IconButton
									icon={ IconChevronDown }
									size="sm"
									label={ sprintf(
										/* translators: %s: role name. */
										__( 'Move %s down', 'editorialorbit' ),
										row.name
									) }
									disabled={
										index === rows.length - 1 ||
										! row.screen ||
										! rows[ index + 1 ]?.screen
									}
									onClick={ () =>
										setRows( moveRow( rows, index, 1 ) )
									}
								/>
							</span>
						</li>
					) ) }
				</ol>
			</Card>

			<Fold
				title={ __( 'Advanced', 'editorialorbit' ) }
				summary={ __(
					'Dashboard widgets, other plugins’ notices, admin bar',
					'editorialorbit'
				) }
				headingLevel={ 2 }
				persistKey="eorb-settings-branding-advanced"
				className="eo-branding__advanced"
			>
				<div className="eo-branding__fold-body">
					<Toggle
						variant="trailing"
						label={ __(
							'Hide other plugins’ notices',
							'editorialorbit'
						) }
						description={ __(
							'Everyone but administrators. WordPress’s own messages and EditorialOrbit’s stay.',
							'editorialorbit'
						) }
						checked={ values.hide_foreign_notices !== false }
						onChange={ ( on ) =>
							setValue( 'hide_foreign_notices', on )
						}
					/>

					<h3 className="eo-branding__subhead">
						{ __(
							'Dashboard widgets each role sees',
							'editorialorbit'
						) }
					</h3>
					<p className="eo-branding__lead">
						{ __(
							'EditorialOrbit’s own widgets always show.',
							'editorialorbit'
						) }
					</p>
					{ widgets.length ? (
						<RoleGrid
							caption={ __(
								'Dashboard widgets each role sees',
								'editorialorbit'
							) }
							itemLabel={ __( 'Widget', 'editorialorbit' ) }
							items={ widgets }
							roles={ roles }
							isOn={ ( role, item ) =>
								(
									values.allowed_widgets?.[ role ] || []
								).includes( item )
							}
							onToggle={ ( role, item, on ) =>
								setValue(
									'allowed_widgets',
									setAllowed(
										values.allowed_widgets,
										role,
										item,
										on
									)
								)
							}
							cellLabel={ ( role, item ) =>
								sprintf(
									/* translators: 1: role name, 2: widget name. */
									__( '%1$s sees %2$s', 'editorialorbit' ),
									role.name,
									item.title
								)
							}
						/>
					) : (
						<p className="eo-branding__empty">
							{ __(
								'Open the Dashboard once and its widgets appear here.',
								'editorialorbit'
							) }
						</p>
					) }

					<h3 className="eo-branding__subhead">
						{ __(
							'Admin bar items each role sees',
							'editorialorbit'
						) }
					</h3>
					<p className="eo-branding__lead">
						{ __(
							'Notifications and the account menu always stay.',
							'editorialorbit'
						) }
					</p>
					{ barNodes.length ? (
						<RoleGrid
							caption={ __(
								'Admin bar items each role sees',
								'editorialorbit'
							) }
							itemLabel={ __( 'Item', 'editorialorbit' ) }
							items={ barNodes }
							roles={ roles }
							isOn={ ( role, item ) =>
								shows( values.hidden_admin_bar, role, item )
							}
							onToggle={ ( role, item, on ) =>
								setValue(
									'hidden_admin_bar',
									setShown(
										values.hidden_admin_bar,
										role,
										item,
										on
									)
								)
							}
							cellLabel={ ( role, item ) =>
								sprintf(
									/* translators: 1: role name, 2: admin bar item name. */
									__( '%1$s sees %2$s', 'editorialorbit' ),
									role.name,
									item.title
								)
							}
						/>
					) : (
						<p className="eo-branding__empty">
							{ __(
								'Loading admin bar items…',
								'editorialorbit'
							) }
						</p>
					) }
				</div>
			</Fold>

			<Card
				as="section"
				title={ __( 'Login page', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<div className="eo-branding__login">
					<div className="eo-branding__rows">
						<SettingsRow
							label={ __( 'Logo', 'editorialorbit' ) }
							help={ __(
								'PNG, JPG, SVG or WebP, up to 1 MB. Without one, the site icon shows.',
								'editorialorbit'
							) }
							error={ errors.login_logo_id }
						>
							<ImagePicker
								image={ logo }
								empty={ __( 'Site icon', 'editorialorbit' ) }
								title={ __(
									'Choose a login logo',
									'editorialorbit'
								) }
								types={ LOGO_TYPES }
								maxBytes={ 1048576 }
								tooBig={ __(
									'Use a PNG, JPG, SVG or WebP image up to 1 MB.',
									'editorialorbit'
								) }
								onChange={ ( image ) => {
									setLogo( image );
									setValue(
										'login_logo_id',
										image ? image.id : 0
									);
								} }
							/>
						</SettingsRow>
						<SettingsRow
							label={ __( 'Logo links to', 'editorialorbit' ) }
							help={ __(
								'Leave empty for this site’s home page.',
								'editorialorbit'
							) }
							error={ errors.login_logo_url }
						>
							<Input
								type="url"
								width="full"
								placeholder={ context.homeUrl }
								value={ values.login_logo_url || '' }
								onChange={ ( text ) =>
									setValue( 'login_logo_url', text )
								}
							/>
						</SettingsRow>
						<SettingsRow
							label={ __( 'Colours', 'editorialorbit' ) }
							help={ __(
								'We check the button text is easy to read on your colour.',
								'editorialorbit'
							) }
						>
							<div className="eo-branding__colors">
								<ColorField
									label={ __(
										'Background',
										'editorialorbit'
									) }
									value={ values.login_bg_color }
									fallback={ DEFAULT_BACKGROUND }
									error={ errors.login_bg_color }
									onChange={ ( hex ) =>
										setValue( 'login_bg_color', hex )
									}
								/>
								<ColorField
									label={ __( 'Button', 'editorialorbit' ) }
									value={ values.login_button_color }
									fallback={ contrast.button }
									error={ errors.login_button_color }
									onChange={ ( hex ) =>
										setValue( 'login_button_color', hex )
									}
								/>
								<ColorField
									label={ __(
										'Button text',
										'editorialorbit'
									) }
									value={ values.login_button_text_color }
									fallback={ contrast.text }
									error={ errors.login_button_text_color }
									onChange={ ( hex ) =>
										setValue(
											'login_button_text_color',
											hex
										)
									}
								/>
							</div>
						</SettingsRow>
						<div
							className={ `eo-branding__contrast ${
								contrast.passes ? 'is-ok' : 'is-low'
							}` }
							role="status"
						>
							{ contrast.passes ? (
								<Badge tone="ok">
									{ __( 'Easy to read', 'editorialorbit' ) }
								</Badge>
							) : (
								<Badge tone="warn">
									{ __(
										'Button text doesn’t meet WCAG AA contrast',
										'editorialorbit'
									) }
								</Badge>
							) }
							<span className="eo-branding__contrast-ratio">
								{ contrast.passes
									? sprintf(
											/* translators: %s: contrast ratio such as 7.1. */
											__(
												'Contrast %s:1, passes AA',
												'editorialorbit'
											),
											contrast.ratio.toFixed( 1 )
									  )
									: sprintf(
											/* translators: %s: contrast ratio such as 1.1. */
											__(
												'Contrast %s:1. Choose a darker button or lighter text.',
												'editorialorbit'
											),
											contrast.ratio.toFixed( 1 )
									  ) }
							</span>
						</div>
					</div>
					<LoginPreview
						values={ values }
						logo={ logo }
						context={ context }
					/>
				</div>
			</Card>

			<Card
				as="section"
				title={ __( 'wp-admin look and texts', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<div className="eo-branding__rows">
					<SettingsRow
						label={ __(
							'Always use the EditorialOrbit colours for',
							'editorialorbit'
						) }
						help={ __(
							'These roles can’t pick another colour scheme in their profile.',
							'editorialorbit'
						) }
						error={ errors.color_scheme_roles }
					>
						<div className="eo-branding__checks" role="group">
							{ roles.map( ( role ) => (
								<Checkbox
									key={ role.key }
									label={ role.name }
									checked={ (
										values.color_scheme_roles || []
									).includes( role.key ) }
									onChange={ ( on ) => {
										const current = (
											values.color_scheme_roles || []
										).filter( ( key ) => key !== role.key );
										setValue(
											'color_scheme_roles',
											on
												? [ ...current, role.key ]
												: current
										);
									} }
								/>
							) ) }
						</div>
					</SettingsRow>
					<SettingsRow
						label={ __(
							'Greeting in the admin bar',
							'editorialorbit'
						) }
						help={ sprintf(
							/* translators: %s: preview of the greeting, e.g. "Hi, Maya Chen". */
							__(
								'Replaces WordPress’s “Howdy”. %%s is the person’s name: “%s”.',
								'editorialorbit'
							),
							greetingPreview( values.howdy_text, userName )
						) }
						error={ errors.howdy_text }
						counter={ {
							value: ( values.howdy_text || '' ).length,
							max: 50,
						} }
					>
						<Input
							value={ values.howdy_text || '' }
							placeholder={
								/* translators: %s: stands for the person's name; keep it as typed. */
								__( 'Hi, %s', 'editorialorbit' )
							}
							maxLength={ 50 }
							onChange={ ( text ) =>
								setValue( 'howdy_text', text )
							}
						/>
					</SettingsRow>
					<SettingsRow
						label={ __( 'Footer text', 'editorialorbit' ) }
						help={ __(
							'Shown at the bottom of every wp-admin page. Links, bold, italics and line breaks only.',
							'editorialorbit'
						) }
						error={ errors.footer_text }
						counter={ {
							value: ( values.footer_text || '' ).length,
							max: 500,
						} }
					>
						<Textarea
							rows={ 2 }
							value={ values.footer_text || '' }
							onChange={ ( text ) =>
								setValue( 'footer_text', text )
							}
						/>
					</SettingsRow>
					<SettingsRow
						label={ __( 'Favicon', 'editorialorbit' ) }
						help={ __(
							'The browser tab icon in wp-admin. PNG, ICO or SVG, up to 200 KB.',
							'editorialorbit'
						) }
						error={ errors.favicon_id }
					>
						<ImagePicker
							image={ favicon }
							empty={ __( 'Site icon', 'editorialorbit' ) }
							title={ __( 'Choose a favicon', 'editorialorbit' ) }
							types={ FAVICON_TYPES }
							maxBytes={ 204800 }
							tooBig={ __(
								'Use a PNG, ICO or SVG image up to 200 KB.',
								'editorialorbit'
							) }
							onChange={ ( image ) => {
								setFavicon( image );
								setValue( 'favicon_id', image ? image.id : 0 );
							} }
						/>
					</SettingsRow>
				</div>
			</Card>

			<Card
				as="section"
				title={ __( 'Emails', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<div className="eo-branding__rows">
					<SettingsRow
						label={ __( 'Sent from name', 'editorialorbit' ) }
						help={ __(
							'Replaces the sender set in General for EditorialOrbit emails. Other emails don’t change.',
							'editorialorbit'
						) }
						error={ errors.sender_name }
					>
						<Input
							value={ values.sender_name || '' }
							placeholder={ context.senderDefault }
							maxLength={ 100 }
							onChange={ ( text ) =>
								setValue( 'sender_name', text )
							}
						/>
					</SettingsRow>
					<SettingsRow
						label={ __( 'Sent from address', 'editorialorbit' ) }
						help={ __(
							'Use an address your site may send from, so emails aren’t marked as spam.',
							'editorialorbit'
						) }
						error={ errors.sender_email }
					>
						<Input
							type="email"
							width="wide"
							value={ values.sender_email || '' }
							placeholder={ __(
								'content@example.com',
								'editorialorbit'
							) }
							onChange={ ( text ) =>
								setValue( 'sender_email', text )
							}
						/>
					</SettingsRow>
				</div>
			</Card>
		</div>
	);
}
