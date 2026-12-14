/**
 * "Where to publish": one card per connected site on the task's Publish tab (SCR-WF-10, M2-T39,
 * T40, T41, T44, T45, T58; EO-HUB-010…014, 018, EO-WF-042). Each card names the site, its
 * environment, what this site gets differently, the featured image, the status with its
 * date, and the actions Update on site, View, Preview, Share preview link and Options.
 * "Changed on the site" offers "Keep their edit" or "Use the EditorialOrbit version".
 * Registered into the task page's Publish tab.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Card,
	IconButton,
	IconFilters,
	IconPlus,
	StatusPill,
	useToast,
} from '@editorialorbit/ui';
import { apiFromBoot, errorMessage } from '../common/api';
import {
	actionError,
	bare,
	cardDate,
	driftSentence,
	failedSentence,
	formatSiteTime,
	ignoredFieldsSentence,
	otherZoneNote,
	overrideSummary,
	postingTo,
	relaySentence,
	statusPill,
	updateBlockedReason,
} from './model';
import { AddSitesDialog } from './AddSitesDialog';
import { OptionsDrawer } from './OptionsDrawer';
import { PausedBanner } from '../sites/PausePanel';
import { AddFeedDialog, FeedCard, RemoveFeedDialog } from './FeedCards';
import { splitTargets } from './feed-model';

/**
 * The status pill of a card.
 *
 * @param {Object} props
 * @param {string} props.status `display_status`.
 */
export function TargetPill( { status } ) {
	const pill = statusPill( status );
	return (
		<StatusPill
			status={ pill.status }
			flag={ pill.flag }
			label={ pill.label }
			className={
				pill.afterApproval
					? 'eo-publish-card__pill--after-approval'
					: undefined
			}
		/>
	);
}

/**
 * The words before a card's date, in this site's time zone and date format like this site's
 * card, the header and the Publish time field (N10, R980).
 *
 * @param {{iso: string, kind: string}} date Date.
 * @return {string} Text.
 */
function dateLine( date ) {
	const time = formatSiteTime( date.iso );
	if ( date.kind === 'published' ) {
		/* translators: %s: date and time. */
		return sprintf( __( 'Published %s', 'editorialorbit' ), time );
	}
	if ( date.kind === 'scheduled' ) {
		/* translators: %s: date and time. */
		return sprintf( __( 'Publishes %s', 'editorialorbit' ), time );
	}
	return time;
}

/**
 * One site's card.
 *
 * @param {Object}   props
 * @param {Object}   props.target     Target.
 * @param {boolean}  props.paused     Publishing is paused.
 * @param {boolean}  props.canPublish The person may publish.
 * @param {boolean}  props.canEdit    The person may edit the task.
 * @param {Function} props.act        `( target, action, data? ) => Promise`.
 * @param {Function} props.onOptions  Open the Options drawer.
 */
