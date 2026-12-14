/**
 * The campaign page's Content tab (M1-T106, EO-PLAN-031; SCR-PLAN-08 `&tab=content`).
 *
 * `GET /campaigns/{id}?include[]=content` lists the primary article of every task (title,
 * status, words and where it is published) and every file attached to or linked from those
 * tasks and the campaigns, sub-campaigns included unless "Include sub-campaigns" is off.
 * Grid or List (SegmentedControl, `&layout=list` in the URL). An article opens the task
 * page's Write tab; a file opens its Library details (`upload.php?item={id}`), or the file
 * itself for people who can't open the Media Library.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	EmptyState,
	IconExternal,
	IconGrid,
	IconList,
	IconPlus,
	List,
	ListGroup,
	ListItem,
	SegmentedControl,
	Skeleton,
	StatusPill,
	Toggle,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { taskStatusSlug } from '../common/components/TaskCard';
import './campaign-content.scss';

/** Built-in statuses StatusPill names itself. */
const BUILT_IN = [
	'draft',
	'in-review',
	'needs-changes',
	'approved',
	'scheduled',
	'published',
];

/** Layouts, the first is the default. */
export const LAYOUTS = [ 'grid', 'list' ];

/**
 * The layout in the URL.
 *
 * @param {string} search `location.search`.
 * @return {string} `grid` or `list`.
 */
export function readLayout( search ) {
	const value = new URLSearchParams( search ).get( 'layout' );
	return LAYOUTS.includes( value ) ? value : LAYOUTS[ 0 ];
}

/**
 * "1,240 words" / "No words yet".
 *
 * @param {number} count Words.
 * @return {string} Text.
 */
export function wordsLabel( count ) {
	const words = Number( count ) || 0;
	if ( words <= 0 ) {
		return __( 'No words yet', 'editorialorbit' );
	}
	return sprintf(
		/* translators: %s: number of words. */
		_n( '%s word', '%s words', words, 'editorialorbit' ),
		words.toLocaleString()
	);
}

/**
 * Where a file came from: "TSK-12 · Launch post" or "CPN-3 · Launch week".
 *
 * @param {Object} asset Asset.
 * @return {string} Text, or ''.
 */
export function fromLabel( asset ) {
	const from = asset?.from;
	if ( ! from ) {
		return '';
	}
	return [ from.ref, from.title ].filter( Boolean ).join( ' · ' );
}

/**
 * "PDF", "DOCX", "PNG": a short type from the MIME type or file name.
 *
 * @param {Object} asset Asset (`mime`, `url`).
 * @return {string} Type.
 */
export function fileType( asset ) {
	const fromUrl = String( asset?.url || '' )
		.split( '?' )[ 0 ]
		.split( '.' )
		.pop();
	if ( fromUrl && fromUrl.length <= 5 && fromUrl !== asset?.url ) {
		return fromUrl.toUpperCase();
	}
	const sub = String( asset?.mime || '' ).split( '/' )[ 1 ] || '';
	return sub.toUpperCase().slice( 0, 5 );
}

/**
 * Where an item opens: articles the Write tab, files their Library details (or the file).
 *
 * @param {Object} item Article or asset.
 * @param {string} type `article` or `asset`.
 * @return {string} URL.
 */
export function itemHref( item, type ) {
	if ( type === 'article' ) {
		return item.write_url;
	}
	return item.details_url || item.url;
}

/**
 * @param {Object} props
 * @param {Object} props.article Article.
 */
function ArticleStatus( { article } ) {
	const slug = taskStatusSlug( article );
	return (
		<StatusPill
			status={ slug }
			label={
				BUILT_IN.includes( slug ) ? undefined : article.status_label
			}
			size="sm"
		/>
	);
}

/**
 * "View on Lumen ↗" links, one per site the article is published on.
 *
 * @param {Object} props
 * @param {Object} props.article Article.
 */
function Published( { article } ) {
	const sites = article.published || [];
	if ( ! sites.length ) {
		return null;
	}
	return (
		<span className="eo-campaign-content__published">
			{ sites.map( ( site ) => (
				<a
					key={ site.url }
					href={ site.url }
					target="_blank"
					rel="noopener noreferrer"
				>
					{ sprintf(
						/* translators: %s: site name. */
						__( 'View on %s', 'editorialorbit' ),
						site.name || __( 'the site', 'editorialorbit' )
					) }
					<span className="eo-visually-hidden">
						{ __( '(opens in a new tab)', 'editorialorbit' ) }
					</span>
					<IconExternal
						size={ 14 }
						className="eo-icon-inline"
						aria-hidden="true"
					/>
				</a>
			) ) }
		</span>
	);
}

