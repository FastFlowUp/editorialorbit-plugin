/**
 * The Library screen entry (SCR-LIB-01…05). Mounts into the node Core/Admin/ScreenRegistry
 * prints.
 */
import { mount } from '@editorialorbit/ui/wp';
import { readBoot, shortcutsOn } from '../common/boot';
import { LibraryApp } from './LibraryApp';
import './library.scss';

const boot = readBoot();

mount( '#eo-app', <LibraryApp boot={ boot } />, {
	shortcutsEnabled: shortcutsOn( boot ),
} );
