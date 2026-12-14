/*
 * A connected site's card under "Where to publish" (SCR-WF-10, M2-T39, M2-T41).
 *
 * @covers TC-HUB-010c (unit part) the card names the site and shows Update on site, Preview,
 *         Share preview link.
 * @covers TC-HUB-014  (unit part) "Changed on the site" shows who and offers "Keep their edit" and
 *         "Use the EditorialOrbit version".
 * @covers TC-HUB-002o (unit part) the card says which fields the site didn't save.
 * @covers TC-HUB-019b (unit part) a blocked staging card says "Not sent: this is a staging site".
 * @covers TC-WF-042e (unit part) the card shows the site's image, "Own image for this site" and
 *         "Needs updating" after a change.
 * @covers TC-HUB-010g (unit part) the card's date reads like this site's card; another clock adds a note.
 * @covers TC-WF-042g (unit part) "Featured image didn’t reach …" with Try again.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { fireEvent, render, screen } from '@testing-library/react';
import { SiteCard } from '../SiteCards';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui/date', () => ( { DatePicker: () => null } ), {
	virtual: true,
} );
jest.mock(
	'@editorialorbit/ui',
	() => {
		const Plain = ( { children } ) => <div>{ children }</div>;
		return {
			useToast: () => ( { show: jest.fn() } ),
			Badge: ( { children } ) => <span>{ children }</span>,
			Banner: Plain,
			Button: ( { children, onClick, disabled, disabledReason } ) => (
				<button
					type="button"
					onClick={ onClick }
					disabled={ disabled }
					title={ disabledReason }
				>
					{ children }
				</button>
			),
			Card: ( { children } ) => <section>{ children }</section>,
			Checkbox: () => null,
			Combobox: () => null,
			Dialog: () => null,
			Drawer: () => null,
			EmptyState: () => null,
			Fold: Plain,
			FormField: Plain,
			IconButton: ( { label, onClick } ) => (
				<button type="button" onClick={ onClick }>
					{ label }
				</button>
			),
			IconFilters: () => null,
			IconPlus: () => null,
			Input: () => null,
			List: Plain,
			ListItem: Plain,
			Select: () => null,
			SkeletonRows: () => null,
			StatusPill: ( { label } ) => <span>{ label }</span>,
			Textarea: () => null,
		};
	},
	{ virtual: true }
);

const base = {
	id: 7,
	display_status: 'draft',
	status: 'draft',
	site: {
		id: 2,
		name: 'Lumen Blog',
		host: 'blog.lumen.test',
		environment: 'production',
		timezone: 'UTC',
	},
	overrides: {},
	seo_overrides: {},
	effective: {},
	warnings: [],
	sync_from_master: true,
};

describe( 'SiteCard', () => {
	it( 'names the site and offers the actions', () => {
		const act = jest.fn();
		render(
			<SiteCard
				target={ base }
				paused={ false }
				canPublish
				canEdit
				act={ act }
				onOptions={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Lumen Blog' ) ).toBeTruthy();
		// R953: the name is the title; the line says what it is, not its address.
		expect( screen.getByText( 'Connected site' ) ).toBeTruthy();
		expect( screen.queryByText( 'Posting to blog.lumen.test' ) ).toBeNull();
		fireEvent.click( screen.getByText( 'Update on site' ) );
		expect( act ).toHaveBeenCalledWith( base, 'sync' );
		fireEvent.click( screen.getByText( 'Share preview link' ) );
		expect( act ).toHaveBeenCalledWith( base, 'preview-link' );
	} );

	it( 'starts the published date with a capital, in the site’s locale format', () => {
		render(
			<SiteCard
				target={ {
					...base,
					display_status: 'live',
					status: 'live',
					published_at: '2026-11-17T08:14:00Z',
				} }
				paused={ false }
				canPublish
				canEdit
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		const line = screen.getByText( /^Published / );
		expect( line.textContent ).toContain( '17' );
		expect( screen.queryByText( /^published / ) ).toBeNull();
	} );

	it( 'shows times like this site’s card, with the site’s own clock as a note (R980)', () => {
		const target = {
			...base,
			display_status: 'scheduled',
			status: 'scheduled',
			scheduled_at: '2026-12-17T09:00:00Z',
			site: {
				...base.site,
				name: 'Lumen Europe',
				timezone: 'Europe/Paris',
			},
		};
		const { rerender } = render(
			<SiteCard
				target={ target }
				paused={ false }
				canPublish
				canEdit
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		// This site (UTC) and its Settings › General formats, as on this site's card.
		expect(
			screen.getByText( 'Publishes December 17, 2026 9:00 am' )
		).toBeTruthy();
		expect(
			screen.getByText( '10:00 am in Lumen Europe’s time (CET)' )
		).toBeTruthy();
		rerender(
			<SiteCard
				target={ {
					...target,
					site: { ...target.site, timezone: 'UTC' },
				} }
				paused={ false }
				canPublish
				canEdit
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		expect( screen.queryByText( /’s time \(/ ) ).toBeNull();
	} );

	it( 'disables Update on site while paused', () => {
		render(
			<SiteCard
				target={ base }
				paused
				canPublish
				canEdit={ false }
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Update on site' ).disabled ).toBe( true );
	} );

	it( 'shows "Changed on the site" with both choices', () => {
		const act = jest.fn();
		const target = {
			...base,
			display_status: 'out_of_sync',
			status: 'out_of_sync',
			drift: {
				state: 'edited',
				detail: {
					editor: { name: 'Ana Ruiz' },
					at: '2026-11-17T08:14:00Z',
				},
			},
		};
		render(
			<SiteCard
				target={ target }
				paused={ false }
				canPublish
				canEdit
				act={ act }
				onOptions={ jest.fn() }
			/>
		);
		expect( screen.getAllByText( 'Changed on the site' ).length ).toBe( 1 );
		expect( screen.getByText( /Ana Ruiz changed the post/ ) ).toBeTruthy();
		fireEvent.click( screen.getByText( 'Use the EditorialOrbit version' ) );
		expect( act ).toHaveBeenCalledWith( target, 'resolve', {
			winner: 'master',
		} );
		fireEvent.click( screen.getByText( 'Keep their edit' ) );
		expect( act ).toHaveBeenCalledWith( target, 'resolve', {
			winner: 'site',
		} );
	} );

	it( 'explains a staging block', () => {
		render(
			<SiteCard
				target={ { ...base, display_status: 'blocked_environment' } }
				paused={ false }
				canPublish
				canEdit
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( /Not sent: this is a staging site. It won/ )
		).toBeTruthy();
	} );

	it( 'says which custom fields the site didn’t save', () => {
		render(
			<SiteCard
				target={ {
					...base,
					display_status: 'live',
					status: 'live',
					warnings: [
						{
							code: 'field_ignored',
							field: 'meta.region',
							label: 'Region',
						},
					],
				} }
				paused={ false }
				canPublish
				canEdit
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( /Lumen Blog didn’t save this field: Region\./ )
		).toBeTruthy();
	} );

	it( 'shows no fields note when every field was saved', () => {
		render(
			<SiteCard
				target={ base }
				paused={ false }
				canPublish
				canEdit
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		expect( screen.queryByText( /didn’t save/ ) ).toBeNull();
	} );

	it( 'says the featured image didn’t reach the site, with Try again', () => {
		const act = jest.fn();
		const target = {
			...base,
			status: 'live',
			display_status: 'live',
			warnings: [ { code: 'media_failed', field: 'featured_image' } ],
		};
		render(
			<SiteCard
				target={ target }
				paused={ false }
				canPublish
				canEdit
				act={ act }
				onOptions={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( 'Featured image didn’t reach Lumen Blog.' )
		).toBeTruthy();
		fireEvent.click( screen.getByText( 'Try again' ) );
		expect( act ).toHaveBeenCalledWith( target, 'sync' );
	} );

	it( 'leaves the image line to the failure note when the update failed', () => {
		render(
			<SiteCard
				target={ {
					...base,
					status: 'failed',
					display_status: 'failed',
					warnings: [
						{ code: 'media_failed', field: 'featured_image' },
					],
				} }
				paused={ false }
				canPublish
				canEdit
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		expect(
			screen.queryByText( /Featured image didn’t reach/ )
		).toBeNull();
	} );

	it( 'shows no image line when the image arrived', () => {
		render(
			<SiteCard
				target={ { ...base, status: 'live', display_status: 'live' } }
				paused={ false }
				canPublish
				canEdit
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		expect(
			screen.queryByText( /Featured image didn’t reach/ )
		).toBeNull();
	} );

	it( 'shows "Needs updating" after the image changed on a live site', () => {
		const { rerender } = render(
			<SiteCard
				target={ {
					...base,
					status: 'live',
					display_status: 'live',
					needs_update: true,
				} }
				paused={ false }
				canPublish
				canEdit
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Needs updating' ) ).toBeTruthy();

		rerender(
			<SiteCard
				target={ {
					...base,
					status: 'live',
					display_status: 'live',
					needs_update: false,
				} }
				paused={ false }
				canPublish
				canEdit
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		expect( screen.queryByText( 'Needs updating' ) ).toBeNull();
	} );

	it( 'shows the site’s own image and says so', () => {
		const { container } = render(
			<SiteCard
				target={ {
					...base,
					overrides: {
						featured_media: 91,
						featured_alt: 'Team gallery',
					},
					effective: {
						featured_thumb_url:
							'https://lumen.test/team-150x150.jpg',
						featured_overridden: true,
					},
				} }
				paused={ false }
				canPublish
				canEdit
				act={ jest.fn() }
				onOptions={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Own image for this site' ) ).toBeTruthy();
		const thumb = container.querySelector( 'img' );
		expect( thumb.getAttribute( 'src' ) ).toBe(
			'https://lumen.test/team-150x150.jpg'
		);
		expect( thumb.getAttribute( 'width' ) ).toBe( '64' );
		expect( thumb.getAttribute( 'height' ) ).toBe( '40' );
	} );
} );
