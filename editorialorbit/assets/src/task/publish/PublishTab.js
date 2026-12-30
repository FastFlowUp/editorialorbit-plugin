/**
 * The task page's Publish tab (M1-T95, SCR-WF-10, EO-PLAN-033): "Where to publish" with the
 * card for this site, its status (Live, Scheduled, "Scheduled · after approval" R44, Not
 * scheduled), address, publish time, **Preview** and **Share preview link** (EO-WF-034,
 * EO-WF-035), and the Approval check while something blocks publishing (SCR-WF-03,
 * TC-WF-005b). Schedule and Publish themselves sit in the header (ux-guidelines §5.1); the
 * card shows them locked, with the reason, when the viewer can't use them yet.
 *
 * More cards (connected sites, M2; feeds, M4) register through slots.js. The linked post's
 * Analytics summary closes the tab while the Reports module sends `metrics` (M4-T08).
 */
import { useState, useSyncExternalStore } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	Checklist,
	Dialog,
	EmptyState,
	StatusPill,
	useDateAdapter,
} from '@editorialorbit/ui';
import { DatePicker } from '@editorialorbit/ui/date';
import { errorMessage } from '../../common/api';
import {
	bareUrl,
	cardState,
	checkItems,
	gatePassed,
	isFuture,
	lockReason,
	siteLabel,
	toWall,
	wallToIso,
} from './model';
import { OverrideLink, canOverride } from './OverrideDialog';
import { AnalyticsSummary } from './AnalyticsSummary';
import { MeaningfulUpdate } from './MeaningfulUpdate';
import { headerActions } from '../model';
import { publishCardsSlot, sectionCards } from './slots';
import './publish-tab.scss';

/**
 * The card's status chip.
 *
 * @param {Object} props
 * @param {string} props.state cardState() state.
 */
export function PublishPill( { state } ) {
	switch ( state ) {
		case 'published':
			return (
				<StatusPill
					status="published"
					label={ __( 'Live', 'editorialorbit' ) }
				/>
			);
		case 'scheduled':
			return (
				<StatusPill
					status="scheduled"
					label={ __( 'Scheduled', 'editorialorbit' ) }
				/>
			);
		case 'after-approval':
			return (
				<StatusPill
					status="scheduled"
					className="eo-publish-card__pill--after-approval"
					label={ __(
						'Scheduled · after approval',
						'editorialorbit'
					) }
				/>
			);
		default:
			return (
				<StatusPill
					flag="not-scheduled"
					label={ __( 'Not scheduled', 'editorialorbit' ) }
				/>
			);
	}
}

/**
 * The line under the card's title: what happens and when. With the Workflows module off there
 * is no approval, so a task ready to go doesn't say "Approved" (R815).
 *
 * @param {string}  state           cardState() state.
 * @param {string}  time            Formatted time, or ''.
 * @param {boolean} [approval=true] Whether the Workflows module (and its approval) is on.
 * @return {string} Sentence.
 */
export function stateLine( state, time, approval = true ) {
	switch ( state ) {
		case 'published':
			return time
				? /* translators: %s: date and time. */
				  sprintf( __( 'Published %s', 'editorialorbit' ), time )
				: __( 'Published', 'editorialorbit' );
		case 'scheduled':
			/* translators: %s: date and time. */
			return sprintf( __( 'Publishes %s', 'editorialorbit' ), time );
		case 'after-approval':
			return sprintf(
				/* translators: %s: date and time. */
				__( 'Publishes %s, once it’s approved', 'editorialorbit' ),
				time
			);
		case 'ready':
			if ( ! approval ) {
				return time
					? sprintf(
							/* translators: %s: date and time. */
							__( 'Schedule it for %s.', 'editorialorbit' ),
							time
					  )
					: __(
							'Publish it now, or set a time to schedule it.',
							'editorialorbit'
					  );
			}
			return time
				? sprintf(
						/* translators: %s: date and time. */
						__( 'Approved. Schedule it for %s.', 'editorialorbit' ),
						time
				  )
				: __(
						'Approved. Publish it now, or set a time to schedule it.',
						'editorialorbit'
				  );
		default:
			return __( 'No publish time yet.', 'editorialorbit' );
	}
}

/**
 * The publish time field: a date and time in the site time zone.
 *
 * @param {Object}   props
 * @param {Object}   props.task     Task.
 * @param {string}   props.state    cardState() state.
 * @param {boolean}  props.busy     Saving.
 * @param {Function} props.onChange `( iso|null ) => Promise`.
 * @param {Function} props.onError  `( message ) => void`.
 */
