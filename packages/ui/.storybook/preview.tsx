/**
 * Storybook preview: Orbit UI CSS in cascade order (layers first, then tokens, reset,
 * base, utilities; each component adds its own CSS in `eo.components`), the unlayered
 * shield, and the Inter and JetBrains Mono fonts (tokens.md §3.1).
 */
import type { Preview } from '@storybook/react';
import '../src/styles/layers.css';
import '../dist/tokens.css';
import '../src/styles/reset.css';
import '../src/styles/base.css';
import '../src/styles/utilities.css';
import '../src/styles/shield.css';
import '@fontsource/inter/latin-400.css';
import '@fontsource/inter/latin-500.css';
import '@fontsource/inter/latin-600.css';
import '@fontsource/inter/latin-700.css';
import '@fontsource/jetbrains-mono/latin-400.css';
import './preview.css';
import { AXE_RULES, AXE_TAGS } from '../tests/a11y/axe-options';
import { withOrbitRoot } from './orbit-decorator';

const preview: Preview = {
	decorators: [ withOrbitRoot ],
	globalTypes: {
		dir: {
			description: 'Writing direction of the root (RTL check, EO-DS-003)',
			toolbar: {
				title: 'Direction',
				icon: 'transfer',
				items: [
					{ value: 'ltr', title: 'Left to right' },
					{ value: 'rtl', title: 'Right to left' },
				],
				dynamicTitle: true,
			},
		},
	},
	initialGlobals: { dir: 'ltr' },
	parameters: {
		layout: 'fullscreen',
		controls: { expanded: true, sort: 'requiredFirst' },
		actions: { argTypesRegex: '^on[A-Z].*' },
		// The same axe tags and rules as `npm run test:a11y` (CI ui-a11y).
		a11y: {
			options: {
				runOnly: { type: 'tag', values: AXE_TAGS },
				rules: AXE_RULES,
			},
		},
		options: {
			storySort: { order: [ 'Components' ] },
		},
	},
	tags: [ 'autodocs' ],
};

export default preview;
