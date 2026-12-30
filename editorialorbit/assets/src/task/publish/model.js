/**
 * Pure helpers for the Publish tab (M1-T95, SCR-WF-10) and the header's Schedule and Publish
 * actions (ux-guidelines §5.1): this site's card state, the Approval check rows, the publish
 * time in the site time zone and the header's publish action.
 *
 * The publish time is the task's planned date (R142: planned and publish dates are one
 * value). Scheduling sends `PATCH /tasks/{id}` `status: scheduled`, which takes the linked
 * post through the Approval check (`WorkflowService::publish()`); unscheduling sends
 * `status: approved` (WF rule 8).
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	checklistItems,
	firstBlocking,
	fixHref,
	taskResults,
} from '../checklist/model';

const WALL = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/;

/**
 * Wall-clock parts of an instant in a time zone.
 *
 * @param {number} instant  Milliseconds since the epoch.
 * @param {string} timeZone IANA name or `+01:00`.
 * @return {{year: number, month: number, day: number, hour: number, minute: number}} Parts.
 */
function wallParts( instant, timeZone ) {
	let format;
	try {
		format = new Intl.DateTimeFormat( 'en-US', {
			timeZone: timeZone || 'UTC',
			hourCycle: 'h23',
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			minute: '2-digit',
		} );
	} catch {
		format = new Intl.DateTimeFormat( 'en-US', {
			timeZone: 'UTC',
			hourCycle: 'h23',
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			minute: '2-digit',
		} );
	}
	const parts = format.formatToParts( new Date( instant ) );
	const get = ( type ) =>
		Number( parts.find( ( part ) => part.type === type )?.value ?? 0 );
	return {
		year: get( 'year' ),
		month: get( 'month' ),
		day: get( 'day' ),
		hour: get( 'hour' ) % 24,
		minute: get( 'minute' ),
	};
}

/**
 * Minutes the zone is ahead of UTC at an instant.
 *
 * @param {number} instant  Milliseconds.
 * @param {string} timeZone Zone.
 * @return {number} Offset in minutes.
 */
function zoneOffset( instant, timeZone ) {
	const { year, month, day, hour, minute } = wallParts( instant, timeZone );
	const asUtc = Date.UTC( year, month - 1, day, hour, minute );
	return Math.round(
		( asUtc - Math.floor( instant / 60000 ) * 60000 ) / 60000
	);
}

const pad = ( value ) => String( value ).padStart( 2, '0' );

/**
 * An ISO instant as the DatePicker's wall-clock value in the site time zone.
 *
 * @param {string|null} iso      ISO date-time.
 * @param {string}      timeZone Site time zone.
 * @return {string|null} `YYYY-MM-DDTHH:mm`, or null.
 */
export function toWall( iso, timeZone ) {
	const instant = iso ? new Date( iso ).getTime() : NaN;
	if ( Number.isNaN( instant ) ) {
		return null;
	}
	const { year, month, day, hour, minute } = wallParts( instant, timeZone );
	return `${ year }-${ pad( month ) }-${ pad( day ) }T${ pad( hour ) }:${ pad(
		minute
	) }`;
}

/**
 * A wall-clock `YYYY-MM-DDTHH:mm` in the site time zone as an ISO instant (UTC), the form
 * `PATCH /tasks/{id}` takes for `planned_at`. Daylight saving changes are checked twice.
 *
 * @param {string} wall     Wall-clock value.
 * @param {string} timeZone Site time zone.
 * @return {string|null} `YYYY-MM-DDTHH:mm:00Z`, or null.
 */
export function wallToIso( wall, timeZone ) {
	const match = WALL.exec( wall || '' );
	if ( ! match ) {
		return null;
	}
	const [ , year, month, day, hour, minute ] = match.map( Number );
	const base = Date.UTC( year, month - 1, day, hour, minute );
	let instant = base - zoneOffset( base, timeZone ) * 60000;
	instant = base - zoneOffset( instant, timeZone ) * 60000;
	return new Date( instant ).toISOString().replace( /\.\d{3}Z$/, 'Z' );
}

/**
 * Whether an ISO time is still ahead.
 *
 * @param {string|null} iso ISO date-time.
 * @param {number}      now Milliseconds.
 * @return {boolean} In the future.
 */
