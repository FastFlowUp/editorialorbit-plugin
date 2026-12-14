/**
 * Layout helpers Page, PageSection and SettingsRow (patterns/page-layout.md,
 * patterns/settings-page.md).
 */
import { screen } from '@testing-library/react';
import { Input } from '../../primitives/Input';
import { Page, PageSection, SettingsRow } from './Layout';
import { renderOrbit } from '../../../tests/utils/render';

describe( 'Layout helpers', () => {
	it( 'labels a section by its title and wires a settings row to its control', () => {
		const { container } = renderOrbit(
			<Page width="form">
				<PageSection title="Notifications" surface>
					<SettingsRow
						label="Email sender name"
						help="Shown as the sender of every email."
					>
						<Input />
					</SettingsRow>
				</PageSection>
			</Page>
		);
		expect( container.querySelector( '.eo-page--form' ) ).not.toBeNull();
		expect(
			screen.getByRole( 'region', { name: 'Notifications' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { level: 2, name: 'Notifications' } )
		).toBeInTheDocument();
		const input = screen.getByRole( 'textbox', {
			name: 'Email sender name',
		} );
		expect( input ).toHaveAccessibleDescription(
			'Shown as the sender of every email.'
		);
		expect(
			container.querySelector(
				'.eo-settings-row.eo-form-field--settings-row'
			)
		).not.toBeNull();
	} );
} );
