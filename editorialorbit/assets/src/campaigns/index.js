/**
 * The Campaigns list (SCR-PLAN-07). Mounts into the node the free plugin prints on
 * `admin.php?page=eorb-campaigns`; loaded by PlanPro/Admin/CampaignScreens.php.
 */
import { mount } from '@editorialorbit/ui/wp';
import { readBoot, shortcutsOn } from '../common/boot';
import { createApi } from '../common/api';
import { CampaignsApp } from './CampaignsApp';
import '../common/campaigns.scss';

const boot = readBoot();

mount( '#eo-app', <CampaignsApp boot={ boot } api={ createApi( boot ) } />, {
	shortcutsEnabled: shortcutsOn( boot ),
} );
