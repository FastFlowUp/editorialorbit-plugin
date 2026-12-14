/**
 * The EditorialOrbit dashboard widget (SCR-ANA-02, EO-ANA-009): last 7 days' page views and
 * search clicks with change, top 5 posts, tasks due this week and the on-time rate. Team
 * figures only when Google isn't set up.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { mount } from '@editorialorbit/ui/wp';
import {
	Banner,
	EmptyState,
	SkeletonText,
	Stat,
	StatGroup,
} from '@editorialorbit/ui';
import { readBoot } from '../common/boot';
import { createApi, errorMessage } from '../common/api';
import './dashboard-widget.scss';

const percent = ( rate ) =>
	rate === null || rate === undefined
		? '—'
		: new Intl.NumberFormat( undefined, {
				style: 'percent',
				maximumFractionDigits: 0,
		  } ).format( rate );

/**
 * @param {Object}   props
 * @param {Function} props.api REST client.
 */
function Widget( { api } ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		api( '/dashboard/summary' )
			.then( setData )
			.catch( ( failed ) => setError( errorMessage( failed ) ) );
	}, [ api ] );

	if ( error ) {
		return <Banner kind="error">{ error }</Banner>;
	}
	if ( ! data ) {
		return (
			<SkeletonText
				lines={ 4 }
				label={ __( 'Loading', 'editorialorbit' ) }
			/>
		);
	}

	const analytics = data.analytics;
	const stale =
		analytics &&
		analytics.last_status &&
		analytics.last_status !== 'success';
	return (
		<div className="eo-dashboard-widget">
			<StatGroup>
				{ analytics && (
					<Stat
						label={ __(
							'Page views, last 7 days',
							'editorialorbit'
						) }
						value={ analytics.pageviews_7d }
						delta={
							analytics.pageviews_change?.pct === null ||
							analytics.pageviews_change?.pct === undefined
								? undefined
								: analytics.pageviews_change.pct / 100
						}
						comparison={ __(
							'vs previous 7 days',
							'editorialorbit'
						) }
						href={ data.reports_url }
					/>
				) }
				{ analytics && (
					<Stat
						label={ __(
							'Search clicks, last 7 days',
							'editorialorbit'
						) }
						value={ analytics.clicks_7d }
						delta={
							analytics.clicks_change?.pct === null ||
							analytics.clicks_change?.pct === undefined
								? undefined
								: analytics.clicks_change.pct / 100
						}
						comparison={ __(
							'vs previous 7 days',
							'editorialorbit'
						) }
					/>
				) }
				<Stat
					label={ __( 'Tasks due this week', 'editorialorbit' ) }
					value={ data.tasks_due_this_week }
					href={ data.plan_url }
				/>
				<Stat
					label={ __( 'On time, last 28 days', 'editorialorbit' ) }
					value={ percent( data.on_time_rate ) }
				/>
			</StatGroup>
			{ analytics && analytics.top_posts.length > 0 && (
				<ol className="eo-dashboard-widget__top">
					{ analytics.top_posts.map( ( post ) => (
						<li key={ post.post_id }>
							<a href={ post.url }>{ post.title }</a>
							<span>
								{ new Intl.NumberFormat().format(
									post.pageviews
								) }
							</span>
						</li>
					) ) }
				</ol>
			) }
			{ analytics &&
				! analytics.top_posts.length &&
				! analytics.pageviews_7d && (
					<EmptyState
						size="inline"
						message={ __( 'No data yet.', 'editorialorbit' ) }
					/>
				) }
			{ stale && (
				<p className="eo-dashboard-widget__stale">
					{ sprintf(
						/* translators: %s: date and time. */
						__( 'Data last updated %s.', 'editorialorbit' ),
						analytics.last_synced_at
							? new Date(
									analytics.last_synced_at
							  ).toLocaleString()
							: __( 'never', 'editorialorbit' )
					) }{ ' ' }
					<a href={ analytics.settings_url }>
						{ __( 'Open Analytics connection', 'editorialorbit' ) }
					</a>
				</p>
			) }
		</div>
	);
}

const boot = readBoot( '#eo-dashboard-widget' );
mount( '#eo-dashboard-widget', <Widget api={ createApi( boot ) } /> );
