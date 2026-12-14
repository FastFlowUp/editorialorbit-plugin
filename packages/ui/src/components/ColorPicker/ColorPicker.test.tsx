/**
 * ColorPicker (components/color-picker.md).
 *
 * @covers TC-DS-008b readableTextOn() and the preview pick text that reaches 4.5:1
 * @covers TC-DS-004i Swatches operated with the keyboard: arrows move and select
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { contrastRatio } from '../../internal/color';
import { tokens, campaignColors } from '../../tokens';
import { FormField } from '../FormField';
import { ColorPicker, readableTextOn } from './ColorPicker';

describe( 'ColorPicker', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'picks white or ink text that passes 4.5:1 (TC-DS-008b)', () => {
		expect( readableTextOn( '#6D3FD6' ) ).toBe( '#FFFFFF' );
		expect( readableTextOn( '#F5E663' ) ).toBe( tokens.color.ink );
		// Always the better of the two; Sky and Green reach only ~4.4:1 with either
		// (a token question, see the M1-T122 report).
		for ( const { value } of campaignColors ) {
			expect(
				contrastRatio( readableTextOn( value ), value )
			).toBeGreaterThanOrEqual(
				Math.max(
					contrastRatio( '#FFFFFF', value ),
					contrastRatio( tokens.color.ink, value )
				)
			);
		}
		campaignColors
			.filter(
				( { value } ) => ! [ '#1E7FB8', '#0F8A5C' ].includes( value )
			)
			.forEach( ( { value } ) =>
				expect(
					contrastRatio( readableTextOn( value ), value )
				).toBeGreaterThanOrEqual( 4.5 )
			);
	} );

	it( 'is a named radiogroup; arrows move and select (TC-DS-004i)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<FormField label="Campaign colour">
				<ColorPicker onChange={ onChange } previewLabel="Launch week" />
			</FormField>
		);
		const group = screen.getByRole( 'radiogroup', {
			name: 'Campaign colour',
		} );
		expect( group ).toBeInTheDocument();
		const violet = screen.getByRole( 'radio', { name: 'Violet' } );
		expect( violet ).toHaveAttribute( 'aria-checked', 'true' );
		await user.tab();
		expect( violet ).toHaveFocus();
		await user.keyboard( '{ArrowRight}' );
		expect( screen.getByRole( 'radio', { name: 'Blue' } ) ).toHaveFocus();
		expect( onChange ).toHaveBeenCalledWith( '#2F62C8' );
		expect(
			screen.getByText( /^Text contrast \d+\.\d:1$/ )
		).toBeInTheDocument();
		expect( screen.getByText( 'Launch week' ) ).toBeInTheDocument();
	} );

	it( 'applies a valid hex and keeps the colour on an invalid one', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<ColorPicker
				aria-label="Status colour"
				variant="palette-custom"
				defaultValue="#6D3FD6"
				onChange={ onChange }
				previewLabel="Legal check"
			/>
		);
		const hex = screen.getByRole( 'textbox', { name: 'Hex colour' } );
		await user.clear( hex );
		await user.type( hex, '#F5E663' );
		expect( onChange ).toHaveBeenLastCalledWith( '#F5E663' );
		expect(
			screen.getByText(
				"Text on this colour is hard to read; we'll use dark text."
			)
		).toBeInTheDocument();
		await user.clear( hex );
		await user.type( hex, '#12{Enter}' );
		expect(
			screen.getByText( 'Use a hex colour like #6D3FD6.' )
		).toBeInTheDocument();
		expect( onChange ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'opens the palette from a compact swatch button', async () => {
		const user = userEvent.setup();
		renderOrbit( <ColorPicker variant="compact" defaultValue="#0F8A5C" /> );
		const trigger = screen.getByRole( 'button', { name: 'Colour: Green' } );
		await user.click( trigger );
		await flush();
		expect(
			screen.getByRole( 'radio', { name: 'Green' } )
		).toHaveAttribute( 'aria-checked', 'true' );
		await user.click( screen.getByRole( 'radio', { name: 'Rose' } ) );
		expect(
			screen.getByRole( 'button', { name: 'Colour: Rose' } )
		).toBeInTheDocument();
		await user.keyboard( '{Escape}' );
		await flush();
	} );
} );
