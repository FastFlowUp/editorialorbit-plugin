/**
 * Campaign hierarchy rows in the Plan List (M1-T103, EO-PLAN-026, SCR-PLAN-03). Loaded
 * on the Plan page by PlanPro/Admin/CampaignScreens.php; fills the free List's "Show campaign
 * hierarchy" slot (plan/views/list/hierarchy-slot.js), whether the Plan bundle has run yet
 * or not. The hierarchy drawer on the campaign page (HierarchyDrawer.js) is imported by the
 * `campaign-detail` bundle.
 */
import { __ } from '@wordpress/i18n';
import { HierarchyCell } from './HierarchyCell';
import { hierarchyRows, loadCampaignTree } from './tree';
import './campaign-hierarchy.scss';

const def = {
	load: loadCampaignTree,
	rows: ( tasks, campaigns, options = {} ) =>
		hierarchyRows( tasks, campaigns, {
			...options,
			noCampaign: __( 'No campaign', 'editorialorbit' ),
		} ),
	Cell: HierarchyCell,
};

const root = ( window.editorialOrbit = window.editorialOrbit || {} );

if ( typeof root.plan?.registerListHierarchy === 'function' ) {
	root.plan.registerListHierarchy( def );
} else {
	root.plan = { ...( root.plan || {} ), listHierarchy: def };
}