export function isFuture( iso, now = Date.now() ) {
	const time = iso ? new Date( iso ).getTime() : NaN;
	return ! Number.isNaN( time ) && time > now;
}

/**
 * Whether the task's Approval check passes for publishing: approved (or Scheduled), and the
 * run's gate is open. Without a run (Workflows off, or a type without steps) nothing waits.
 *
 * @param {Object} task Task with `run` (`include[]=run`).
 * @return {boolean} Passed.
 */
export function gatePassed( task ) {
	if ( ! task?.run ) {
		return true;
	}
	return task.run.gate ? Boolean( task.run.gate.passed ) : false;
}

/**
 * Whether the approval part of the check passes: the gate is open, or it's closed only by
 * checklist rules (`checklist:<rule>` reasons, EO-WF-015).
 *
 * @param {Object} task Task with `run`.
 * @return {boolean} Approved (or nothing to approve).
 */
export function approvalPassed( task ) {
	if ( gatePassed( task ) ) {
		return true;
	}
	const reasons = Array.isArray( task?.run?.gate?.reasons )
		? task.run.gate.reasons
		: [];
	return (
		reasons.length > 0 &&
		! reasons.includes( 'approval_pending' ) &&
		reasons.every( ( reason ) =>
			String( reason ).startsWith( 'checklist:' )
		)
	);
}

/**
 * The state of this site's card (SCR-WF-10 status chip):
 * - `no-post`: nothing to publish yet;
 * - `published`: live (Live, teal);
 * - `scheduled`: Scheduled at `at`;
 * - `after-approval`: a publish time is set but the task isn't approved ("Scheduled · after
 *   approval", amber outline, R44);
 * - `ready`: approved, not scheduled yet ("Not scheduled"); without a run (Workflows off, or a
 *   type without steps) nothing waits for approval, so any unpublished task is ready
 *   (SCR-WF-10 "Module off");
 * - `not-scheduled`: no publish time and not approved.
 *
 * @param {Object} task Task.
 * @param {number} now  Milliseconds (tests).
 * @return {{state: string, at: (string|null)}} State and its time.
 */
export function cardState( task, now = Date.now() ) {
	if ( ! task?.post_id ) {
		return { state: 'no-post', at: null };
	}
	if ( task.status === 'published' || task.post_status === 'publish' ) {
		return { state: 'published', at: task.published_at || null };
	}
	if ( task.status === 'scheduled' || task.post_status === 'future' ) {
		return {
			state: 'scheduled',
			at: task.scheduled_at || task.planned_at || null,
		};
	}
	const planned = isFuture( task.planned_at, now ) ? task.planned_at : null;
	if ( task.status === 'approved' || ! task.run ) {
		return { state: 'ready', at: planned };
	}
	return planned
		? { state: 'after-approval', at: planned }
		: { state: 'not-scheduled', at: null };
}

/**
 * Why Schedule or Publish can't run for this viewer, or '' when it can.
 *
 * @param {Object} task Task.
 * @return {string} The reason (tooltip and `aria-describedby`, TC-WF-005b).
 */
export function lockReason( task ) {
	if ( ! task?.post_id ) {
		return __( 'Write something first', 'editorialorbit' );
	}
	if ( ! gatePassed( task ) ) {
		// Approved, but a blocking "before publish" checklist rule fails: name it.
		const rule = approvalPassed( task )
			? firstBlocking( taskResults( task ), 'before_publish' )
			: null;
		return rule
			? rule.label
			: __( 'Needs approval before publishing', 'editorialorbit' );
	}
	if ( ! task.can?.publish ) {
		return __( 'You don’t have permission to publish', 'editorialorbit' );
	}
	return '';
}

/**
 * Who approves, from the run's current approval step ("Approver", "Priya Raman").
 *
 * @param {Object} task Task.
 * @return {string} Names, or ''.
 */
function approverNames( task ) {
	const step = task?.run?.current_step;
	if ( ! step?.is_approval ) {
		return '';
	}
	return ( step.assignees || [] )
		.map( ( assignee ) => assignee?.name )
		.filter( Boolean )
		.join( ', ' );
}

