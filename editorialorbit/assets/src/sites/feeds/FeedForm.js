/**
 * Sites & feeds › Add feed / a feed's settings (SCR-HUB-06, M4-T31, M4-T34; EO-FEED-005,
 * EO-FEED-008): name and address, what goes in it (tasks that add it, a rule by campaign, label,
 * category or site), how many posts, what each post includes, extra data, who can read it.
 * A private feed's link key is shown once after it is made; "Make a new link" confirms in the
 * page and stops the old key at once. Delete sits under Advanced.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Banner,
	Breadcrumb,
	Button,
	Card,
	Checkbox,
	CheckboxGroup,
	Combobox,
	Dialog,
	Fold,
	FormField,
	Input,
	RadioGroup,
	SkeletonText,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage, fieldErrors } from '../../common/api';
import {
	FORMATS,
	bodyFromDraft,
	deleteSentence,
	draftFromFeed,
	emptyDraft,
	feedUrl,
	formErrors,
	formatName,
	slugify,
	validateDraft,
} from './feeds-model';

/**
 * A `wp/v2` list, or [] when it can't be read.
 *
 * @param {string} path Path below `/wp/v2`.
 * @return {Promise<Array>} List.
 */
async function wpList( path ) {
	try {
		const list = await apiFetch( { path: `/wp/v2${ path }` } );
		return Array.isArray( list ) ? list : [];
	} catch {
		return [];
	}
}

/**
 * The choices of the rule and extensions pickers.
 *
 * @param {Function} api REST client.
 * @return {Promise<Object>} `{campaigns, labels, labelValues, categories, sites, fields}` options.
 */
export async function loadChoices( api ) {
	const safe = ( promise ) => promise.catch( () => [] );
	const [ campaigns, types, categories, sites, fields ] = await Promise.all( [
		safe(
			api( '/campaigns', { query: { status: 'all', per_page: 500 } } )
		),
		safe( api( '/label-types' ) ),
		wpList( '/categories?per_page=100&_fields=id,name' ),
		safe( api( '/sites' ) ),
		safe( api( '/fields' ) ),
	] );
	const typeList = Array.isArray( types ) ? types : [];
	const values = await Promise.all(
		typeList.map( async ( type ) =>
			type.rest_base
				? (
						await wpList(
							`/${ type.rest_base }?per_page=100&_fields=slug,name`
						)
				  ).map( ( term ) => ( {
						value: `${ type.slug }:${ term.slug }`,
						label: term.name,
						group: type.name,
				  } ) )
				: []
		)
	);
	return {
		campaigns: ( Array.isArray( campaigns ) ? campaigns : [] ).map(
			( c ) => ( { value: String( c.id ), label: c.title || '' } )
		),
		labels: typeList.map( ( type ) => ( {
			value: type.slug,
			label: type.name,
		} ) ),
		labelValues: values.flat(),
		categories: categories.map( ( c ) => ( {
			value: String( c.id ),
			label: c.name,
		} ) ),
		sites: ( Array.isArray( sites ) ? sites : [] ).map( ( s ) => ( {
			value: String( s.id ),
			label: s.name || s.host || '',
		} ) ),
		fields: ( Array.isArray( fields ) ? fields : [] )
			.filter( ( f ) => f.is_active !== false )
			.map( ( f ) => ( { value: f.key, label: f.label || f.key } ) ),
	};
}

/**
 * The private link, shown once, with Copy.
 *
 * @param {Object} props
 * @param {Object} props.urls Format => URL with the key.
 */
function OneTimeLinks( { urls } ) {
	return (
		<Banner kind="success" className="eo-feed-form__links">
			<p>
				{ __(
					'Copy the private link now. For safety it isn’t shown again.',
					'editorialorbit'
				) }
			</p>
			{ Object.entries( urls || {} ).map( ( [ format, url ] ) => (
				<FormField key={ format } label={ formatName( format ) }>
					<Input
						variant="readonly"
						width="full"
						value={ url }
						readOnly
						copyable
					/>
				</FormField>
			) ) }
		</Banner>
	);
}

