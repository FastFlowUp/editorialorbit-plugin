/**
 * Jest for the plugin: wp-scripts' unit config, plus Babel for the ES-module-only packages
 * that `yoastseo` needs (parse5 8 and its `entities`), so the SEO analysis worker's code
 * runs in Jest (EO-WF-033, M3-T37), whether npm hoists them or nests them under `yoastseo`.
 * Everything else in node_modules stays untransformed.
 * `@wordpress/api-fetch` comes from WordPress at run time (not installed), so Jest maps it to
 * a stub; tests still replace it with their own `jest.mock()`.
 *
 * @author Rhythm Shahriar · me@rhy.io · rhy.io
 */
const base = require( '@wordpress/scripts/config/jest-unit.config.js' );

module.exports = {
	...base,
	transformIgnorePatterns: [
		'/node_modules/(?!(yoastseo/node_modules/)?(parse5|entities)/)',
	],
	moduleNameMapper: {
		...( base.moduleNameMapper || {} ),
		'^@wordpress/api-fetch$': '<rootDir>/tests/js/mocks/api-fetch.js',
	},
};