export function SiteCard( {
	target,
	paused,
	canPublish,
	canEdit,
	act,
	onOptions,
} ) {
	const site = target.site || {};
	const summary = overrideSummary( target );
	const date = cardDate( target );
	const zoneNote = date ? otherZoneNote( date.iso, site ) : '';
	const blocked = updateBlockedReason( { paused, canPublish, target } );
	const live = target.status === 'live' || target.status === 'out_of_sync';
	const imageFailed = ( target.warnings || [] ).some(
		( w ) => w.code === 'media_failed'
	);
	const thumb = target.effective?.featured_thumb_url;
	const ignoredFields = ignoredFieldsSentence( target, site );

	return (
		<Card
			as="section"
			padding="sm"
			className="eo-publish-card eo-site-card"
			data-state={ target.display_status }
			aria-label={ sprintf(
				/* translators: 1: site name, 2: status. */
				__( '%1$s, %2$s', 'editorialorbit' ),
				site.name,
				statusPill( target.display_status ).label
			) }
		>
			<div className="eo-publish-card__head">
				{ site.icon_url ? (
					<img
						className="eo-publish-card__icon"
						src={ site.icon_url }
						alt=""
					/>
				) : (
					<span className="eo-publish-card__icon" aria-hidden="true">
						{ ( site.name || 'S' ).charAt( 0 ).toUpperCase() }
					</span>
				) }
				<div className="eo-publish-card__name">
					<h3 className="eo-publish-card__title">
						{ site.name || site.host }
						{ site.environment === 'staging' && (
							<Badge
								variant="env"
								tone="warn"
								size="sm"
								className="eo-site-card__env"
							>
								{ __( 'Staging', 'editorialorbit' ) }
							</Badge>
						) }
					</h3>
					<span className="eo-publish-card__sub">
						{ summary || postingTo( site ) }
					</span>
				</div>
				{ thumb && (
					<img
						className="eo-site-card__thumb"
						src={ thumb }
						alt=""
						width="64"
						height="40"
					/>
				) }
				<TargetPill status={ target.display_status } />
			</div>

			<div className="eo-publish-card__line">
				<span className="eo-publish-card__where">
					{ target.permalink && (
						<span className="eo-publish-card__url">
							{ bare( target.permalink ) }
						</span>
					) }
					{ date && (
						<span className="eo-publish-card__when">
							{ dateLine( date ) }
						</span>
					) }
					{ zoneNote && (
						<span className="eo-site-card__zone">{ zoneNote }</span>
					) }
					{ target.needs_update && target.sync_from_master && (
						<span className="eo-site-card__needs">
							{ __( 'Needs updating', 'editorialorbit' ) }
						</span>
					) }
				</span>
				<span className="eo-publish-card__actions">
					{ ! live && (
						<>
							<Button
								variant="tertiary"
								size="sm"
								onClick={ () => act( target, 'preview' ) }
							>
								{ __( 'Preview', 'editorialorbit' ) }
							</Button>
							<Button
								variant="tertiary"
								size="sm"
								onClick={ () => act( target, 'preview-link' ) }
							>
								{ __( 'Share preview link', 'editorialorbit' ) }
							</Button>
						</>
					) }
					{ live && target.permalink && (
						<Button
							variant="tertiary"
							size="sm"
							render={
								// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button supplies the text.
								<a
									href={ target.permalink }
									target="_blank"
									rel="noopener noreferrer"
								/>
							}
						>
							{ __( 'View', 'editorialorbit' ) }
						</Button>
					) }
					{ target.display_status !== 'out_of_sync' && (
						<Button
							variant="secondary"
							size="sm"
							disabled={ Boolean( blocked ) }
							disabledReason={ blocked || undefined }
							onClick={ () => act( target, 'sync' ) }
						>
							{ __( 'Update on site', 'editorialorbit' ) }
						</Button>
					) }
					{ canEdit && (
						<IconButton
							icon={ IconFilters }
							size="sm"
							label={ sprintf(
								/* translators: %s: site name. */
								__( 'Options for %s', 'editorialorbit' ),
								site.name
							) }
							onClick={ () => onOptions( target ) }
						/>
					) }
				</span>
			</div>

			{ target.display_status === 'out_of_sync' && (
				<div className="eo-site-card__note" data-tone="warning">
					<span>
						{ driftSentence( target, ( iso ) =>
							formatSiteTime( iso, 'time' )
						) }{ ' ' }
						{ __(
							'Your version in EditorialOrbit is unchanged.',
							'editorialorbit'
						) }
					</span>
					<span className="eo-site-card__note-actions">
						<Button
							size="sm"
							variant="tertiary"
							disabled={ ! canPublish }
							onClick={ () =>
								act( target, 'resolve', { winner: 'site' } )
							}
						>
							{ __( 'Keep their edit', 'editorialorbit' ) }
						</Button>
						<Button
							size="sm"
							variant="secondary"
							disabled={ ! canPublish || paused }
							disabledReason={
								paused
									? __(
											'Publishing is paused',
											'editorialorbit'
									  )
									: undefined
							}
							onClick={ () =>
								act( target, 'resolve', { winner: 'master' } )
							}
						>
							{ __(
								'Use the EditorialOrbit version',
								'editorialorbit'
							) }
						</Button>
					</span>
				</div>
			) }

			{ target.sync_from_master === false &&
				target.display_status !== 'out_of_sync' && (
					<div className="eo-site-card__note">
						<span>
							{ __(
								'Updates to this site are stopped. It keeps the site’s version.',
								'editorialorbit'
							) }
						</span>
						<Button
							size="sm"
							variant="tertiary"
							disabled={ ! canPublish }
							onClick={ () => act( target, 'resume-sync' ) }
						>
							{ __( 'Resume updates', 'editorialorbit' ) }
						</Button>
					</div>
				) }

			{ target.display_status === 'relaying' && (
				<div className="eo-site-card__note" data-tone="info">
					<span>
						{ relaySentence( target, site ) }
						{ target.relay?.last_error
							? ` · ${ target.relay.last_error }`
							: '' }
					</span>
				</div>
			) }

			{ target.display_status === 'failed' && (
				<div className="eo-site-card__note" data-tone="error">
					<span>{ failedSentence( target, site ) }</span>
					<Button
						size="sm"
						variant="secondary"
						disabled={ Boolean( blocked ) }
						onClick={ () => act( target, 'sync' ) }
					>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				</div>
			) }

			{ ignoredFields && target.display_status !== 'failed' && (
				<div
					className="eo-site-card__note eo-site-card__note--fields"
					data-tone="warning"
					role="status"
				>
					<span>{ ignoredFields }</span>
				</div>
			) }

			{ imageFailed && target.display_status !== 'failed' && (
				<div className="eo-site-card__note" data-tone="warning">
					<span>
						{ sprintf(
							/* translators: %s: site name. */
							__(
								'Featured image didn’t reach %s.',
								'editorialorbit'
							),
							site.name
						) }
					</span>
					<Button
						size="sm"
						variant="tertiary"
						disabled={ Boolean( blocked ) }
						onClick={ () => act( target, 'sync' ) }
					>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				</div>
			) }

			{ target.display_status === 'blocked_environment' && (
				<p className="eo-publish-card__hint">
					{ __(
						'Not sent: this is a staging site. It won’t publish to production sites.',
						'editorialorbit'
					) }
				</p>
			) }
		</Card>
	);
}

