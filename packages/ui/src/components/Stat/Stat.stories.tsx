import type { Meta, StoryObj } from '@storybook/react';
import { Delta as DeltaChip, Stat, StatGroup } from './Stat';
import { forceActive, forceFocus, wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/Stat',
	component: Stat,
	parameters: wikiPage( 'stat' ),
	args: {
		label: 'Page views',
		value: 48210,
		delta: 0.12,
		comparison: 'vs previous 28 days',
	},
	decorators: [
		( Story, context ) => (
			<div
				style={ {
					maxWidth: context.parameters.wide
						? 'none'
						: 'calc(var(--eo-space-16) * 4)',
				} }
			>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof Stat >;

export default meta;
type Story = StoryObj< typeof meta >;

const row = {
	display: 'flex',
	flexWrap: 'wrap',
	gap: 'var(--eo-space-2)',
	alignItems: 'center',
} as const;

// States (stat.md "States"; Focus and Active apply to linked tiles).
export const Default: Story = {};
export const Focus: Story = {
	args: { href: '#page-views' },
	parameters: forceFocus( '.eo-stat__link' ),
};
export const Active: Story = {
	args: { href: '#page-views' },
	parameters: forceActive( '.eo-stat' ),
};
export const Loading: Story = { args: { loading: true } };
export const Error: Story = {
	args: { value: '—', delta: undefined, comparison: "Couldn't load" },
};
export const Empty: Story = {
	args: { value: '—', delta: undefined, comparison: 'No data yet' },
};

// Variants
/** "Score 74 · Good" in a card header (class `eo-stat--inline`, see stat.md open question). */
export const Inline: Story = {
	args: {
		label: 'Score',
		value: 74,
		delta: undefined,
		comparison: 'Good',
		className: 'eo-stat--inline',
	},
};
export const Delta: Story = {
	render: () => (
		<div style={ row }>
			<DeltaChip value={ 0.12 } comparison="vs previous 28 days" />
			<DeltaChip value={ -0.04 } comparison="vs previous 28 days" />
			<DeltaChip value={ 0 } />
			<DeltaChip value={ 1204 } mode="value" />
		</div>
	),
};
export const LowerIsBetter: Story = {
	args: {
		label: 'Average position',
		value: 8.4,
		delta: -0.15,
		lowerIsBetter: true,
	},
};
export const WithSparkline: Story = {
	args: { sparkline: [ 32, 36, 30, 41, 44, 39, 48, 52, 50, 58 ] },
};
export const Group: Story = {
	parameters: { wide: true },
	render: () => (
		<StatGroup>
			<Stat
				label="Page views"
				value={ 48210 }
				delta={ 0.12 }
				comparison="vs previous 28 days"
			/>
			<Stat
				label="Visitors"
				value={ 21904 }
				delta={ -0.04 }
				comparison="vs previous 28 days"
			/>
			<Stat
				label="Time on page"
				value="2m 14s"
				delta={ 0 }
				comparison="vs previous 28 days"
			/>
			<Stat label="Goals" value={ 0 } loading />
		</StatGroup>
	),
};
