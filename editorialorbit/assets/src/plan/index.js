/**
 * The Plan page entry (M1-T66): `admin.php?page=eorb-plan&view=calendar|board|list|timeline`.
 * Mounts into the node Core/Admin/ScreenRegistry prints. Views load on demand
 * (views/registry.js); `window.editorialOrbit.plan.registerView()` lets a bundle add Timeline, and
 * `registerViewsMenu()` lets a bundle fill the Views menu with saved views (saved-views/slot.js),
 * and `registerListHierarchy()` lets a bundle add campaign hierarchy rows to the List
 * (views/list/hierarchy-slot.js).
 */
import { mount } from '@editorialorbit/ui/wp';
import { readBoot, shortcutsOn } from '../common/boot';
import { PlanApp } from './PlanApp';
import { exposeRegistry } from './views/registry';
import { exposeViewsMenuSlot } from './saved-views/slot';
import { exposeListHierarchySlot } from './views/list/hierarchy-slot';

exposeRegistry();
exposeViewsMenuSlot();
exposeListHierarchySlot();

const boot = readBoot();

mount( '#eo-app', <PlanApp boot={ boot } />, {
	shortcutsEnabled: shortcutsOn( boot ),
} );