/**
 * The connected sites of a task.
 *
 * @param {Object}   props
 * @param {Object}   props.task      Task.
 * @param {Function} props.api       REST client.
 * @param {Function} props.onChanged Reload the task.
 */
export function SiteCards( { task, api: given, onChanged } ) {
	const api = useMemo( () => given || apiFromBoot(), [ given ] );
	const toast = useToast();
	const [ targets, setTargets ] = useState( null );
	const [ pause, setPause ] = useState( window.eorbSites?.pause || null );
	const [ adding, setAdding ] = useState( false );
	const [ options, setOptions ] = useState( null );
	const [ addingFeed, setAddingFeed ] = useState( false );
	const [ removingFeed, setRemovingFeed ] = useState( null );
	const load = useCallback( async () => {
		try {
			setTargets( await api( `/tasks/${ task.id }/targets` ) );
		} catch {
			setTargets( [] );
		}
		try {
			setPause( await api( '/sites/pause' ) );
		} catch {
			// Keep the boot value.
		}
	}, [ api, task.id ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const act = useCallback(
		async ( target, action, data ) => {
			const site = target.site?.name || '';
			const path = `/tasks/${ task.id }/targets/${ target.id }/${ action }`;
			// Open the tab before the request so the browser doesn't block it.
			const tab =
				action === 'preview' ? window.open( '', '_blank' ) : null;
			try {
				const result = await api( path, { method: 'POST', data } );
				if ( action === 'sync' ) {
					toast.show( {
						message: sprintf(
							/* translators: %s: site name. */
							__( 'Sending to %s…', 'editorialorbit' ),
							site
						),
					} );
					window.setTimeout( load, 3000 );
					return;
				}
				if ( action === 'preview' ) {
					if ( tab ) {
						tab.location.href = result.preview_url;
					} else {
						window.open( result.preview_url, '_blank', 'noopener' );
					}
					return;
				}
				if ( action === 'preview-link' ) {
					try {
						await window.navigator.clipboard.writeText(
							result.preview_url
						);
					} catch {
						// The toast still names the time.
					}
					toast.show( {
						message: sprintf(
							/* translators: %s: time. */
							__(
								'Preview link copied. It works until %s.',
								'editorialorbit'
							),
							formatSiteTime( result.expires_at, 'time' )
						),
					} );
					return;
				}
				if ( action === 'resolve' ) {
					toast.show( {
						variant: 'success',
						message:
							data?.winner === 'master'
								? sprintf(
										/* translators: %s: site name. */
										__(
											'%s has the EditorialOrbit version again',
											'editorialorbit'
										),
										site
								  )
								: __(
										'Kept their edit. Updates to this site are stopped.',
										'editorialorbit'
								  ),
					} );
				}
				load();
				onChanged?.();
			} catch ( error ) {
				tab?.close();
				toast.show( {
					variant: 'error',
					message: actionError( error, site ),
				} );
			}
		},
		[ api, load, onChanged, task.id, toast ]
	);

	const removeFeed = async () => {
		const target = removingFeed;
		try {
			await api( `/tasks/${ task.id }/targets/${ target.id }`, {
				method: 'DELETE',
				query: { remote: 'keep' },
			} );
			toast.show( {
				variant: 'success',
				message: __( 'Removed from the feed', 'editorialorbit' ),
			} );
			setRemovingFeed( null );
			load();
			onChanged?.();
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		}
	};

	if ( targets === null ) {
		return null;
	}

	// Feed destinations (M4-T33) have no `site`; they get their own cards.
	const { sites: siteTargets, feeds: feedTargets } = splitTargets( targets );
	const feedsOn = window.eorbSites?.feedsOn !== false;

	const canPublish = Boolean(
		window.eorbSites?.canPublish ?? task?.can?.publish
	);
	const canEdit = Boolean( task?.can?.edit );

	const paused = Boolean( pause?.paused );

	return (
		<>
			{ paused && <PausedBanner pause={ pause } /> }
			{ siteTargets.map( ( target ) => (
				<SiteCard
					key={ target.id }
					target={ target }
					paused={ paused }
					canPublish={ canPublish }
					canEdit={ canEdit }
					act={ act }
					onOptions={ setOptions }
				/>
			) ) }
			{ feedTargets.map( ( target ) => (
				<FeedCard
					key={ `feed-${ target.feed?.id }` }
					target={ target }
					canEdit={ canEdit }
					onRemove={ setRemovingFeed }
				/>
			) ) }
			{ canEdit && (
				<div className="eo-site-cards__add">
					<Button
						variant="tertiary"
						size="sm"
						icon={ IconPlus }
						onClick={ () => setAdding( true ) }
					>
						{ __( 'Add a site', 'editorialorbit' ) }
					</Button>
					{ feedsOn && (
						<Button
							variant="tertiary"
							size="sm"
							icon={ IconPlus }
							onClick={ () => setAddingFeed( true ) }
						>
							{ __( 'Add a feed', 'editorialorbit' ) }
						</Button>
					) }
				</div>
			) }
			<AddSitesDialog
				api={ api }
				task={ task }
				open={ adding }
				added={ siteTargets }
				onClose={ () => setAdding( false ) }
				onAdded={ () => {
					setAdding( false );
					load();
					onChanged?.();
				} }
			/>
			{ feedsOn && (
				<AddFeedDialog
					api={ api }
					task={ task }
					open={ addingFeed }
					added={ feedTargets }
					onClose={ () => setAddingFeed( false ) }
					onAdded={ () => {
						setAddingFeed( false );
						load();
						onChanged?.();
					} }
				/>
			) }
			<RemoveFeedDialog
				target={ removingFeed }
				onClose={ () => setRemovingFeed( null ) }
				onRemove={ removeFeed }
			/>
			<OptionsDrawer
				api={ api }
				task={ task }
				target={ options }
				canPublish={ canPublish }
				onClose={ () => setOptions( null ) }
				onSaved={ () => {
					load();
					onChanged?.();
				} }
			/>
		</>
	);
}
