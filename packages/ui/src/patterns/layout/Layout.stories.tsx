import type { Meta, StoryObj } from '@storybook/react';
import { Input } from '../../primitives/Input';
import { Toggle } from '../../primitives/Toggle';
import { Fold } from '../../components/Fold';
import { Page, PageSection, SettingsRow } from './Layout';

const meta = {
	title: 'Patterns/Layout',
	component: Page,
	parameters: {
		orbitLayout: 'fullscreen',
		docs: {
			description: {
				component:
					'Spec: wiki pages `docs/02-design/design-system/patterns/page-layout.md` and `patterns/settings-page.md`.',
			},
		},
	},
} satisfies Meta< typeof Page >;

export default meta;
type Story = StoryObj< typeof meta >;

export const SettingsPage: Story = {
	args: { width: 'form' },
	render: ( args ) => (
		<Page { ...args }>
			<PageSection title="Notifications" surface>
				<SettingsRow
					label="Email sender name"
					help="Shown as the sender of every EditorialOrbit email."
				>
					<Input defaultValue="Lumen editorial" />
				</SettingsRow>
				<SettingsRow
					label="Daily digest"
					help="One email each morning with what's due today."
				>
					<Toggle label="Daily digest" defaultChecked />
				</SettingsRow>
			</PageSection>
			<Fold title="Advanced" summary="Security key, scheduled tasks">
				Rarely changed settings.
			</Fold>
		</Page>
	),
};

export const FullWidth: Story = {
	render: () => (
		<Page>
			<PageSection
				title="Recently viewed"
				description="The last tasks and campaigns you opened."
			>
				<div className="eo-text-md">Content on the canvas.</div>
			</PageSection>
		</Page>
	),
};
