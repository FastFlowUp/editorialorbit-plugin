import { dateTimeFormat } from './intl';

describe( 'dateTimeFormat', () => {
	it( 'keeps one formatter per locale and options', () => {
		const options = { timeZone: 'Europe/London', hour: '2-digit' } as const;
		const first = dateTimeFormat( 'en-GB', options );
		expect( dateTimeFormat( 'en-GB', { ...options } ) ).toBe( first );
		expect( dateTimeFormat( 'en-US', options ) ).not.toBe( first );
		expect( dateTimeFormat( 'en-GB', { timeZone: 'UTC' } ) ).not.toBe(
			first
		);
	} );

	it( 'formats like a new formatter', () => {
		const date = new Date( Date.UTC( 2026, 11, 5, 13, 7 ) );
		const options = {
			timeZone: 'Asia/Dhaka',
			hour: '2-digit',
			minute: '2-digit',
			hourCycle: 'h23',
		} as const;
		expect( dateTimeFormat( 'en-GB', options ).format( date ) ).toBe(
			new Intl.DateTimeFormat( 'en-GB', options ).format( date )
		);
	} );

	it( 'throws for an unknown time zone and keeps nothing', () => {
		expect( () =>
			dateTimeFormat( 'en-GB', { timeZone: 'Not/AZone' } )
		).toThrow( RangeError );
		expect( () =>
			dateTimeFormat( 'en-GB', { timeZone: 'Not/AZone' } )
		).toThrow( RangeError );
	} );
} );
