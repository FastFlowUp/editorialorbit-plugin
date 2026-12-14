/**
 * The OrbitRoot decorator (architecture §3): every story renders inside an `.eo-root`
 * with English messages, strict development warnings, and an `announce` that logs to
 * the Actions panel. The canvas uses the page background `--eo-color-page`.
 */
import { action } from '@storybook/addon-actions';
import type { Decorator } from '@storybook/react';
import { OrbitRoot } from '../src/provider/OrbitRoot';

const announce = action( 'announce' );

export const withOrbitRoot: Decorator = ( Story, context ) => {
	const dir = context.globals.dir === 'rtl' ? 'rtl' : 'ltr';
	const layout = context.parameters.orbitLayout ?? 'padded';
	return (
		<OrbitRoot
			announce={ announce }
			strict
			dir={ dir }
			className="eo-story"
			style={ {
				background: 'var(--eo-color-page)',
				minHeight: '100vh',
				padding: layout === 'fullscreen' ? 0 : 'var(--eo-space-6)',
				boxSizing: 'border-box',
			} }
		>
			<Story />
		</OrbitRoot>
	);
};
