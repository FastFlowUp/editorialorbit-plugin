/**
 * The cells of a campaign row in the Plan List with "Show campaign hierarchy" on
 * (SCR-PLAN-03, EO-PLAN-026): Title is the colour square, the campaign (a link to its page)
 * and the number of tasks in it and below it; Status says "Campaign"; Step shows the owner;
 * Due shows the end date. The "No campaign" row has only its name and count.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Avatar, IconCampaign } from '@editorialorbit/ui';
import { shortDate } from '../common/dates';

/**
 * "24 tasks", for the count's accessible name.
 *
 * @param {number} count Tasks.
 * @return {string} Text.
 */
export function taskCountText( count ) {
	return sprintf(
		/* translators: %d: number of tasks. */
		_n( '%d task', '%d tasks', count, 'editorialorbit' ),
		count
	);
}

/**
 * @param {Object} props
 * @param {string} props.columnId List column.
 * @param {Object} props.row      Grouping row (`hierarchy`, `children`).
 * @param {Object} props.dates    Orbit UI date adapter.
 */
export function HierarchyCell( { columnId, row, dates } ) {
	const { campaign, count, label } = row.hierarchy || {};

	if ( columnId === 'title' ) {
		return (
			<span className="eo-hierarchy-row">
				{ campaign ? (
					<>
						<span
							className="eo-hierarchy-row__swatch"
							style={ {
								background:
									campaign.color ||
									'var(--eo-color-border-strong)',
							} }
							aria-hidden="true"
						/>
						<a
							className="eo-list-view__title eo-hierarchy-row__title"
							href={ campaign.page_url }
						>
							{ label }
						</a>
					</>
				) : (
					<span className="eo-hierarchy-row__title eo-list-view__muted">
						{ label }
					</span>
				) }
				<span className="eo-hierarchy-row__count">
					<span aria-hidden="true">{ count }</span>
					<span className="screen-reader-text">
						{ taskCountText( count ) }
					</span>
				</span>
			</span>
		);
	}

	if ( ! campaign ) {
		return '';
	}

	switch ( columnId ) {
		case 'status':
			return (
				<span className="eo-hierarchy-row__kind">
					<IconCampaign size={ 13 } strokeWidth={ 2 } aria-hidden />
					{ __( 'Campaign', 'editorialorbit' ) }
				</span>
			);
		case 'step':
		case 'assignee':
			return campaign.owner ? (
				<span className="eo-list-view__person">
					<Avatar
						name={ campaign.owner.name || '' }
						id={ campaign.owner.id }
						size="sm"
						decorative
					/>
					<span>{ campaign.owner.name }</span>
				</span>
			) : (
				''
			);
		case 'due':
			return shortDate( dates, campaign.end_date ) || '';
		case 'planned':
			return shortDate( dates, campaign.start_date ) || '';
		case 'ref':
			return (
				<span className="eo-hierarchy-row__ref">{ campaign.ref }</span>
			);
		default:
			return '';
	}
}
