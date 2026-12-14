/**
 * The icon and tint of each KPI tile (R869): the tile leads the label and the number
 * takes the tint's ink, so a row of KPIs reads in colour. Keys without an entry get a
 * stable tint and the chart icon.
 */
import { IconChartBar, tileTint } from '@editorialorbit/ui';
import * as ui from '@editorialorbit/ui';

const MAP = {
	pageviews: [ 'IconDocument', 'sky' ],
	users: [ 'IconUsers', 'pink' ],
	attention_seconds: [ 'IconClock', 'peach' ],
	avg_engagement_seconds: [ 'IconClock', 'peach' ],
	engagement_rate: [ 'IconChartLine', 'mint' ],
	key_events: [ 'IconRocket', 'lilac' ],
	clicks: [ 'IconSearch', 'lime' ],
	impressions: [ 'IconChartLine', 'sky' ],
	ctr: [ 'IconSuccess', 'teal' ],
	position: [ 'IconChartBar', 'yellow' ],
	pageviews_per_user: [ 'IconDocument', 'teal' ],
	new_user_share: [ 'IconAssign', 'pink' ],
	engaged_sessions: [ 'IconChartLine', 'mint' ],
	visits: [ 'IconAI', 'yellow' ],
	engaged: [ 'IconChartLine', 'mint' ],
	share_of_all: [ 'IconChartBar', 'lilac' ],
	tasks_completed: [ 'IconSuccess', 'mint' ],
	avg_task_duration_days: [ 'IconClock', 'sky' ],
	avg_task_delay_days: [ 'IconWarning', 'peach' ],
	avg_steps_per_task: [ 'IconSteps', 'lilac' ],
	on_time_rate: [ 'IconCheck', 'teal' ],
	median_brief_to_publish_days: [ 'IconRocket', 'pink' ],
	goals: [ 'IconRocket', 'lime' ],
};

/**
 * @param {string} key Metric key.
 * @return {{icon: Function, tint: string}} The KPI's tile.
 */
export function kpiTile( key ) {
	const [ name, tint ] = MAP[ key ] || [];
	return {
		icon: ( name && ui[ name ] ) || IconChartBar,
		tint: tint || tileTint( key ),
	};
}
