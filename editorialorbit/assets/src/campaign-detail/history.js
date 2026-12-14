/**
 * Words for a campaign's History (M1-T105, EO-PLAN-028; SCR-PLAN-08 "History (from More)").
 *
 * `GET /activity?object_type=campaign&object_id={id}` returns every entry that carries the
 * campaign: its own changes (`campaign.*`), its comments and its files. The server's labels
 * ("Updated the campaign") say what kind of thing happened; describeCampaignEntry() says
 * what changed, for HistoryView's `describe` prop:
 *
 * - `campaign.updated` with `after.sub_campaign_added` (R191): "Added a sub-campaign" · title.
 * - `campaign.updated` with `after.task_added` / `before.task_removed`: "Added a task" /
 *   "Removed a task" · `TSK-n · title` (from `meta.task`).
 * - other `campaign.updated` entries: the changed fields ("Renamed to …", "Dates …",
 *   "Owner changed", "Members changed", …).
 * - `campaign.moved`: "Now inside {parent}" or "Now at the top level", and how many
 *   sub-campaigns moved with it.
 * - `campaign.attachment_removed`: the file name (kept in `before.title`).
 * - `campaign.health_changed` (M1-T104): "Set the health to At risk" (by hand, with the
 *   note) or "Health is now At risk" (worked out, with the reason); "Health worked out from
 *   the tasks again" when a manual setting ends.
 * - `campaign.brief_updated` (M1-T107): "Added the campaign brief" or "Edited the campaign
 *   brief", with how it was made, the file and the version (campaign-brief/model.js).
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { dateRange, healthLabel } from '../common/campaigns';
import { describeBriefEntry } from '../campaign-brief/model';

/**
 * Text of a `{id, ref, title}` item from an entry's meta.
 *
 * @param {Object} item Item.
 * @return {string} `TSK-4 · Title`, or ''.
 */
function itemText( item ) {
	if ( ! item || typeof item !== 'object' ) {
		return '';
	}
	return [ item.ref, item.title ].filter( Boolean ).join( ' · ' );
}

/**
 * Plain sentences for the fields a `campaign.updated` entry changed.
 *
 * @param {Object} before Values before.
 * @param {Object} after  Values after.
 * @return {string[]} Sentences.
 */
export function changedFields( before, after ) {
	const out = [];
	const keys = Object.keys( after || {} );
	const has = ( key ) => keys.includes( key );

	if ( has( 'title' ) && after.title ) {
		out.push(
			sprintf(
				/* translators: %s: new campaign title. */
				__( 'Renamed to “%s”', 'editorialorbit' ),
				after.title
			)
		);
	}
	if ( has( 'start_date' ) || has( 'end_date' ) ) {
		const start = has( 'start_date' )
			? after.start_date
			: before?.start_date;
		const end = has( 'end_date' ) ? after.end_date : before?.end_date;
		out.push(
			start || end
				? sprintf(
						/* translators: %s: a date range such as "9 – 15 Nov". */
						__( 'Dates %s', 'editorialorbit' ),
						dateRange( start || null, end || null )
				  )
				: __( 'Dates removed', 'editorialorbit' )
		);
	}
	const plain = {
		description: __( 'Description changed', 'editorialorbit' ),
		color: __( 'Colour changed', 'editorialorbit' ),
		owner_id: __( 'Owner changed', 'editorialorbit' ),
		members: __( 'Members changed', 'editorialorbit' ),
		labels: __( 'Labels changed', 'editorialorbit' ),
		fields: __( 'Fields changed', 'editorialorbit' ),
		inherit_from_parent: __(
			'Changed what it takes from its parent',
			'editorialorbit'
		),
	};
	Object.entries( plain ).forEach( ( [ key, text ] ) => {
		if ( has( key ) ) {
			out.push( text );
		}
	} );
	if ( has( 'status' ) && after.status === 'active' ) {
		out.push( __( 'Marked active', 'editorialorbit' ) );
	}
	return out;
}

/**
 * The label and detail line of a campaign History entry, or null to use the defaults.
 *
 * @param {Object}   entry     Activity entry.
 * @param {Function} [titleOf] `( campaignId ) => title|undefined`, for moves.
 * @return {{label?: string, detail?: string}|null} Words.
 */
export function describeCampaignEntry( entry, titleOf = () => undefined ) {
	const before = entry?.before || {};
	const after = entry?.after || {};
	const meta = entry?.meta || {};

	switch ( entry?.action ) {
		case 'campaign.updated': {
			if ( after.sub_campaign_added ) {
				return {
					label: __( 'Added a sub-campaign', 'editorialorbit' ),
					detail:
						meta.sub_campaign?.title ||
						titleOf( after.sub_campaign_added ) ||
						'',
				};
			}
			if ( after.task_added ) {
				return {
					label: __( 'Added a task', 'editorialorbit' ),
					detail: itemText( meta.task ),
				};
			}
			if ( before.task_removed ) {
				return {
					label: __( 'Removed a task', 'editorialorbit' ),
					detail: itemText( meta.task ),
				};
			}
			const fields = changedFields( before, after );
			return fields.length ? { detail: fields.join( ' · ' ) } : null;
		}
		case 'campaign.moved': {
			const parentId = after.parent_id || null;
			const parent = parentId
				? titleOf( parentId ) || `CPN-${ parentId }`
				: '';
			let detail = parentId
				? /* translators: %s: the new parent campaign. */
				  sprintf( __( 'Now inside %s', 'editorialorbit' ), parent )
				: __( 'Now at the top level', 'editorialorbit' );
			const moved = Number( meta.moved_descendants ) || 0;
			if ( moved > 0 ) {
				detail += ` · ${ sprintf(
					/* translators: %d: number of sub-campaigns. */
					_n(
						'with %d sub-campaign',
						'with %d sub-campaigns',
						moved,
						'editorialorbit'
					),
					moved
				) }`;
			}
			return { detail };
		}
		case 'campaign.health_changed': {
			const health = healthLabel( after.health );
			if ( after.manual ) {
				return {
					label: sprintf(
						/* translators: %s: "On track", "At risk" or "Off track". */
						__( 'Set the health to %s', 'editorialorbit' ),
						health
					),
					detail: meta.note || '',
				};
			}
			const reason = meta.reason_text
				? meta.reason_text.charAt( 0 ).toUpperCase() +
				  meta.reason_text.slice( 1 )
				: '';
			if ( before.manual && before.health === after.health ) {
				return {
					label: __(
						'Health worked out from the tasks again',
						'editorialorbit'
					),
					detail: reason,
				};
			}
			return {
				label: sprintf(
					/* translators: %s: "On track", "At risk" or "Off track". */
					__( 'Health is now %s', 'editorialorbit' ),
					health
				),
				detail: [
					before.health
						? sprintf(
								/* translators: %s: the health before. */
								__( 'Was %s', 'editorialorbit' ),
								healthLabel( before.health )
						  )
						: '',
					reason,
				]
					.filter( Boolean )
					.join( ' · ' ),
			};
		}
		case 'campaign.brief_updated':
			return describeBriefEntry( entry );
		case 'campaign.attachment_removed':
			return before.title ? { detail: before.title } : null;
		default:
			return null;
	}
}
