/**
 * Saved and shared views (M1-T52, SCR-PLAN-09). Loaded on the Plan page by
 * PlanPro/Admin/SavedViewsScreen.php; fills the free Plan page's Views menu slot, whether
 * the Plan bundle has run yet or not (plan/saved-views/slot.js).
 */
import { SavedViewsMenu } from './SavedViewsMenu';
import './saved-views.scss';

const root = ( window.editorialOrbit = window.editorialOrbit || {} );

if ( typeof root.plan?.registerViewsMenu === 'function' ) {
	root.plan.registerViewsMenu( SavedViewsMenu );
} else {
	root.plan = { ...( root.plan || {} ), viewsMenu: SavedViewsMenu };
}