/**
 * @param {Object}       props
 * @param {Function}     props.api    REST client.
 * @param {number|'new'} props.feedId Feed ID or `new`.
 * @param {Function}     props.goFeed `( feed, preview? ) => void`; 0 returns to the list.
 */
export function FeedForm( { api, feedId, goFeed } ) {
	const toast = useToast();
	const creating = feedId === 'new';
	const [ feed, setFeed ] = useState( null );
	const [ draft, setDraft ] = useState( creating ? emptyDraft() : null );
	const [ errors, setErrors ] = useState( {} );
	const [ loadError, setLoadError ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const [ choices, setChoices ] = useState( null );
	const [ links, setLinks ] = useState( null );
	const [ confirmKey, setConfirmKey ] = useState( false );
	const [ deleting, setDeleting ] = useState( false );

	useEffect( () => {
		if ( creating ) {
			return;
		}
		api( `/feeds/${ feedId }` )
			.then( ( loaded ) => {
				setFeed( loaded );
				setDraft( draftFromFeed( loaded ) );
			} )
			.catch( ( failed ) =>
				setLoadError(
					errorMessage(
						failed,
						__( 'Couldn’t load the feed.', 'editorialorbit' )
					)
				)
			);
	}, [ api, creating, feedId ] );

	useEffect( () => {
		loadChoices( api ).then( setChoices );
	}, [ api ] );

	const change = useCallback( ( patch ) => {
		setDraft( ( current ) => {
			const next = { ...current, ...patch };
			if ( 'name' in patch && ! current.slugTouched ) {
				next.slug = slugify( patch.name );
			}
			return next;
		} );
		setErrors( ( current ) => {
			const next = { ...current };
			Object.keys( patch ).forEach( ( key ) => delete next[ key ] );
			return next;
		} );
	}, [] );

	const changeRule = useCallback(
		( patch ) =>
			setDraft( ( current ) => ( {
				...current,
				rule: { ...current.rule, ...patch },
			} ) ),
		[]
	);

	const save = async () => {
		const found = validateDraft( draft );
		if ( Object.keys( found ).length ) {
			setErrors( found );
			return;
		}
		setSaving( true );
		try {
			const isNew = ! feed?.id;
			const saved = await api( isNew ? '/feeds' : `/feeds/${ feed.id }`, {
				method: isNew ? 'POST' : 'PATCH',
				data: bodyFromDraft( draft ),
			} );
			setFeed( saved );
			setDraft( draftFromFeed( saved ) );
			setErrors( {} );
			if ( saved.private_urls ) {
				setLinks( saved.private_urls );
			}
			toast.show( {
				variant: 'success',
				message: isNew
					? __( 'Feed created', 'editorialorbit' )
					: __( 'Saved', 'editorialorbit' ),
			} );
			if ( isNew ) {
				window.history.replaceState(
					{ tab: 'sites' },
					'',
					feedUrl( window.location.href, saved.id )
				);
			}
		} catch ( failed ) {
			const fields = fieldErrors( failed );
			if ( fields ) {
				setErrors( formErrors( fields ) );
			} else {
				toast.show( {
					variant: 'error',
					message: errorMessage( failed ),
				} );
			}
		} finally {
			setSaving( false );
		}
	};

	const newKey = async () => {
		try {
			const result = await api( `/feeds/${ feed.id }/regenerate-token`, {
				method: 'POST',
				data: { confirm: true },
			} );
			setLinks( result.urls );
			setFeed( { ...feed, token_last4: result.token_last4 } );
			setConfirmKey( false );
			toast.show( {
				variant: 'success',
				message: __(
					'New link made. The old link no longer works.',
					'editorialorbit'
				),
			} );
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	const remove = async () => {
		try {
			await api( `/feeds/${ feed.id }`, { method: 'DELETE' } );
			toast.show( {
				variant: 'success',
				message: __( 'Feed deleted', 'editorialorbit' ),
			} );
			goFeed( 0 );
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	const savedId = feed?.id || 0;
	const title =
		creating && ! savedId
			? __( 'Add feed', 'editorialorbit' )
			: draft?.name || feed?.name || '';
	const header = (
		<div className="eo-feed-form__header">
			<Breadcrumb
				items={ [
					{
						label: __( 'Sites & feeds', 'editorialorbit' ),
						href: feedUrl( window.location.href, 0 ),
					},
					{ label: title },
				] }
			/>
			{ savedId > 0 && (
				<Button
					variant="secondary"
					onClick={ () => goFeed( savedId, true ) }
				>
					{ __( 'Preview', 'editorialorbit' ) }
				</Button>
			) }
		</div>
	);

	if ( loadError ) {
		return (
			<div className="eo-feed-form">
				{ header }
				<Banner kind="error">{ loadError }</Banner>
			</div>
		);
	}
	if ( ! draft ) {
		return (
			<div className="eo-feed-form">
				{ header }
				<Card>
					<SkeletonText
						lines={ 6 }
						label={ __( 'Loading the feed', 'editorialorbit' ) }
					/>
				</Card>
			</div>
		);
	}

	const opts = choices || {};
	const ruleOn = draft.useRule;

	return (
		<div className="eo-feed-form">
			{ header }

			{ links && <OneTimeLinks urls={ links } /> }

			<Card
				as="section"
				title={ __( 'Feed', 'editorialorbit' ) }
				headingLevel={ 2 }
			>
				<FormField
					label={ __( 'Name', 'editorialorbit' ) }
					help={ __(
						'Shown as the feed title in readers.',
						'editorialorbit'
					) }
					error={ errors.name }
					required
				>
					<Input
						value={ draft.name }
						maxLength={ 100 }
						width="wide"
						placeholder={ __(
							'e.g. Partner newsletter',
							'editorialorbit'
						) }
						onChange={ ( value ) => change( { name: value } ) }
					/>
				</FormField>

				<FormField
					label={ __( 'What goes in it', 'editorialorbit' ) }
					error={ errors.selection }
					layout="group"
				>
					<div className="eo-feed-form__source">
						<Checkbox
							label={ __(
								'Tasks that add this feed',
								'editorialorbit'
							) }
							description={ __(
								'Added under “Where to publish” on a task’s Publish tab.',
								'editorialorbit'
							) }
							checked={ draft.targeted }
							onChange={ ( on ) =>
								change( { targeted: on, selection: undefined } )
							}
						/>
						<Checkbox
							label={ __(
								'Posts that match a rule',
								'editorialorbit'
							) }
							description={ __(
								'Conditions combine: a post must match every kind you fill in.',
								'editorialorbit'
							) }
							checked={ ruleOn }
							onChange={ ( on ) =>
								change( { useRule: on, selection: undefined } )
							}
						/>
					</div>
				</FormField>

				{ ruleOn && (
					<div
						className="eo-feed-form__rule"
						role="group"
						aria-label={ __( 'Rule', 'editorialorbit' ) }
					>
						<FormField label={ __( 'Campaign', 'editorialorbit' ) }>
							<Combobox
								multiple
								options={ opts.campaigns || [] }
								value={ draft.rule.campaign }
								placeholder={ __(
									'Any campaign',
									'editorialorbit'
								) }
								onChange={ ( value ) =>
									changeRule( { campaign: value } )
								}
							/>
						</FormField>
						{ draft.rule.campaign.length > 0 && (
							<Toggle
								size="sm"
								label={ __(
									'Include sub-campaigns',
									'editorialorbit'
								) }
								checked={ draft.rule.include_sub_campaigns }
								onChange={ ( on ) =>
									changeRule( { include_sub_campaigns: on } )
								}
							/>
						) }
						<FormField label={ __( 'Label', 'editorialorbit' ) }>
							<Combobox
								multiple
								options={ opts.labelValues || [] }
								value={ draft.rule.label }
								placeholder={ __(
									'Any label',
									'editorialorbit'
								) }
								onChange={ ( value ) =>
									changeRule( { label: value } )
								}
							/>
						</FormField>
						<FormField label={ __( 'Category', 'editorialorbit' ) }>
							<Combobox
								multiple
								options={ opts.categories || [] }
								value={ draft.rule.category }
								placeholder={ __(
									'Any category',
									'editorialorbit'
								) }
								onChange={ ( value ) =>
									changeRule( { category: value } )
								}
							/>
						</FormField>
						{ ( opts.sites || [] ).length > 1 && (
							<FormField
								label={ __( 'Site', 'editorialorbit' ) }
								help={ __(
									'Posts already live on these sites.',
									'editorialorbit'
								) }
							>
								<Combobox
									multiple
									options={ opts.sites }
									value={ draft.rule.site }
									placeholder={ __(
										'Any site',
										'editorialorbit'
									) }
									onChange={ ( value ) =>
										changeRule( { site: value } )
									}
								/>
							</FormField>
						) }
					</div>
				) }

				<FormField
					label={ __( 'Number of posts', 'editorialorbit' ) }
					help={ __(
						'Newest first, by publish date. 1 to 100.',
						'editorialorbit'
					) }
					error={ errors.item_count }
				>
					<Input
						variant="number"
						type="number"
						min={ 1 }
						max={ 100 }
						value={ draft.item_count }
						suffix={ __( 'newest', 'editorialorbit' ) }
						onChange={ ( value ) =>
							change( { item_count: value } )
						}
					/>
				</FormField>

				<FormField
					label={ __( 'Who can read it', 'editorialorbit' ) }
					layout="group"
				>
					<RadioGroup
						value={ draft.visibility }
						onChange={ ( value ) =>
							change( { visibility: value } )
						}
						options={ [
							{
								value: 'public',
								label: __(
									'Anyone with the link',
									'editorialorbit'
								),
							},
							{
								value: 'private',
								label: __( 'Private link', 'editorialorbit' ),
								description: __(
									'Readers need the link with its key. You can make a new link any time.',
									'editorialorbit'
								),
							},
						] }
					/>
				</FormField>

				{ feed?.visibility === 'private' &&
					draft.visibility === 'private' && (
						<div className="eo-feed-form__key">
							<span>
								{ feed.token_last4
									? sprintf(
											/* translators: %s: last 4 characters of the link key. */
											__(
												'Private link key ends in …%s',
												'editorialorbit'
											),
											feed.token_last4
									  )
									: __( 'Private link', 'editorialorbit' ) }
							</span>
							<Button
								variant="tertiary"
								size="sm"
								onClick={ () => setConfirmKey( true ) }
							>
								{ __( 'Make a new link', 'editorialorbit' ) }
							</Button>
						</div>
					) }
				{ confirmKey && (
					<Banner
						kind="warning"
						actions={
							<>
								<Button
									variant="tertiary"
									size="sm"
									onClick={ () => setConfirmKey( false ) }
								>
									{ __( 'Cancel', 'editorialorbit' ) }
								</Button>
								<Button
									variant="danger"
									size="sm"
									onClick={ newKey }
								>
									{ __(
										'Make a new link',
										'editorialorbit'
									) }
								</Button>
							</>
						}
					>
						{ __(
							'The old link stops working at once. Readers need the new one.',
							'editorialorbit'
						) }
					</Banner>
				) }
			</Card>

			<Fold
				title={ __( 'Formats', 'editorialorbit' ) }
				summary={ draft.formats.map( formatName ).join( ' · ' ) }
				defaultOpen={ creating || Boolean( errors.formats ) }
				variant="boxed"
			>
				<CheckboxGroup
					label={ __( 'Formats', 'editorialorbit' ) }
					value={ draft.formats }
					onChange={ ( value ) => change( { formats: value } ) }
				>
					{ FORMATS.map( ( format ) => (
						<Checkbox
							key={ format }
							value={ format }
							label={ formatName( format ) }
							description={ feed?.urls?.[ format ] || undefined }
						/>
					) ) }
				</CheckboxGroup>
				{ errors.formats && (
					<p className="eo-feed-form__error" role="alert">
						{ errors.formats }
					</p>
				) }
			</Fold>

			<Fold
				title={ __( 'What each post includes', 'editorialorbit' ) }
				summary={
					( draft.content_mode === 'full'
						? __( 'Full content', 'editorialorbit' )
						: __( 'Excerpt', 'editorialorbit' ) ) +
					( draft.include_image
						? ' · ' + __( 'Featured image', 'editorialorbit' )
						: '' )
				}
				variant="boxed"
			>
				<RadioGroup
					label={ __( 'Text', 'editorialorbit' ) }
					value={ draft.content_mode }
					onChange={ ( value ) => change( { content_mode: value } ) }
					variant="inline"
					options={ [
						{
							value: 'full',
							label: __( 'Full content', 'editorialorbit' ),
						},
						{
							value: 'excerpt',
							label: __( 'Excerpt', 'editorialorbit' ),
						},
					] }
				/>
				<Toggle
					label={ __( 'Featured image', 'editorialorbit' ) }
					description={ __(
						'JPEG or PNG, with its alt text.',
						'editorialorbit'
					) }
					checked={ draft.include_image }
					onChange={ ( on ) => change( { include_image: on } ) }
				/>
			</Fold>

			<Fold
				title={ __( 'Advanced', 'editorialorbit' ) }
				variant="boxed"
				defaultOpen={ Boolean( errors.slug ) }
			>
				<FormField
					label={ __( 'Address', 'editorialorbit' ) }
					help={ __(
						'Lower-case letters, numbers and hyphens. Changing it moves the feed.',
						'editorialorbit'
					) }
					error={ errors.slug }
				>
					<Input
						variant="mono"
						prefix="/feed/eo/"
						value={ draft.slug }
						maxLength={ 60 }
						onChange={ ( value ) =>
							change( { slug: value, slugTouched: true } )
						}
					/>
				</FormField>
				<FormField
					label={ __( 'Extra data: labels', 'editorialorbit' ) }
					help={ __(
						'Sent as _editorialorbit in JSON and as eo: elements in RSS and Atom.',
						'editorialorbit'
					) }
				>
					<Combobox
						multiple
						options={ opts.labels || [] }
						value={ draft.extensions.labels }
						placeholder={ __( 'No labels', 'editorialorbit' ) }
						onChange={ ( value ) =>
							change( {
								extensions: {
									...draft.extensions,
									labels: value,
								},
							} )
						}
					/>
				</FormField>
				<FormField
					label={ __(
						'Extra data: custom fields',
						'editorialorbit'
					) }
				>
					<Combobox
						multiple
						options={ opts.fields || [] }
						value={ draft.extensions.fields }
						placeholder={ __(
							'No custom fields',
							'editorialorbit'
						) }
						onChange={ ( value ) =>
							change( {
								extensions: {
									...draft.extensions,
									fields: value,
								},
							} )
						}
					/>
				</FormField>
				{ savedId > 0 && (
					<Button
						variant="danger-secondary"
						onClick={ () => setDeleting( true ) }
					>
						{ __( 'Delete feed', 'editorialorbit' ) }
					</Button>
				) }
			</Fold>

			<div className="eo-feed-form__save">
				<span className="eo-feed-form__note">
					{ __(
						'Nothing changes for readers until you save.',
						'editorialorbit'
					) }
				</span>
				{ creating && ! savedId && (
					<Button variant="tertiary" onClick={ () => goFeed( 0 ) }>
						{ __( 'Cancel', 'editorialorbit' ) }
					</Button>
				) }
				<Button variant="primary" loading={ saving } onClick={ save }>
					{ creating && ! savedId
						? __( 'Create feed', 'editorialorbit' )
						: __( 'Save changes', 'editorialorbit' ) }
				</Button>
			</div>

			<Dialog
				open={ deleting }
				onOpenChange={ ( open ) => ! open && setDeleting( false ) }
				title={ sprintf(
					/* translators: %s: feed name. */
					__( 'Delete %s?', 'editorialorbit' ),
					feed?.name || ''
				) }
				description={ deleteSentence( feed ) }
				size="sm"
				primaryAction={ {
					label: __( 'Delete feed', 'editorialorbit' ),
					tone: 'danger',
					onAction: remove,
				} }
			/>
		</div>
	);
}

export default FeedForm;
