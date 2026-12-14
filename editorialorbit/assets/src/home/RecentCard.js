/**
 * Recently viewed (EO-PLAN-039): the last tasks and campaigns this person opened, newest
 * first, with reference ID, title and when. `GET /home` already leaves out archived items
 * and items the person can no longer see. Each starts with a pastel tile for what it is
 * (round 6): a task by its post type (posts sky, pages peach, other types teal), campaigns
 * pink, saved reports lime.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Card,
	IconCampaign,
	IconChartBar,
	IconDocument,
	IconFile,
	IconTile,
} from '@editorialorbit/ui';
import { useHomeDates } from './parts';
import { shortAgo } from './utils';

const KINDS = {
	task: {
		icon: IconFile,
		tint: 'lilac',
		label: () => __( 'Task', 'editorialorbit' ),
	},
	campaign: {
		icon: IconCampaign,
		tint: 'pink',
		label: () => __( 'Campaign', 'editorialorbit' ),
	},
	report: {
		icon: IconChartBar,
		tint: 'lime',
		label: () => __( 'Saved report', 'editorialorbit' ),
	},
};

/** A task's tile by its post type. */
const POST_TYPES = {
	post: { icon: IconDocument, tint: 'sky' },
	page: { icon: IconFile, tint: 'peach' },
};

/**
 * The tile and words for an item.
 *
 * @param {Object} item Recent item.
 * @return {{icon: Function, tint: string, label: Function}} Kind.
 */
export function recentKind( item ) {
	const kind = KINDS[ item.type ] || KINDS.task;
	if ( item.type !== 'campaign' && item.type !== 'report' ) {
		const byType = item.post_type
			? POST_TYPES[ item.post_type ] || { icon: IconFile, tint: 'teal' }
			: null;
		return byType ? { ...kind, ...byType } : kind;
	}
	return kind;
}

/**
 * The page an item opens.
 *
 * @param {string} adminUrl wp-admin URL.
 * @param {Object} item     Recent item.
 * @return {string} URL.
 */
export function recentUrl( adminUrl, item ) {
	if ( item.url ) {
		return item.url;
	}
	const base = String( adminUrl || '' ).replace( /\/?$/, '/' );
	if ( item.type === 'campaign' ) {
		return `${ base }admin.php?page=eorb-campaigns&campaign=${ item.id }`;
	}
	return `${ base }admin.php?page=eorb-task&id=${ item.id }`;
}

/**
 * @param {Object}   props
 * @param {Object[]} props.items    `recent` from `GET /home`.
 * @param {string}   props.adminUrl wp-admin URL.
 * @param {boolean}  props.loading  Still loading.
 */
export function RecentCard( { items, adminUrl, loading } ) {
	const dates = useHomeDates();
	const now = Date.now();

	return (
		<Card
			className="eo-home__recent"
			title={ __( 'Recently viewed', 'editorialorbit' ) }
			headingLevel={ 2 }
			busy={ loading }
		>
			{ ! loading && ! items.length && (
				<p className="eo-home__recent-empty">
					{ __(
						'Tasks and campaigns you open show here.',
						'editorialorbit'
					) }
				</p>
			) }
			{ items.length > 0 && (
				<ul className="eo-home__recent-list">
					{ items.map( ( item ) => {
						const kind = recentKind( item );
						const title = item.display_title || item.title;
						return (
							<li
								key={ `${ item.type }-${ item.id }` }
								className="eo-home__recent-item"
							>
								<IconTile
									icon={ kind.icon }
									tint={ kind.tint }
									size="md"
									className="eo-home__recent-icon"
								/>
								<span className="eo-home__recent-text">
									<a
										className="eo-home__recent-link"
										href={ recentUrl( adminUrl, item ) }
									>
										{ title }
									</a>
									<small className="eo-home__recent-kind">
										{ item.ref
											? sprintf(
													/* translators: 1: item kind ("Task"), 2: reference ID ("TSK-42"). */
													__(
														'%1$s · %2$s',
														'editorialorbit'
													),
													kind.label(),
													item.ref
											  )
											: kind.label() }
										{ item.post_type_label && (
											<span className="eo-home__recent-type">
												{ item.post_type_label }
											</span>
										) }
									</small>
								</span>
								<span className="eo-home__recent-time">
									{ shortAgo(
										item.viewed_at,
										now,
										dates.weekday,
										dates.shortDate
									) }
								</span>
							</li>
						);
					} ) }
				</ul>
			) }
		</Card>
	);
}
