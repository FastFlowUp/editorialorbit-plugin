/**
 * The `@editorialorbit/ui/wp` entry: the only place Orbit UI touches WordPress (EO-DS-013).
 *
 * It imports the core by its package name, so in the plugin it shares the one
 * `editorialorbit-ui` copy instead of bundling a second provider.
 */
export { mount } from './mount';
export type { MountOptions, MountedRoot } from './mount';
export { registerMessages, wpMessages } from './wpMessages';
export { wpDateAdapter } from './wpDateAdapter';
