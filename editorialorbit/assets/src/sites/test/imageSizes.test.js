/**
 * The Images card's size options on a site's settings (SCR-HUB-03, EO-IMG-016).
 */
import { imageSizeOptions } from '../model';

describe( 'imageSizeOptions', () => {
	it( 'offers the site’s own sizes, then enabled cropping sizes with their size', () => {
		const options = imageSizeOptions( [
			{
				slug: 'social',
				name: 'Social',
				width: 1200,
				height: 630,
				crop: true,
				enabled: true,
			},
			{
				slug: 'hero',
				name: 'Hero',
				width: 1920,
				height: 800,
				crop: true,
				enabled: true,
			},
			{
				slug: 'square',
				name: 'Square',
				width: 1080,
				height: 1080,
				crop: true,
				enabled: false,
			},
			{
				slug: 'wide',
				name: 'Wide',
				width: 2000,
				height: 0,
				crop: false,
				enabled: true,
			},
		] );
		expect( options ).toEqual( [
			{ value: '', label: 'Use the site’s own sizes' },
			{ value: 'social', label: 'Social · 1200 × 630' },
			{ value: 'hero', label: 'Hero · 1920 × 800' },
		] );
	} );

	it( 'copes with no answer', () => {
		expect( imageSizeOptions( null ) ).toHaveLength( 1 );
	} );
} );
