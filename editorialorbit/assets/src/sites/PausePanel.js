/**
 * Pause all publishing (SCR-SET-14, EO-HUB-016, R45c): one switch that stops everything
 * EditorialOrbit sends, on this site and the others. Pausing and resuming ask first; while
 * paused a banner says who paused it and when. Resuming sends waiting posts in order; posts
 * whose time has passed wait for "Publish now", task by task.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	FormField,
	Input,
	List,
	ListItem,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { formatSiteTime } from '../publishing-tab/model';

/**
 * The banner sentence's second part: who paused and when.
 *
 * @param {Object} pause `GET /sites/pause`.
 * @return {string} Text.
 */
export function pausedBy( pause ) {
	const who = pause?.paused_by?.name || __( 'Someone', 'editorialorbit' );
	const when = pause?.paused_at ? formatSiteTime( pause.paused_at ) : '';
	if ( when ) {
		return sprintf(
			/* translators: 1: person, 2: date and time. */
			__( 'Paused by %1$s, %2$s.', 'editorialorbit' ),
			who,
			when
		);
	}
	/* translators: %s: person. */
	return sprintf( __( 'Paused by %s.', 'editorialorbit' ), who );
}

/**
 * The banner shown while paused (also on the task page).
 *
 * @param {Object}  props
 * @param {Object}  props.pause     Pause state.
 * @param {Element} [props.actions] Actions.
 */
export function PausedBanner( { pause, actions } ) {
	// The address-changed banner claims the page first (R62c).
	if ( ! pause?.paused || window.eorbSites?.pageBanner === 'instance' ) {
		return null;
	}
	return (
		<Banner kind="warning" className="eo-sites__paused" actions={ actions }>
			{ __(
				"Publishing is paused for EditorialOrbit content. Posts edited in WordPress and other posts aren't affected.",
				'editorialorbit'
			) }{ ' ' }
			{ pausedBy( pause ) }
			{ pause.reason ? ` “${ pause.reason }”` : '' }
		</Banner>
	);
}

/**
 * @param {Object}   props
 * @param {Function} props.api REST client.
 */
export function PausePanel( { api } ) {
	const toast = useToast();
	const [ pause, setPause ] = useState( window.eorbSites?.pause || null );
	const [ asking, setAsking ] = useState( null );
	const [ reason, setReason ] = useState( '' );
	const [ overdue, setOverdue ] = useState( [] );

	const load = useCallback( async () => {
		try {
			setPause( await api( '/sites/pause' ) );
		} catch {
			// The banner keeps what the page loaded with.
		}
	}, [ api ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const put = useCallback(
		async ( paused, extra = {} ) => {
			try {
				const next = await api( '/sites/pause', {
					method: 'PUT',
					data: { paused, confirm: true, reason, ...extra },
				} );
				setPause( next );
				if ( window.eorbSites ) {
					window.eorbSites.pause = next;
				}
				setOverdue( next.overdue || [] );
				return next;
			} catch ( error ) {
				toast.show( {
					variant: 'error',
					message: errorMessage( error ),
				} );
				return null;
			}
		},
		[ api, reason, toast ]
	);

	const paused = Boolean( pause?.paused );

	return (
		<section
			className="eo-sites__pause"
			aria-labelledby="eo-sites-pause-title"
		>
			<PausedBanner
				pause={ pause }
				actions={
					<Button
						variant="secondary"
						size="sm"
						onClick={ () => setAsking( 'resume' ) }
					>
						{ __( 'Resume publishing', 'editorialorbit' ) }
					</Button>
				}
			/>
			{ ! paused && (
				<div className="eo-sites__pause-row">
					<div>
						<h2
							id="eo-sites-pause-title"
							className="eo-sites__title"
						>
							{ __( 'Pause all publishing', 'editorialorbit' ) }
						</h2>
						<p className="eo-sites__intro">
							{ __(
								'Stops everything EditorialOrbit publishes, on this site and your other sites. Use it for an embargo or an incident.',
								'editorialorbit'
							) }
						</p>
					</div>
					<Button
						variant="danger-secondary"
						onClick={ () => setAsking( 'pause' ) }
					>
						{ __( 'Pause publishing', 'editorialorbit' ) }
					</Button>
				</div>
			) }

			{ overdue.length > 0 && (
				<Banner
					kind="info"
					title={ __( 'These are late', 'editorialorbit' ) }
				>
					{ __(
						'Their time passed while publishing was paused. Publish each one now, or reschedule it on its task.',
						'editorialorbit'
					) }
					<List
						className="eo-sites__overdue"
						label={ __( 'Late posts', 'editorialorbit' ) }
					>
						{ overdue.map( ( item ) => (
							<ListItem
								key={ `${ item.task_id }-${
									item.target_id || 0
								}` }
								title={ item.title || `#${ item.task_id }` }
								actions={
									<Button
										size="sm"
										variant="secondary"
										onClick={ async () => {
											const next = await put( false, {
												resume_overdue: [
													item.task_id,
												],
											} );
											if ( next ) {
												toast.show( {
													message: __(
														'Sent',
														'editorialorbit'
													),
												} );
											}
										} }
									>
										{ __(
											'Publish now',
											'editorialorbit'
										) }
									</Button>
								}
							/>
						) ) }
					</List>
				</Banner>
			) }

			<Dialog
				open={ asking === 'pause' }
				onOpenChange={ ( open ) => ! open && setAsking( null ) }
				title={ __( 'Pause all publishing?', 'editorialorbit' ) }
				description={ __(
					'Nothing EditorialOrbit sends will publish on this site or your other sites until you resume. Posts people edit straight in WordPress aren’t affected.',
					'editorialorbit'
				) }
				size="md"
				primaryAction={ {
					label: __( 'Pause publishing', 'editorialorbit' ),
					tone: 'danger',
					onAction: async () => {
						if ( await put( true ) ) {
							setAsking( null );
							toast.show( {
								message: __(
									'Publishing is paused',
									'editorialorbit'
								),
							} );
						}
					},
				} }
			>
				<FormField
					label={ __( 'Why are you pausing?', 'editorialorbit' ) }
					help={ __(
						'Shown in the banner everyone sees, and in the activity log.',
						'editorialorbit'
					) }
					optional
				>
					<Input
						value={ reason }
						maxLength={ 200 }
						onChange={ setReason }
					/>
				</FormField>
			</Dialog>

			<Dialog
				open={ asking === 'resume' }
				onOpenChange={ ( open ) => ! open && setAsking( null ) }
				title={ __( 'Resume publishing?', 'editorialorbit' ) }
				description={
					pause?.waiting
						? sprintf(
								/* translators: %d: number of waiting posts. */
								_n(
									'%d waiting post will publish now, in its scheduled order. Posts more than their time late wait for you.',
									'%d waiting posts will publish now, in their scheduled order. Posts more than their time late wait for you.',
									pause.waiting,
									'editorialorbit'
								),
								pause.waiting
						  )
						: __(
								'Scheduled posts publish again at their times.',
								'editorialorbit'
						  )
				}
				size="sm"
				primaryAction={ {
					label: __( 'Resume publishing', 'editorialorbit' ),
					onAction: async () => {
						const next = await put( false );
						if ( next ) {
							setAsking( null );
							toast.show( {
								variant: 'success',
								message: __(
									'Publishing resumed',
									'editorialorbit'
								),
							} );
						}
					},
				} }
			/>
		</section>
	);
}
