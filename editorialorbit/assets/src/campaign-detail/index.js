/**
 * The campaign page (SCR-PLAN-08): `admin.php?page=eorb-campaigns&campaign={id}`. Mounts
 * into the node the free plugin prints; loaded by PlanPro/Admin/CampaignScreens.php.
 */
import { mount } from '@editorialorbit/ui/wp';
import { readBoot, shortcutsOn } from '../common/boot';
import { createApi } from '../common/api';
import { CampaignPage } from './CampaignPage';
import '../common/campaigns.scss';

const boot = readBoot();

mount( '#eo-app', <CampaignPage boot={ boot } api={ createApi( boot ) } />, {
	shortcutsEnabled: shortcutsOn( boot ),
} );