/**
 * The thumbnail square: an image, or the type or reference on a tint.
 *
 * @param {Object} props
 * @param {string} [props.src]  Image URL.
 * @param {string} props.text   Text when there is no image.
 * @param {string} [props.size] `lg` (grid) or `sm` (list).
 */
function Thumb( { src, text, size = 'lg' } ) {
	return (
		<span
			className={ `eo-campaign-content__thumb eo-campaign-content__thumb--${ size }` }
			aria-hidden="true"
		>
			{ src ? (
				<img src={ src } alt="" loading="lazy" />
			) : (
				<span className="eo-campaign-content__thumb-text">
					{ text }
				</span>
			) }
		</span>
	);
}

/**
 * The secondary line of an article.
 *
 * @param {Object} props
 * @param {Object} props.article    Article.
 * @param {number} props.campaignId This campaign.
 */
function ArticleDetails( { article, campaignId } ) {
	const parts = [ wordsLabel( article.word_count ) ];
	if ( article.campaign && article.campaign.id !== campaignId ) {
		parts.push( article.campaign.title );
	}
	return (
		<span className="eo-campaign-content__details">
			<span>{ parts.join( ' · ' ) }</span>
			<Published article={ article } />
		</span>
	);
}

/**
 * @param {Object}   props
 * @param {number}   props.campaignId Campaign.
 * @param {Function} props.api        REST client.
 * @param {boolean}  props.subs       Include sub-campaigns.
 * @param {Function} props.onSubs     `( on ) => void`.
 * @param {string}   props.layout     `grid` or `list`.
 * @param {Function} props.onLayout   `( layout ) => void`.
 * @param {Function} [props.onAdd]    Opens Add task (people who can create tasks).
 * @param {number}   [props.version]  Reload when it changes.
 */
