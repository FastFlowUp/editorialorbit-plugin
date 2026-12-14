import type { Meta, StoryObj } from '@storybook/react';
import { IconTile, TILE_TINTS } from './IconTile';
import {
	IconCalendar,
	IconCampaign,
	IconChartBar,
	IconCloud,
	IconComments,
	IconFile,
	IconLibrary,
	IconSteps,
} from '../../icons';
import { wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/IconTile',
	component: IconTile,
	parameters: wikiPage( 'icon-tile' ),
	args: { icon: IconCalendar, tint: 'sky', size: 'md' },
} satisfies Meta< typeof IconTile >;

export default meta;
type Story = StoryObj< typeof meta >;

const row = {
	display: 'flex',
	flexWrap: 'wrap',
	gap: 'var(--eo-space-3)',
	alignItems: 'center',
} as const;

const ICONS = [
	IconCalendar,
	IconCloud,
	IconSteps,
	IconComments,
	IconFile,
	IconChartBar,
	IconLibrary,
	IconCampaign,
];

// States (icon-tile.md "States": only Default applies, it is not interactive).
export const Default: Story = {};

// Sizes.
export const SizeSm: Story = { args: { size: 'sm' } };
export const SizeMd: Story = { args: { size: 'md' } };
export const SizeLg: Story = { args: { size: 'lg' } };

/** The eight tints in their fixed order, each with a deeper icon of its hue. */
export const Tints: Story = {
	render: ( args ) => (
		<div style={ row }>
			{ TILE_TINTS.map( ( tint, index ) => (
				<IconTile
					key={ tint }
					{ ...args }
					tint={ tint }
					icon={ ICONS[ index ] }
					size="lg"
				/>
			) ) }
		</div>
	),
};

/** With a name: the tile is an image when nothing beside it says what it is. */
export const Labelled: Story = {
	args: { label: 'Calendar', size: 'lg' },
};