function PublishTime( { task, state, busy, onChange, onError } ) {
	const dates = useDateAdapter();
	const timeZone = dates?.timeZone || 'UTC';
	const scheduled = state === 'scheduled';
	// Moving a Scheduled post needs publishing rights (TaskService::check_locks()).
	const editable =
		Boolean( task.can?.edit ) &&
		state !== 'published' &&
		( ! scheduled || Boolean( task.can?.publish ) );
	if ( ! editable ) {
		return null;
	}
	const value = toWall(
		scheduled ? task.scheduled_at || task.planned_at : task.planned_at,
		timeZone
	);

	return (
		<div className="eo-publish-card__time">
			<span className="eo-publish-card__label" id="eo-publish-time-label">
				{ __( 'Publish time', 'editorialorbit' ) }
			</span>
			<DatePicker
				mode="datetime"
				size="sm"
				aria-labelledby="eo-publish-time-label"
				value={ value }
				min={ dates?.today ? dates.today() : undefined }
				clearable={ ! scheduled }
				disabled={ busy }
				onChange={ ( next ) => {
					if ( next === null ) {
						onChange( null );
						return;
					}
					const wall =
						typeof next === 'string' && next.includes( 'T' )
							? next
							: `${ next }T09:00`;
					const iso = wallToIso( wall, timeZone );
					if ( ! iso || ! isFuture( iso ) ) {
						onError(
							__(
								'Choose a time in the future.',
								'editorialorbit'
							)
						);
						return;
					}
					onChange( iso );
				} }
			/>
		</div>
	);
}

/**
 * A refresh task's held edits on this site's card (M4-T43, analytics.md §11.5): saves don't
 * reach the live post until someone who can publish presses **Update on site** after the
 * approval check passes (`POST /tasks/{id}/content/sync` with `update_live`).
 *
 * @param {Object}   props
 * @param {Object}   props.task      Task (`hold_sync`, `can.publish`).
 * @param {Function} props.api       Client.
 * @param {Function} props.onError   `( message ) => void`.
 * @param {Function} props.onChanged Reload the task.
 */
