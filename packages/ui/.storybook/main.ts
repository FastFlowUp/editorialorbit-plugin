/**
 * Storybook for Orbit UI (architecture design-system.md §3, R62d): Storybook 8 with
 * the react-webpack5 framework, compiling stories with the same `@wordpress/scripts`
 * Babel rule as the library build. Hosted privately (R62a): never published.
 */
import type { StorybookConfig } from '@storybook/react-webpack5';
import type { RuleSetRule } from 'webpack';
// @wordpress/scripts ships CommonJS without types.
// eslint-disable-next-line import/no-extraneous-dependencies
import wpScriptsConfig from '@wordpress/scripts/config/webpack.config';

/** The wp-scripts JS/TS rule (babel-loader with @wordpress/babel-preset-default). */
function wpScriptsScriptRule(): RuleSetRule {
	const config = Array.isArray( wpScriptsConfig )
		? wpScriptsConfig[ 0 ]
		: wpScriptsConfig;
	const rule = ( config.module?.rules ?? [] ).find(
		( candidate: unknown ): candidate is RuleSetRule =>
			!! candidate &&
			typeof candidate === 'object' &&
			String( ( candidate as RuleSetRule ).test ).includes( 'sx?' )
	);
	if ( ! rule ) {
		throw new Error(
			'Orbit UI Storybook: the @wordpress/scripts script rule was not found.'
		);
	}
	return rule;
}

const config: StorybookConfig = {
	stories: [ '../src/**/*.stories.@(ts|tsx)' ],
	addons: [
		{
			name: '@storybook/addon-essentials',
			// Controls, docs, viewport, actions, backgrounds, toolbars, measure, outline.
			options: { backgrounds: false },
		},
		'@storybook/addon-a11y',
		'storybook-addon-pseudo-states',
	],
	framework: { name: '@storybook/react-webpack5', options: {} },
	typescript: {
		reactDocgen: 'react-docgen-typescript',
		reactDocgenTypescriptOptions: {
			shouldExtractLiteralValuesFromEnum: true,
			// Document Orbit UI's own props, not every inherited DOM attribute.
			propFilter: ( prop ) =>
				! prop.parent || ! /node_modules/.test( prop.parent.fileName ),
		},
	},
	docs: { defaultName: 'Docs' },
	core: { disableTelemetry: true, disableWhatsNewNotifications: true },
	webpackFinal: async ( webpackConfig ) => {
		webpackConfig.module = webpackConfig.module ?? {};
		webpackConfig.module.rules = [
			...( webpackConfig.module.rules ?? [] ),
			wpScriptsScriptRule(),
		];
		// Lazy entries (views/Chart) import the core as `@editorialorbit/ui`: resolve it to
		// the source, so stories share one copy (and one OrbitContext) with the core.
		webpackConfig.resolve = webpackConfig.resolve ?? {};
		webpackConfig.resolve.alias = {
			...( webpackConfig.resolve.alias as Record< string, string > ),
			'@editorialorbit/ui$': new URL( '../src/index.ts', import.meta.url )
				.pathname,
			// The `table` chunk (R81).
			'@editorialorbit/ui/table$': new URL(
				'../src/views/DataTable/index.ts',
				import.meta.url
			).pathname,
			// The `dnd` chunk, which the `calendar` and `board` chunks import.
			'@editorialorbit/ui/dnd$': new URL(
				'../src/views/dnd/index.ts',
				import.meta.url
			).pathname,
		};
		// The static build is reviewed, not served to users: no size hints.
		webpackConfig.performance = { hints: false };
		return webpackConfig;
	},
};

export default config;
