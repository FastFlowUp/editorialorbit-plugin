/**
 * Settings › Import (SCR-IMP-01, SCR-IMP-02; M2-T17): registers the section in the
 * Settings shell. Loaded only on the Settings screen, after `editorialorbit-settings`; the
 * section itself is its own chunk, fetched when someone opens it.
 */
import { registerImport } from './tab';
import './import.scss';

registerImport();