export function CampaignContent( {
	campaignId,
	api,
	subs,
	onSubs,
	layout,
	onLayout,
	onAdd,
	version = 0,
} ) {
	const [ state, setState ] = useState( { status: 'loading' } );

	useEffect( () => {
		let live = true;
		setState( ( current ) =>
			current.status === 'ready' ? current : { status: 'loading' }
		);
		api( `/campaigns/${ campaignId }`, {
			query: {
				include: [ 'content' ],
				include_sub_campaigns: subs ? '1' : '0',
			},
		} )
			.then( ( data ) => {
				if ( live ) {
					setState( {
						status: 'ready',
						articles: data?.content?.articles || [],
						assets: data?.content?.assets || [],
					} );
				}
			} )
			.catch( ( error ) => {
				if ( live ) {
					setState( {
						status: 'error',
						message: errorMessage(
							error,
							__(
								'Couldn’t load the content. Check your connection and try again.',
								'editorialorbit'
							)
						),
					} );
				}
			} );
		return () => {
			live = false;
		};
	}, [ api, campaignId, subs, version ] );

	const articles = useMemo( () => state.articles || [], [ state ] );
	const assets = useMemo( () => state.assets || [], [ state ] );

	const toolbar = (
		<div className="eo-campaign-content__toolbar">
			<SegmentedControl
				label={ __( 'Show as', 'editorialorbit' ) }
				variant="icon-text"
				size="sm"
				value={ layout }
				onChange={ onLayout }
				options={ [
					{
						value: 'grid',
						label: __( 'Grid', 'editorialorbit' ),
						icon: IconGrid,
					},
					{
						value: 'list',
						label: __( 'List', 'editorialorbit' ),
						icon: IconList,
					},
				] }
			/>
			<Toggle
				label={ __( 'Include sub-campaigns', 'editorialorbit' ) }
				checked={ subs }
				onChange={ onSubs }
			/>
		</div>
	);

	if ( state.status === 'loading' ) {
		return (
			<div className="eo-campaign-content">
				{ toolbar }
				<Skeleton
					lines={ 4 }
					label={ __( 'Loading content', 'editorialorbit' ) }
				/>
			</div>
		);
	}

	if ( state.status === 'error' ) {
		return (
			<div className="eo-campaign-content">
				{ toolbar }
				<Banner kind="error">{ state.message }</Banner>
			</div>
		);
	}

	if ( ! articles.length && ! assets.length ) {
		return (
			<div className="eo-campaign-content">
				{ toolbar }
				<EmptyState
					message={ __(
						'No content in this campaign yet.',
						'editorialorbit'
					) }
					action={
						onAdd ? (
							<Button
								variant="secondary"
								icon={ IconPlus }
								onClick={ onAdd }
							>
								{ __( 'Add task', 'editorialorbit' ) }
							</Button>
						) : undefined
					}
				/>
			</div>
		);
	}

	const articlesLabel = sprintf(
		/* translators: %d: number of articles. */
		_n( '%d article', '%d articles', articles.length, 'editorialorbit' ),
		articles.length
	);
	const assetsLabel = sprintf(
		/* translators: %d: number of files. */
		_n( '%d file', '%d files', assets.length, 'editorialorbit' ),
		assets.length
	);

	return (
		<div className="eo-campaign-content">
			{ toolbar }
			{ layout === 'list' ? (
				<>
					{ articles.length > 0 && (
						<ListGroup
							label={ __( 'Articles', 'editorialorbit' ) }
							count={ articles.length }
							headingLevel={ 3 }
						>
							<List
								items={ articles }
								renderItem={ ( article ) => (
									<ListItem
										key={ `a${ article.task_id }` }
										leading={
											<Thumb
												src={ article.thumb }
												text={ article.ref }
												size="sm"
											/>
										}
										title={ article.title }
										href={ itemHref( article, 'article' ) }
										meta={ article.ref }
										secondary={
											<ArticleDetails
												article={ article }
												campaignId={ campaignId }
											/>
										}
										trailing={
											<ArticleStatus
												article={ article }
											/>
										}
									/>
								) }
							/>
						</ListGroup>
					) }
					{ assets.length > 0 && (
						<ListGroup
							label={ __( 'Files', 'editorialorbit' ) }
							count={ assets.length }
							headingLevel={ 3 }
						>
							<List
								items={ assets }
								renderItem={ ( asset ) => (
									<ListItem
										key={ `f${ asset.attachment_id }` }
										leading={
											<Thumb
												src={
													asset.is_image
														? asset.thumb
														: ''
												}
												text={ fileType( asset ) }
												size="sm"
											/>
										}
										title={
											asset.title || fileType( asset )
										}
										href={ itemHref( asset, 'asset' ) }
										meta={ fileType( asset ) }
										secondary={ fromLabel( asset ) }
									/>
								) }
							/>
						</ListGroup>
					) }
				</>
			) : (
				<>
					{ articles.length > 0 && (
						<section
							className="eo-campaign-content__section"
							aria-label={ articlesLabel }
						>
							<h3 className="eo-campaign-content__heading">
								{ __( 'Articles', 'editorialorbit' ) }{ ' ' }
								<span className="eo-campaign-content__count">
									{ articles.length }
								</span>
							</h3>
							<ul className="eo-campaign-content__grid">
								{ articles.map( ( article ) => (
									<li key={ `a${ article.task_id }` }>
										<Card
											as="article"
											padding="none"
											className="eo-campaign-content__card"
										>
											<Thumb
												src={ article.thumb }
												text={ article.ref }
											/>
											<div className="eo-campaign-content__body">
												<span className="eo-campaign-content__ref">
													{ article.ref }
												</span>
												<h4 className="eo-campaign-content__title">
													<a
														href={ itemHref(
															article,
															'article'
														) }
													>
														{ article.title }
													</a>
												</h4>
												<ArticleStatus
													article={ article }
												/>
												<ArticleDetails
													article={ article }
													campaignId={ campaignId }
												/>
											</div>
										</Card>
									</li>
								) ) }
							</ul>
						</section>
					) }
					{ assets.length > 0 && (
						<section
							className="eo-campaign-content__section"
							aria-label={ assetsLabel }
						>
							<h3 className="eo-campaign-content__heading">
								{ __( 'Files', 'editorialorbit' ) }{ ' ' }
								<span className="eo-campaign-content__count">
									{ assets.length }
								</span>
							</h3>
							<ul className="eo-campaign-content__grid">
								{ assets.map( ( asset ) => (
									<li key={ `f${ asset.attachment_id }` }>
										<Card
											as="article"
											padding="none"
											className="eo-campaign-content__card"
										>
											<Thumb
												src={
													asset.is_image
														? asset.thumb
														: ''
												}
												text={ fileType( asset ) }
											/>
											<div className="eo-campaign-content__body">
												<span className="eo-campaign-content__ref">
													{ fileType( asset ) }
												</span>
												<h4 className="eo-campaign-content__title">
													<a
														href={ itemHref(
															asset,
															'asset'
														) }
													>
														{ asset.title ||
															fileType( asset ) }
													</a>
												</h4>
												{ fromLabel( asset ) && (
													<span className="eo-campaign-content__details">
														{ fromLabel( asset ) }
													</span>
												) }
											</div>
										</Card>
									</li>
								) ) }
							</ul>
						</section>
					) }
				</>
			) }
		</div>
	);
}

export default CampaignContent;
