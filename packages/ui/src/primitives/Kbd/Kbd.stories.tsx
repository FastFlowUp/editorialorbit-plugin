import type { Meta, StoryObj } from '@storybook/react';
import { Kbd, Shortcut } from './Kbd';
import { OrbitProvider } from '../../provider/OrbitProvider';
import { wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/Kbd',
	component: Kbd,
	parameters: wikiPage( 'kbd' ),
	args: { children: 'N' },
} satisfies Meta< typeof Kbd >;

export default meta;
type Story = StoryObj< typeof meta >;

const row = {
	display: 'flex',
	flexWrap: 'wrap',
	gap: 'var(--eo-space-4)',
	alignItems: 'center',
} as const;

// States (kbd.md "States"; only Disabled applies besides Default).
export const Default: Story = {};
/** Shortcuts turned off in the profile: the single-key cap is not rendered at all. */
export const Disabled: Story = {
	render: ( args ) => (
		<OrbitProvider shortcutsEnabled={ false }>
			<span>
				New task <Kbd { ...args } />
			</span>
		</OrbitProvider>
	),
};

// Variants
export const Subtle: Story = { args: { variant: 'subtle' } };
export const OnDark: Story = {
	render: () => (
		<span
			style={ {
				display: 'inline-flex',
				gap: 'var(--eo-space-2)',
				alignItems: 'center',
				padding: 'var(--eo-space-2) var(--eo-space-3)',
				borderRadius: 'var(--eo-radius-xs)',
				background: 'var(--eo-color-ink)',
				color: 'var(--eo-color-on-accent)',
			} }
		>
			Preview{ ' ' }
			<Shortcut keys={ [ 'Mod', 'Shift', 'P' ] } variant="onDark" />
		</span>
	),
};

// Combinations (Shortcut)
export const Combination: Story = {
	render: () => (
		<div style={ row }>
			<Shortcut keys={ [ 'Mod', 'K' ] } />
			<Shortcut keys={ [ 'Alt', 'Shift', 'N' ] } />
			<Shortcut keys={ [ 'Esc' ] } />
			<Shortcut keys={ [ 'ArrowLeft' ] } />
		</div>
	),
};
export const InText: Story = {
	render: () => (
		<span>
			Press <Kbd>?</Kbd> for shortcuts
		</span>
	),
};
