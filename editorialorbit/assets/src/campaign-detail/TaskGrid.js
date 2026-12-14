/**
 * The campaign page's Tasks tab as a grid of cards (UI round 6; SCR-PLAN-08 "Tasks").
 *
 * Each card leads with the task's featured image, taken from the Content tab's data
 * (`include[]=content`, one request per campaign and roll-up), or a pastel tile with the
 * reference when it has none. Under it: the title (the card's one link), the sub-campaign
 * it comes from, then status, due date and the assignee. Grid or List is the same
 * `&layout=` switch as the Content tab.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Avatar,
	IconCalendar,
	IconDocument,
	IconTile,
	StatusPill,
	tileTint,
} from '@editorialorbit/ui';
import { taskStatusSlug } from '../common/components/TaskCard';
import { shortDate } from '../common/dates';

/** Built-in statuses StatusPill names itself. */
const BUILT_IN = [
	'draft',
	'in-review',
	'needs-changes',
	'approved',
	'scheduled',
	'published',
];

/**
 * Featured images by task ID, from the campaign's content (`{[taskId]: url}`). Failing
 * quietly: a card without an image shows its tile.
 *
 * @param {Function} api     REST client.
 * @param {number}   id      Campaign.
 * @param {boolean}  subs    Include sub-campaigns.
 * @param {number}   version Reload counter.
 * @param {boolean}  active  Whether the grid shows (no request otherwise).
 * @return {Object} Images by task ID.
 */
export function useTaskImages( api, id, subs, version, active ) {
	const [ images, setImages ] = useState( {} );
	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		let live = true;
		api( `/campaigns/${ id }`, {
			query: {
				include: [ 'content' ],
				include_sub_campaigns: subs ? '1' : '0',
			},
		} )
			.then( ( data ) => {
				if ( ! live ) {
					return;
				}
				const map = {};
				( data?.content?.articles || [] ).forEach( ( article ) => {
					if ( article.thumb ) {
						map[ article.task_id ] = article.thumb;
					}
				} );
				setImages( map );
			} )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ api, id, subs, version, active ] );
	return images;
}

/**
 * @param {Object} props
 * @param {Array}  props.tasks      Task rows.
 * @param {Object} props.images     Featured images by task ID.
 * @param {number} props.campaignId This campaign.
 * @param {Object} props.subTitles  Campaign titles by ID.
 * @param {Object} props.dates      Date adapter.
 * @param {string} props.label      The list's name.
 */
export function TaskGrid( {
	tasks,
	images,
	campaignId,
	subTitles,
	dates,
	label,
} ) {
	return (
		<ul className="eo-campaign-grid" aria-label={ label }>
			{ tasks.map( ( task ) => {
				const slug = taskStatusSlug( task );
				const image = images[ task.id ];
				const from =
					task.campaign_id && task.campaign_id !== campaignId
						? subTitles[ task.campaign_id ]
						: '';
				const due = shortDate( dates, task.due_at );
				const tint = tileTint( slug || task.id );
				return (
					<li
						key={ task.id }
						className={ `eo-campaign-card eo-campaign-card--${ tint }` }
					>
						<span
							className="eo-campaign-card__thumb"
							aria-hidden="true"
						>
							{ image ? (
								<img src={ image } alt="" loading="lazy" />
							) : (
								<span className="eo-campaign-card__placeholder">
									<IconTile
										icon={ IconDocument }
										tint={ tint }
										size="lg"
									/>
								</span>
							) }
							<span className="eo-campaign-card__ref">
								{ task.ref }
							</span>
						</span>
						<span className="eo-campaign-card__body">
							<a
								className="eo-campaign-card__title"
								href={ task.page_url }
							>
								{ task.title ||
									__( 'Untitled', 'editorialorbit' ) }
							</a>
							{ from && (
								<span className="eo-campaign-card__from">
									{ sprintf(
										/* translators: %s: sub-campaign title. */
										__( 'in %s', 'editorialorbit' ),
										from
									) }
								</span>
							) }
							<span className="eo-campaign-card__meta">
								<StatusPill
									status={ slug }
									label={
										BUILT_IN.includes( slug )
											? undefined
											: task.status_label
									}
									size="sm"
								/>
								{ due && (
									<span
										className={
											task.is_overdue
												? 'eo-campaign-card__due eo-campaign-card__due--late'
												: 'eo-campaign-card__due'
										}
									>
										<IconCalendar size={ 13 } aria-hidden />
										{ due }
										{ task.is_overdue && (
											<span className="screen-reader-text">
												{ __(
													'(overdue)',
													'editorialorbit'
												) }
											</span>
										) }
									</span>
								) }
								<span className="eo-campaign-card__who">
									{ task.assignee ? (
										<Avatar
											name={ task.assignee.name }
											id={ task.assignee.id }
											size="sm"
											tooltip
										/>
									) : (
										<span className="screen-reader-text">
											{ __(
												'Unassigned',
												'editorialorbit'
											) }
										</span>
									) }
								</span>
							</span>
						</span>
					</li>
				);
			} ) }
		</ul>
	);
}

export default TaskGrid;
