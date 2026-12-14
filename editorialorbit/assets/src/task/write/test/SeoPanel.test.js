/*
 * The SEO panel beside the draft (M1-T88, EO-WF-029) with stand-ins for Orbit UI.
 *
 * @covers TC-WF-029 (unit part) Search title and Search description show "n / max" counters
 *         and a warning past the limit (a 61-character title); every field goes to the Write
 *         tab as the whole `seo` object (or `excerpt`) to save with the text.
 * @covers TC-WF-029e (unit part) after the server removed parameters, the Original page field
 *         shows the address it kept and names the removed parameters.
 */
jest.mock(
	'@editorialorbit/ui',
	() => {
		const control =
			( Tag ) =>
			( { value, onChange, readOnly, maxLength, ...rest } ) => (
				<Tag
					aria-label={ rest[ 'aria-label' ] }
					value={ value }
					readOnly={ readOnly }
					maxLength={ maxLength }
					onChange={ ( event ) => onChange( event.target.value ) }
				/>
			);
		return {
			Fold: ( { title, children } ) => (
				<section aria-label={ title }>{ children }</section>
			),
			FormField: ( { label, help, error, counter, children } ) => (
				<div>
					{ counter && (
						<span data-testid={ `counter-${ label }` }>
							{ counter.value } / { counter.max }
						</span>
					) }
					{ require( '@wordpress/element' ).cloneElement( children, {
						'aria-label': label,
					} ) }
					{ help && <span>{ help }</span> }
					{ error && <span role="alert">{ error }</span> }
				</div>
			),
			Input: control( 'input' ),
			Textarea: control( 'textarea' ),
		};
	},
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { fireEvent, render, screen } from '@testing-library/react';
import SeoPanel, { validCanonical } from '../SeoPanel';
import { withoutParams } from '../seo-model';

const fieldsFor = ( seo = {}, extra = {} ) => ( {
	seo,
	excerpt: '',
	removed: [],
	...extra,
} );

const type = ( label, value ) =>
	fireEvent.change( screen.getByLabelText( label ), {
		target: { value },
	} );

describe( 'SeoPanel', () => {
	it( 'counts characters and warns past the limits', () => {
		render(
			<SeoPanel
				fields={ fieldsFor( { title: 'Short' } ) }
				onFieldsChange={ () => {} }
				editable
			/>
		);
		expect( screen.getByTestId( 'counter-Search title' ).textContent ).toBe(
			'5 / 60'
		);
		expect(
			screen.queryByText(
				'Search engines usually cut this after 60 characters.'
			)
		).toBeNull();

		type( 'Search title', 'x'.repeat( 61 ) );
		expect( screen.getByTestId( 'counter-Search title' ).textContent ).toBe(
			'61 / 60'
		);
		expect(
			screen.getByText(
				'Search engines usually cut this after 60 characters.'
			)
		).toBeTruthy();

		type( 'Search description', 'y'.repeat( 156 ) );
		expect(
			screen.getByTestId( 'counter-Search description' ).textContent
		).toBe( '156 / 155' );
		expect(
			screen.getByText(
				'Search engines usually cut this after 155 characters.'
			)
		).toBeTruthy();
	} );

	it( 'sends the whole seo object, keeping the Open Graph image', () => {
		const onFieldsChange = jest.fn();
		render(
			<SeoPanel
				fields={ fieldsFor( {
					title: 'Kept',
					og: { image_id: 12 },
				} ) }
				onFieldsChange={ onFieldsChange }
				editable
			/>
		);
		type( 'Focus keyphrase', 'customer onboarding' );
		type( 'Web address', 'how-lumen-cut' );
		type( 'Title when shared', 'Shared title' );
		expect( onFieldsChange ).toHaveBeenLastCalledWith( {
			seo: {
				title: 'Kept',
				description: '',
				focus_keyword: 'customer onboarding',
				slug: 'how-lumen-cut',
				canonical: '',
				og: { image_id: 12, title: 'Shared title', description: '' },
			},
		} );

		type( 'Excerpt', 'A short summary' );
		expect( onFieldsChange ).toHaveBeenLastCalledWith( {
			excerpt: 'A short summary',
		} );
	} );

	it( 'holds back a canonical that isn’t a full address', () => {
		const onFieldsChange = jest.fn();
		render(
			<SeoPanel
				fields={ fieldsFor( { canonical: 'https://lumen.com/a' } ) }
				onFieldsChange={ onFieldsChange }
				editable
			/>
		);
		type( 'Original page', 'lumen.com/b' );
		expect( screen.getByRole( 'alert' ).textContent ).toBe(
			'Use a full web address (https://…).'
		);
		expect( onFieldsChange.mock.lastCall[ 0 ].seo.canonical ).toBe(
			'https://lumen.com/a'
		);

		type( 'Original page', 'https://lumen.com/b' );
		expect( screen.queryByRole( 'alert' ) ).toBeNull();
		expect( onFieldsChange.mock.lastCall[ 0 ].seo.canonical ).toBe(
			'https://lumen.com/b'
		);
	} );

	it( 'shows the address the server kept and names the removed parameters', () => {
		const { rerender } = render(
			<SeoPanel
				fields={ fieldsFor( {
					canonical: 'https://lumen.com/p?utm_campaign=x&ref=y',
				} ) }
				onFieldsChange={ () => {} }
				editable
			/>
		);
		rerender(
			<SeoPanel
				fields={ fieldsFor(
					{ canonical: 'https://lumen.com/p?utm_campaign=x' },
					{ removed: [ 'ref' ] }
				) }
				onFieldsChange={ () => {} }
				editable
			/>
		);
		expect( screen.getByLabelText( 'Original page' ).value ).toBe(
			'https://lumen.com/p?utm_campaign=x'
		);
		expect(
			screen.getByText( 'Removed tracking parameters: ref' )
		).toBeTruthy();
	} );

	it( 'is read-only without edit rights', () => {
		render(
			<SeoPanel
				fields={ fieldsFor() }
				onFieldsChange={ () => {} }
				editable={ false }
			/>
		);
		expect( screen.getByLabelText( 'Search title' ).readOnly ).toBe( true );
	} );
} );

describe( 'canonical helpers', () => {
	it( 'accepts empty or http(s) addresses only', () => {
		expect( validCanonical( '' ) ).toBe( true );
		expect( validCanonical( 'https://lumen.com/p' ) ).toBe( true );
		expect( validCanonical( 'ftp://lumen.com/p' ) ).toBe( false );
		expect( validCanonical( 'lumen.com' ) ).toBe( false );
	} );

	it( 'drops the removed parameters', () => {
		expect(
			withoutParams( 'https://lumen.com/p?utm_campaign=x&ref=y', [
				'ref',
			] )
		).toBe( 'https://lumen.com/p?utm_campaign=x' );
		expect( withoutParams( 'not a url', [ 'ref' ] ) ).toBe( 'not a url' );
	} );
} );
