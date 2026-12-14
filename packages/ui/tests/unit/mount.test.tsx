/**
 * mount() from @editorialorbit/ui/wp (architecture §7).
 *
 * @covers TC-DS-013 (unit part of TC-DS-013d and TC-DS-013e) mount() gives the provider the
 *        registered translated messages, wp.a11y.speak as announce, and a dateAdapter in the
 *        site's time zone and date format.
 */
import { act, screen } from '@testing-library/react';
import { setSettings } from '@wordpress/date';
import { speak } from '@wordpress/a11y';
import { useAnnounce, useDateAdapter, useMessages } from '../../src';
import { mount, registerMessages } from '../../src/wp';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

function Probe() {
	const messages = useMessages();
	const announce = useAnnounce();
	const dates = useDateAdapter();
	return (
		<div>
			<span>{ messages.close }</span>
			<span>{ messages.cancel }</span>
			<span data-testid="date">
				{ dates.format( '2026-11-20T15:00:00Z' ) }
			</span>
			<span data-testid="zone">{ dates.timeZone }</span>
			<button onClick={ () => announce( 'Task moved', 'assertive' ) }>
				Go
			</button>
		</div>
	);
}

describe( 'mount()', () => {
	beforeEach( () => {
		document.body.innerHTML =
			'<div class="wrap"><div id="eo-app"></div></div>';
		setSettings( {
			l10n: {
				locale: 'en_US',
				months: [
					'January',
					'February',
					'March',
					'April',
					'May',
					'June',
					'July',
					'August',
					'September',
					'October',
					'November',
					'December',
				],
				monthsShort: [
					'Jan',
					'Feb',
					'Mar',
					'Apr',
					'May',
					'Jun',
					'Jul',
					'Aug',
					'Sep',
					'Oct',
					'Nov',
					'Dec',
				],
				weekdays: [
					'Sunday',
					'Monday',
					'Tuesday',
					'Wednesday',
					'Thursday',
					'Friday',
					'Saturday',
				],
				weekdaysShort: [
					'Sun',
					'Mon',
					'Tue',
					'Wed',
					'Thu',
					'Fri',
					'Sat',
				],
				meridiem: { am: 'am', pm: 'pm', AM: 'AM', PM: 'PM' },
				relative: {
					future: '%s from now',
					past: '%s ago',
					s: 'a second',
					ss: '%d seconds',
					m: 'a minute',
					mm: '%d minutes',
					h: 'an hour',
					hh: '%d hours',
					d: 'a day',
					dd: '%d days',
					M: 'a month',
					MM: '%d months',
					y: 'a year',
					yy: '%d years',
				},
				startOfWeek: 0,
			},
			formats: {
				time: 'g:i a',
				date: 'F j, Y',
				datetime: 'F j, Y g:i a',
				datetimeAbbreviated: 'M j, Y g:i a',
			},
			timezone: {
				offset: -5,
				offsetFormatted: '-5',
				string: '',
				abbr: 'EST',
			},
		} as any );
	} );

	it( 'renders into the node with translated messages, speak() and the site date format', () => {
		registerMessages( { close: 'Schließen' } );
		let root: ReturnType< typeof mount >;
		act( () => {
			root = mount( '#eo-app', <Probe />, { strict: false } );
		} );
		const node = document.getElementById( 'eo-app' )!;
		expect( node ).toHaveClass( 'eo-root' );
		expect( screen.getByText( 'Schließen' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Cancel' ) ).toBeInTheDocument();
		// 15:00 UTC is 10:00 in the site's UTC-5 zone; the site format is "F j, Y".
		expect( screen.getByTestId( 'date' ) ).toHaveTextContent(
			'November 20, 2026'
		);
		expect( screen.getByTestId( 'zone' ) ).toHaveTextContent( '-05:00' );
		act( () => {
			screen.getByText( 'Go' ).click();
		} );
		expect( speak ).toHaveBeenCalledWith( 'Task moved', 'assertive' );
		expect(
			document.querySelector( 'body > div.eo-root.eo-portal' )
		).not.toBeNull();
		act( () => root!.unmount() );
	} );

	it( 'does nothing when the node is missing', () => {
		expect( mount( '#missing', <Probe /> ) ).toBeUndefined();
	} );
} );
