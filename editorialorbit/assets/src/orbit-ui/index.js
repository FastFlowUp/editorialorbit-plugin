/**
 * Orbit UI, compiled once for every EditorialOrbit screen (architecture §2.2).
 *
 * Builds to build/orbit-ui.js, build/orbit-ui.css and build/orbit-ui.asset.php, registered
 * by Core/Admin/AssetLoader as the `editorialorbit-ui` script and style. Every other
 * entry, imports `@editorialorbit/ui` as an external that resolves to
 * `window.editorialOrbit.ui`, so a page never loads two copies (EO-DS-014).
 */
import * as ui from '@editorialorbit/ui';
import * as wp from '@editorialorbit/ui/wp';
import { orbitMessages } from '../common/orbit-messages';

// Translated built-in strings for every mount() (EO-DS-013).
wp.registerMessages( orbitMessages() );

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.ui = { ...ui, wp };
