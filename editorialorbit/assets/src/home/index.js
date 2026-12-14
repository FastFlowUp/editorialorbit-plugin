/**
 * The Home screen entry (SCR-CORE-05, M1-T77). Mounts into the node
 * Core/Admin/ScreenRegistry prints.
 */
import { mount } from '@editorialorbit/ui/wp';
import { readBoot, shortcutsOn } from '../common/boot';
import { createApi } from '../common/api';
import { HomeApp } from './HomeApp';
import './home.scss';

const boot = readBoot();

mount( '#eo-app', <HomeApp boot={ boot } api={ createApi( boot ) } />, {
	shortcutsEnabled: shortcutsOn( boot ),
} );
