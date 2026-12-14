import type { Meta, StoryObj } from '@storybook/react';
import { Avatar, AvatarGroup as Group } from './Avatar';
import { Skeleton } from '../Skeleton';
import { OrbitProvider } from '../../provider/OrbitProvider';
import { wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/Avatar',
	component: Avatar,
	parameters: wikiPage( 'avatar' ),
	args: { name: 'Maya Chen', id: 1 },
} satisfies Meta< typeof Avatar >;

export default meta;
type Story = StoryObj< typeof meta >;

const row = {
	display: 'flex',
	flexWrap: 'wrap',
	gap: 'var(--eo-space-3)',
	alignItems: 'center',
} as const;

// A local photo, so the story makes no external request.
const PHOTO =
	'data:image/svg+xml;utf8,' +
	encodeURIComponent(
		'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32" fill="#BA9FF9"/><circle cx="16" cy="13" r="6" fill="#592FBC"/><rect x="6" y="22" width="20" height="12" rx="6" fill="#592FBC"/></svg>'
	);

// States (avatar.md "States"; Hover, Focus, Active and Disabled don't apply).
export const Default: Story = {};
/** While the user list loads: a Skeleton circle of the same size. */
export const Loading: Story = {
	render: () => (
		<Skeleton variant="circle" width={ 24 } label="Loading people" />
	),
};
/** The photo failed to load: the initials show, no broken image. */
export const Error: Story = {
	render: ( args ) => (
		<OrbitProvider avatarPhotos>
			<Avatar { ...args } src="data:image/png;base64,broken" />
		</OrbitProvider>
	),
};
/** Unassigned: a dashed ring without initials. */
export const Empty: Story = { args: { name: '' } };

// Sizes (avatar.md lists them as variants)
export const Xs: Story = { args: { size: 'xs' } };
export const Sm: Story = { args: { size: 'sm' } };
export const Md: Story = { args: { size: 'md' } };
export const Lg: Story = { args: { size: 'lg' } };

// Kinds
export const Person: Story = {
	render: () => (
		<div style={ row }>
			{ [
				'Maya Chen',
				'Priya Raman',
				'Daniel Okafor',
				'Lena Park',
				'Sam Ito',
				'Ana Souza',
				'Tom Weber',
			].map( ( name, index ) => (
				<Avatar key={ name } name={ name } id={ index } />
			) ) }
		</div>
	),
};
export const Team: Story = {
	args: { name: 'Lumen editors', id: 12, kind: 'team' },
};
export const Photo: Story = {
	render: ( args ) => (
		<OrbitProvider avatarPhotos>
			<Avatar { ...args } size="lg" src={ PHOTO } />
		</OrbitProvider>
	),
};
export const AvatarGroup: Story = {
	render: () => (
		<Group max={ 3 } label="Following">
			<Avatar name="Maya Chen" id={ 1 } />
			<Avatar name="Priya Raman" id={ 42 } />
			<Avatar name="Daniel Okafor" id={ 3 } />
			<Avatar name="Lena Park" id={ 4 } />
			<Avatar name="Sam Ito" id={ 5 } />
		</Group>
	),
};