/**
 * The Approval check rows (SCR-WF-03) for this task, problems first: approval, the
 * workflow's "before publish" checklist rules (EO-WF-015), then the permission to
 * publish. Without the checklist there are no rules (SCR-WF-03 States › Empty).
 *
 * @param {Object} task Task.
 * @return {{id: string, label: string, description?: string, status: string}[]} Checklist items.
 */
export function checkItems( task ) {
	const items = [];
	if ( task?.run ) {
		const names = approverNames( task );
		items.push(
			approvalPassed( task )
				? {
						id: 'approval',
						label: __( 'Approved', 'editorialorbit' ),
						status: 'done',
				  }
				: {
						id: 'approval',
						label: __(
							'Needs approval before publishing',
							'editorialorbit'
						),
						description: names
							? sprintf(
									/* translators: %s: who approves, e.g. "Approver" or a person's name. */
									__( 'Waiting for %s', 'editorialorbit' ),
									names
							  )
							: undefined,
						status: 'blocking',
				  }
		);
		items.push(
			...checklistItems( taskResults( task ), {
				when: 'before_publish',
				href: ( result ) => fixHref( result, task ),
			} )
		);
	}
	items.push(
		task?.can?.publish
			? {
					id: 'permission',
					label: __( 'You can publish', 'editorialorbit' ),
					status: 'done',
			  }
			: {
					id: 'permission',
					label: __(
						'You don’t have permission to publish',
						'editorialorbit'
					),
					description: __(
						'Someone with publishing rights schedules it.',
						'editorialorbit'
					),
					status: 'blocking',
			  }
	);
	return items.sort(
		( a, b ) => ( a.status === 'done' ) - ( b.status === 'done' )
	);
}

/**
 * The Approval check rows for a refused Schedule or Publish (`403 eorb_publish_gate`,
 * `403 eorb_no_publish_cap`, `409 eorb_transition_invalid` with `data.missing`).
 *
 * @param {Object} error The rejection (`{code, message, data}`).
 * @param {Object} task  Task.
 * @return {Object[]|null} Checklist items, or null when the error isn't a check refusal.
 */
export function refusalItems( error, task ) {
	const code = error?.code;
	const reasons = Array.isArray( error?.data?.reasons )
		? error.data.reasons
		: [];
	const missing = Array.isArray( error?.data?.missing )
		? error.data.missing
		: [];
	if (
		code !== 'eorb_publish_gate' &&
		code !== 'eorb_no_publish_cap' &&
		code !== 'eorb_checklist_blocking' &&
		! ( code === 'eorb_transition_invalid' && missing.length )
	) {
		return null;
	}
	if ( code === 'eorb_checklist_blocking' ) {
		// `409` from Approve: the failing "before approval" rules (EO-WF-015).
		return checklistItems( error?.data?.rules, {
			href: ( result ) => fixHref( result, task ),
		} );
	}
	const items = [];
	if ( reasons.includes( 'approval_pending' ) ) {
		const names = approverNames( task );
		items.push( {
			id: 'approval',
			label: __( 'Needs approval before publishing', 'editorialorbit' ),
			description: names
				? sprintf(
						/* translators: %s: who approves, e.g. "Approver" or a person's name. */
						__( 'Waiting for %s', 'editorialorbit' ),
						names
				  )
				: undefined,
			status: 'blocking',
		} );
	}
	if (
		code === 'eorb_no_publish_cap' ||
		reasons.includes( 'no_publish_cap' )
	) {
		items.push( {
			id: 'permission',
			label: __(
				'You don’t have permission to publish',
				'editorialorbit'
			),
			status: 'blocking',
		} );
	}
	// Checklist rules that keep the post from publishing (`checklist:<rule>`, TC-WF-015c).
	const labels = error?.data?.labels || {};
	const known = taskResults( task );
	reasons
		.filter( ( reason ) => String( reason ).startsWith( 'checklist:' ) )
		.forEach( ( reason ) => {
			const rule = String( reason ).slice( 'checklist:'.length );
			const result = known.find(
				( item ) => item.rule === rule && item.when === 'before_publish'
			);
			const href = result ? fixHref( result, task ) : '';
			items.push( {
				id: `checklist-${ rule }`,
				label: labels[ reason ] || result?.label || rule,
				description: result?.detail || undefined,
				status: 'blocking',
				...( href ? { href } : {} ),
			} );
		} );
	missing.forEach( ( item, index ) =>
		items.push( {
			id: `missing-${ item.key || index }`,
			label: item.label || item.key || '',
			status: 'missing',
		} )
	);
	if ( ! items.length ) {
		// A rule added through `eorb_gate_check`: the server's sentence names it.
		items.push( {
			id: 'other',
			label:
				error?.message ||
				__( 'Needs approval before publishing', 'editorialorbit' ),
			status: 'blocking',
		} );
	}
	if ( ! reasons.includes( 'approval_pending' ) && approvalPassed( task ) ) {
		items.push( {
			id: 'approved',
			label: __( 'Approved', 'editorialorbit' ),
			status: 'done',
		} );
	}
	return items;
}

