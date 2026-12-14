/**
 * Plan › Timeline (M1-T51, SCR-PLAN-04, EO-PLAN-014). Loaded on the Plan page by
 * PlanPro/Timeline/TimelineScreen.php for people with `eorb_view_timeline`, before the free
 * Plan bundle, and registers the `timeline` view (plan/views/registry.js):
 *
 *   window.editorialOrbit.plan.registerView( 'timeline', { component } );
 *
 * When the Plan bundle hasn't run yet the view waits on `window.editorialOrbit.plan.views`.
 */
import PlanTimeline from './PlanTimeline';
import './plan-timeline.scss';

const def = { component: PlanTimeline };

const root = ( window.editorialOrbit = window.editorialOrbit || {} );

if ( typeof root.plan?.registerView === 'function' ) {
	root.plan.registerView( 'timeline', def );
} else {
	root.plan = {
		...( root.plan || {} ),
		views: { ...( root.plan?.views || {} ), timeline: def },
	};
}
