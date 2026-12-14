/**
 * Settings › Activity log (SCR-CORE-03, M1-T46): registers the section in the free
 * Settings shell. Loaded only on the Settings screen, after `editorialorbit-settings`; the
 * section's code is its own chunk, fetched when someone opens it. The intro names the kept
 * period from `window.eorbActivityLog.retentionDays` (R137).
 */
import { registerActivityLog } from './tab';
import './activity-log.scss';

registerActivityLog( window.eorbActivityLog?.retentionDays );
