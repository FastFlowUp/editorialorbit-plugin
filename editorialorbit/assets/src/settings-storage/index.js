/**
 * Settings › Publishing › Storage & CDN (SCR-SET-05; EO-SET-009, EO-STO-001…009): loaded only
 * on the Settings screen, after `editorialorbit-settings`. Registers the `storage` section;
 * its code is a lazy chunk fetched when someone opens it.
 */
import { registerStorage } from './tab';
import './storage.scss';

registerStorage();
