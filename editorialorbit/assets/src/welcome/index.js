/**
 * The welcome screen entry: the onboarding wizard (SCR-CORE-01, M1-T55). Mounts into the
 * node Core/Admin/ScreenRegistry prints.
 */
import { mount } from '@editorialorbit/ui/wp';
import { readBoot, shortcutsOn } from '../common/boot';
import { createApi } from '../common/api';
import { WelcomeApp } from './WelcomeApp';
import './welcome.scss';

const boot = readBoot();

mount( '#eo-app', <WelcomeApp boot={ boot } api={ createApi( boot ) } />, {
	shortcutsEnabled: shortcutsOn( boot ),
} );