export function HeldUpdate( { task, api, onError, onChanged } ) {
	const [ busy, setBusy ] = useState( false );
	const passed = gatePassed( task );
	const canPublish = Boolean( task.can?.publish );
	let reason = '';
	if ( ! canPublish ) {
		reason = __(
			'Someone who can publish updates the live post.',
			'editorialorbit'
		);
	} else if ( ! passed ) {
		reason = __(
			'Available once the approval check passes.',
			'editorialorbit'
		);
	}

	const update = async () => {
		setBusy( true );
		try {
			await api( `/tasks/${ task.id }/content/sync`, {
				method: 'POST',
				data: { update_live: true },
			} );
			onChanged?.();
		} catch ( error ) {
			onError(
				errorMessage(
					error,
					__( 'Couldn’t update the live post.', 'editorialorbit' )
				)
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<Banner
			kind="info"
			className="eo-publish-card__held"
			title={ __( 'Edits wait for Update on site', 'editorialorbit' ) }
			actions={
				<Button
					variant="primary"
					size="sm"
					onClick={ update }
					disabled={ Boolean( reason ) || busy }
					disabledReason={ reason || undefined }
					loading={ busy }
				>
					{ __( 'Update on site', 'editorialorbit' ) }
				</Button>
			}
		>
			{ __(
				'This is a refresh of a live post. Saves are kept as versions; the live post stays as it is until the refresh is approved and you update it.',
				'editorialorbit'
			) }
		</Banner>
	);
}

/**
 * The card for this site.
 *
 * @param {Object}   props
 * @param {Object}   props.task        Task.
 * @param {Object}   props.boot        Boot data.
 * @param {Function} [props.api]       Client (Update on site for held edits).
 * @param {Object}   props.publish     usePublish() result.
 * @param {Function} props.onPreview   `( share ) => void`.
 * @param {Function} props.onError     `( message ) => void`.
 * @param {Function} [props.onChanged] Reload the task.
 */
function ThisSiteCard( {
	task,
	boot,
	api,
	publish,
	onPreview,
	onError,
	onChanged,
} ) {
	const { state, at } = cardState( task );
	const host = siteLabel( boot );
	// Workflows off, or no review steps for this type: no approval to mention (R815, R1002).
	const approval = boot?.task?.workflows !== false && task?.run !== null;
	const time = publish.when( at );
	const reason = lockReason( task );
	const passed = gatePassed( task );
	const live = state === 'published';
	const showCheck = ! live && state !== 'scheduled' && Boolean( reason );
	const lockedLabel = isFuture( task.planned_at )
		? __( 'Schedule', 'editorialorbit' )
		: __( 'Publish', 'editorialorbit' );

	return (
		<Card
			as="section"
			padding="sm"
			className="eo-publish-card"
			aria-label={ sprintf(
				/* translators: 1: site name, 2: status, e.g. "Scheduled". */
				__( '%1$s, %2$s', 'editorialorbit' ),
				host || __( 'This site', 'editorialorbit' ),
				stateLine( state, time, approval )
			) }
			data-state={ state }
		>
			<div className="eo-publish-card__head">
				<span className="eo-publish-card__icon" aria-hidden="true">
					{ ( host || 'S' ).charAt( 0 ).toUpperCase() }
				</span>
				<div className="eo-publish-card__name">
					<h3 className="eo-publish-card__title">
						{ host || __( 'This site', 'editorialorbit' ) }
					</h3>
					<span className="eo-publish-card__sub">
						{ __( 'This site', 'editorialorbit' ) }
					</span>
				</div>
				<PublishPill state={ state } />
			</div>

			<div className="eo-publish-card__line">
				<span className="eo-publish-card__where">
					{ publish.permalink && (
						<span className="eo-publish-card__url">
							{ bareUrl( publish.permalink ) }
						</span>
					) }
					<span className="eo-publish-card__when">
						{ stateLine( state, time, approval ) }
					</span>
				</span>
				<span className="eo-publish-card__actions">
					{ ! live && (
						<>
							<Button
								variant="tertiary"
								size="sm"
								onClick={ () => onPreview( false ) }
							>
								{ __( 'Preview', 'editorialorbit' ) }
							</Button>
							<Button
								variant="tertiary"
								size="sm"
								onClick={ () => onPreview( true ) }
							>
								{ __( 'Share preview link', 'editorialorbit' ) }
							</Button>
						</>
					) }
					{ live && publish.permalink && (
						<Button
							variant="tertiary"
							size="sm"
							render={
								// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button supplies the text.
								<a
									href={ publish.permalink }
									target="_blank"
									rel="noopener noreferrer"
								/>
							}
						>
							{ __( 'View', 'editorialorbit' ) }
						</Button>
					) }
				</span>
			</div>

			<div className="eo-publish-card__footer">
				<PublishTime
					task={ task }
					state={ state }
					busy={ publish.busy === 'time' }
					onChange={ publish.changeTime }
					onError={ onError }
				/>
				{ showCheck && (
					<Button
						variant="secondary"
						size="sm"
						disabled
						disabledReason={ reason }
						className="eo-publish-card__locked"
					>
						{ lockedLabel }
					</Button>
				) }
			</div>

			{ live && api && (
				<MeaningfulUpdate
					key={ task.post_updated_at || 'none' }
					task={ task }
					api={ api }
					onError={ onError }
					onChanged={ onChanged }
				/>
			) }

			{ live && task.hold_sync && api && (
				<HeldUpdate
					task={ task }
					api={ api }
					onError={ onError }
					onChanged={ onChanged }
				/>
			) }

			{ showCheck && (
				<Checklist
					variant="check"
					className="eo-publish-card__check"
					title={ __( 'Approval check', 'editorialorbit' ) }
					items={ checkItems( task ) }
				/>
			) }
			{ showCheck && canOverride( task ) && publish.openOverride && (
				<OverrideLink onClick={ publish.openOverride } />
			) }
			{ ! showCheck && passed && state === 'ready' && (
				<p className="eo-publish-card__hint">{ publishHint( task ) }</p>
			) }
		</Card>
	);
}

/**
 * The hint under an approved, unpublished post: which button at the top of the page comes
 * next. A step still open (the workflow's own Publish step) takes the header first, and
 * Schedule or Publish shows only once it is done (QA round, R926).
 *
 * @param {Object} task Task.
 * @return {string} Hint.
 */
export function publishHint( task ) {
	const future = Boolean( task.planned_at && isFuture( task.planned_at ) );
	if ( headerActions( task ).primary === 'complete' ) {
		return future
			? __(
					'Use Complete step at the top of the page, then Schedule.',
					'editorialorbit'
			  )
			: __(
					'Use Complete step at the top of the page, then Publish, or set a publish time first.',
					'editorialorbit'
			  );
	}
	return future
		? __(
				'Use Schedule at the top of the page when you’re ready.',
				'editorialorbit'
		  )
		: __(
				'Use Publish at the top of the page, or set a publish time first.',
				'editorialorbit'
		  );
}

/**
 * The Approval check after a refused Schedule or Publish (SCR-WF-03): what's missing, in
 * one list. It opens only when something is missing.
 *
 * @param {Object}   props
 * @param {Object}   props.check        `{action, items}` or null.
 * @param {Function} props.onClose      Close.
 * @param {Function} [props.onOverride] "Publish without approval…" (administrators, SCR-WF-04).
 */
export function ApprovalCheckDialog( { check, onClose, onOverride } ) {
	const scheduling = check?.action === 'schedule';
	return (
		<Dialog
			open={ Boolean( check ) }
			onOpenChange={ ( open ) => ! open && onClose() }
			size="sm"
			title={
				scheduling
					? __( 'Before you schedule', 'editorialorbit' )
					: __( 'Before you publish', 'editorialorbit' )
			}
			description={
				scheduling
					? __(
							'Fix the items marked ✕, then schedule.',
							'editorialorbit'
					  )
					: __(
							'Fix the items marked ✕, then publish.',
							'editorialorbit'
					  )
			}
			cancelLabel={ __( 'Close', 'editorialorbit' ) }
		>
			{ check && (
				<Checklist
					variant="check"
					title={ __( 'Approval check', 'editorialorbit' ) }
					items={ check.items }
				/>
			) }
			{ check && onOverride && <OverrideLink onClick={ onOverride } /> }
		</Dialog>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.task      Task with its run.
 * @param {Object}   props.boot      Boot data.
 * @param {Function} props.api       Client.
 * @param {Object}   props.publish   usePublish() result.
 * @param {Function} props.onPreview `( share ) => void`.
 * @param {Function} props.onError   `( message ) => void`.
 * @param {Function} props.onChanged Reload the task after a card changed it.
 */
export function PublishTab( {
	task,
	boot,
	api,
	publish,
	onPreview,
	onError,
	onChanged,
} ) {
	useSyncExternalStore(
		publishCardsSlot.subscribe,
		publishCardsSlot.getVersion
	);
	const siteCards = sectionCards( 'sites' );
	const feedCards = sectionCards( 'feeds' );
	const extra = { task, boot, api, onChanged };

	return (
		<div className="eo-publish-tab">
			<div className="eo-publish-tab__head">
				<h2 className="eo-publish-tab__title">
					{ __( 'Where to publish', 'editorialorbit' ) }
				</h2>
				<span className="eo-publish-tab__intro">
					{ __(
						'Each site gets its own copy, with its own options.',
						'editorialorbit'
					) }
				</span>
			</div>

			{ task.post_id ? (
				<div className="eo-publish-tab__cards">
					<ThisSiteCard
						task={ task }
						boot={ boot }
						api={ api }
						publish={ publish }
						onPreview={ onPreview }
						onError={ onError }
						onChanged={ onChanged }
					/>
					{ siteCards.map( ( Cards, index ) => (
						<Cards key={ index } { ...extra } />
					) ) }
				</div>
			) : (
				<EmptyState
					size="inline"
					headingLevel={ 3 }
					className="eo-publish-tab__empty"
					title={ __(
						'This task doesn’t publish anywhere yet.',
						'editorialorbit'
					) }
					message={ __(
						'It gets a post on this site when writing starts; its card shows here then.',
						'editorialorbit'
					) }
				/>
			) }

			{ feedCards.length > 0 && (
				<section
					className="eo-publish-tab__feeds"
					aria-labelledby="eo-publish-feeds-title"
				>
					<div className="eo-publish-tab__head">
						<h2
							id="eo-publish-feeds-title"
							className="eo-publish-tab__title"
						>
							{ __( 'Feeds', 'editorialorbit' ) }
						</h2>
						<span className="eo-publish-tab__intro">
							{ __(
								'Lists of posts other sites and newsletters read.',
								'editorialorbit'
							) }
						</span>
					</div>
					{ feedCards.map( ( Cards, index ) => (
						<Cards key={ index } { ...extra } />
					) ) }
				</section>
			) }

			{ task.post_id && task.metrics && (
				<AnalyticsSummary metrics={ task.metrics } />
			) }
		</div>
	);
}