/**
 * The header's publish action for this viewer (ux-guidelines §5.1), used when no step
 * action (Submit for review, Approve) takes the primary button:
 * - Approved, can publish: **Schedule** with a future publish time, otherwise **Publish**;
 * - Scheduled, can publish: no primary; "Publishes … · Change" and Unschedule in More;
 * - Published: no primary; a "View on site" link.
 *
 * @param {Object} task Task.
 * @param {number} now  Milliseconds (tests).
 * @return {{primary: (string|null), scheduledAt: (string|null), unschedule: boolean, view: boolean}} What to show.
 */
export function headerPublish( task, now = Date.now() ) {
	const none = {
		primary: null,
		scheduledAt: null,
		unschedule: false,
		view: false,
	};
	if ( ! task?.post_id ) {
		return none;
	}
	const { state, at } = cardState( task, now );
	if ( state === 'published' ) {
		return { ...none, view: true };
	}
	const canPublish = Boolean( task.can?.publish );
	if ( state === 'scheduled' ) {
		return { ...none, scheduledAt: at, unschedule: canPublish };
	}
	if ( state === 'ready' && canPublish && gatePassed( task ) ) {
		return { ...none, primary: at ? 'schedule' : 'publish' };
	}
	return none;
}

/**
 * The post's address from `GET /wp/v2/{rest_base}/{id}?context=edit`: the live link once
 * published, else the pretty permalink built from `permalink_template` and the slug.
 *
 * @param {Object|null} post Core REST post (`link`, `status`, `slug`, `generated_slug`, `permalink_template`).
 * @return {string} URL, or ''.
 */
export function postPermalink( post ) {
	if ( ! post || typeof post !== 'object' ) {
		return '';
	}
	if ( post.status === 'publish' && post.link ) {
		return String( post.link );
	}
	const template = String( post.permalink_template || '' );
	const slug = post.slug || post.generated_slug || '';
	if ( template && slug && /%(post|page)name%/.test( template ) ) {
		return template.replace( /%(post|page)name%/, slug );
	}
	return post.link ? String( post.link ) : '';
}

/**
 * A URL without its scheme, for the card's address line.
 *
 * @param {string} url URL.
 * @return {string} `site.com/path/`.
 */
export function bareUrl( url ) {
	const bare = String( url || '' ).replace( /^https?:\/\//, '' );
	// Show a slug in the reader's script, not as %d9%85…: WordPress stores non-Latin
	// slugs percent-encoded (R295). A malformed sequence stays as it is.
	try {
		return decodeURI( bare );
	} catch {
		return bare;
	}
}

/**
 * This site's name for its card: the site title when it has one (`Lumen Daily`), else its
 * host (R953).
 *
 * @param {Object} boot Boot data (`siteName`, `restRoot`, `adminUrl`).
 * @return {string} Name, or ''.
 */
export function siteLabel( boot ) {
	const name = String( boot?.siteName || '' ).trim();
	return name || siteHost( boot );
}

/**
 * This site's name for its card: the host of the REST root (`lumen.com`).
 *
 * @param {Object} boot Boot data (`restRoot`, `adminUrl`).
 * @return {string} Host, or ''.
 */
export function siteHost( boot ) {
	for ( const url of [ boot?.adminUrl, boot?.restRoot ] ) {
		try {
			if ( url ) {
				return new URL( url ).host;
			}
		} catch {
			// Try the next one.
		}
	}
	return '';
}
