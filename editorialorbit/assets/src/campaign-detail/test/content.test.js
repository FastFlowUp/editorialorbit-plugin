/*
 * Campaign page › Content tab (M1-T106, EO-PLAN-031).
 *
 * @covers TC-PLAN-031 (unit part) the grid shows every article (title, status, words,
 *         published URL per site) and every file, sub-campaigns included by default; the List
 *         toggle switches the layout.
 * @covers TC-PLAN-031b (unit part) an article opens the task page's Write tab; a file opens
 *         its Library details.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import {
	CampaignContent,
	fileType,
	fromLabel,
	itemHref,
	readLayout,
	wordsLabel,
} from '../CampaignContent';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '../campaign-content.scss', () => ( {} ), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const Plain = ( { children } ) => <div>{ children }</div>;
		return {
			IconExternal: () => null,
			Banner: Plain,
			Button: ( { children, onClick } ) => (
				<button type="button" onClick={ onClick }>
					{ children }
				</button>
			),
			Card: ( { children } ) => <article>{ children }</article>,
			EmptyState: ( { message, action } ) => (
				<div>
					<p>{ message }</p>
					{ action }
				</div>
			),
			IconGrid: 'grid',
			IconList: 'list',
			IconPlus: 'plus',
			List: ( { items, renderItem } ) => (
				<ul>
					{ items.map( ( item, index ) =>
						renderItem( item, index )
					) }
				</ul>
			),
			ListGroup: ( { label, children } ) => (
				<section aria-label={ label }>{ children }</section>
			),
			ListItem: ( { title, href, secondary, trailing } ) => (
				<li>
					<a href={ href }>{ title }</a>
					{ secondary }
					{ trailing }
				</li>
			),
			SegmentedControl: ( { options, value, onChange, label } ) => (
				<div role="radiogroup" aria-label={ label }>
					{ options.map( ( option ) => (
						<button
							key={ option.value }
							type="button"
							role="radio"
							aria-checked={ value === option.value }
							onClick={ () => onChange( option.value ) }
						>
							{ option.label }
						</button>
					) ) }
				</div>
			),
			Skeleton: () => <p>Loading</p>,
			StatusPill: ( { status, label } ) => (
				<span data-status={ status }>{ label || status }</span>
			),
			Toggle: ( { checked, label, onChange } ) => (
				<button
					type="button"
					role="switch"
					aria-checked={ checked }
					onClick={ () => onChange( ! checked ) }
				>
					{ label }
				</button>
			),
		};
	},
	{ virtual: true }
);

const CONTENT = {
	articles: [
		{
			task_id: 41,
			ref: 'TSK-41',
			title: 'Introducing Lumen 3.0',
			status: 'published',
			status_label: 'Published',
			is_sent_back: false,
			campaign: { id: 3, ref: 'CPN-3', title: 'Q4 Launch' },
			word_count: 1240,
			published: [
				{ site: 'this', name: 'Lumen', url: 'https://lumen.test/3-0' },
			],
			thumb: '',
			write_url: '/wp-admin/admin.php?page=eorb-task&id=41&tab=write',
		},
		{
			task_id: 42,
			ref: 'TSK-42',
			title: 'Launch FAQ',
			status: 'draft',
			status_label: 'Needs changes',
			is_sent_back: true,
			campaign: { id: 7, ref: 'CPN-7', title: 'Launch week' },
			word_count: 0,
			published: [],
			thumb: '',
			write_url: '/wp-admin/admin.php?page=eorb-task&id=42&tab=write',
		},
	],
	assets: [
		{
			id: 1,
			attachment_id: 90,
			kind: 'library',
			title: 'Dashboard hero',
			mime: 'image/png',
			is_image: true,
			thumb: '/hero-300.png',
			url: '/uploads/hero.png',
			details_url: '/wp-admin/upload.php?item=90',
			from: {
				type: 'task',
				id: 41,
				ref: 'TSK-41',
				title: 'Introducing Lumen 3.0',
			},
		},
		{
			id: 2,
			attachment_id: 91,
			kind: 'upload',
			title: 'Press kit',
			mime: 'application/pdf',
			is_image: false,
			thumb: '',
			url: '/uploads/press-kit.pdf',
			details_url: null,
			from: { type: 'campaign', id: 3, ref: 'CPN-3', title: 'Q4 Launch' },
		},
	],
};

describe( 'helpers', () => {
	it( 'reads the layout from the URL', () => {
		expect( readLayout( '?page=eorb-campaigns&campaign=3' ) ).toBe(
			'grid'
		);
		expect( readLayout( '?layout=list' ) ).toBe( 'list' );
		expect( readLayout( '?layout=table' ) ).toBe( 'grid' );
	} );

	it( 'words, origin and type', () => {
		expect( wordsLabel( 1240 ) ).toBe( '1,240 words' );
		expect( wordsLabel( 0 ) ).toBe( 'No words yet' );
		expect( fromLabel( CONTENT.assets[ 0 ] ) ).toBe(
			'TSK-41 · Introducing Lumen 3.0'
		);
		expect( fileType( CONTENT.assets[ 1 ] ) ).toBe( 'PDF' );
		expect( fileType( { mime: 'application/pdf', url: '' } ) ).toBe(
			'PDF'
		);
	} );

	it( 'opens articles in Write and files in the Library', () => {
		expect( itemHref( CONTENT.articles[ 0 ], 'article' ) ).toContain(
			'tab=write'
		);
		expect( itemHref( CONTENT.assets[ 0 ], 'asset' ) ).toBe(
			'/wp-admin/upload.php?item=90'
		);
		// Without the Media Library the file itself opens.
		expect( itemHref( CONTENT.assets[ 1 ], 'asset' ) ).toBe(
			'/uploads/press-kit.pdf'
		);
	} );
} );

describe( 'CampaignContent', () => {
	it( 'shows articles and files in a grid, sub-campaigns included, and switches to List', async () => {
		const api = jest.fn().mockResolvedValue( { content: CONTENT } );
		const onLayout = jest.fn();
		const onSubs = jest.fn();
		const { rerender } = render(
			<CampaignContent
				campaignId={ 3 }
				api={ api }
				subs
				onSubs={ onSubs }
				layout="grid"
				onLayout={ onLayout }
			/>
		);
		await act( async () => {} );

		expect( api ).toHaveBeenCalledWith( '/campaigns/3', {
			query: { include: [ 'content' ], include_sub_campaigns: '1' },
		} );

		const article = screen.getByRole( 'link', {
			name: 'Introducing Lumen 3.0',
		} );
		expect( article.getAttribute( 'href' ) ).toContain( 'tab=write' );
		expect( screen.getByText( 'published' ).dataset.status ).toBe(
			'published'
		);
		// Sent back: the Needs changes pill.
		expect( screen.getByText( 'needs-changes' ) ).toBeTruthy();
		expect( screen.getByText( '1,240 words' ) ).toBeTruthy();
		expect(
			screen
				.getByRole( 'link', { name: /View on Lumen/ } )
				.getAttribute( 'href' )
		).toBe( 'https://lumen.test/3-0' );
		// From a sub-campaign: named under the words.
		expect( screen.getByText( 'No words yet · Launch week' ) ).toBeTruthy();
		expect(
			screen
				.getByRole( 'link', { name: 'Dashboard hero' } )
				.getAttribute( 'href' )
		).toBe( '/wp-admin/upload.php?item=90' );
		expect(
			screen.getByRole( 'link', { name: 'Press kit' } )
		).toBeTruthy();

		fireEvent.click( screen.getByRole( 'radio', { name: 'List' } ) );
		expect( onLayout ).toHaveBeenCalledWith( 'list' );

		rerender(
			<CampaignContent
				campaignId={ 3 }
				api={ api }
				subs
				onSubs={ onSubs }
				layout="list"
				onLayout={ onLayout }
			/>
		);
		expect(
			screen.getByRole( 'region', { name: 'Articles' } )
		).toBeTruthy();
		expect(
			screen
				.getByRole( 'link', { name: 'Launch FAQ' } )
				.getAttribute( 'href' )
		).toContain( 'id=42&tab=write' );

		fireEvent.click( screen.getByRole( 'switch' ) );
		expect( onSubs ).toHaveBeenCalledWith( false );
	} );

	it( 'asks for this campaign only when sub-campaigns are off', async () => {
		const api = jest.fn().mockResolvedValue( { content: CONTENT } );
		render(
			<CampaignContent
				campaignId={ 3 }
				api={ api }
				subs={ false }
				onSubs={ jest.fn() }
				layout="grid"
				onLayout={ jest.fn() }
			/>
		);
		await act( async () => {} );
		expect( api.mock.calls[ 0 ][ 1 ].query.include_sub_campaigns ).toBe(
			'0'
		);
	} );

	it( 'has one sentence and Add task when empty', async () => {
		const api = jest
			.fn()
			.mockResolvedValue( { content: { articles: [], assets: [] } } );
		const onAdd = jest.fn();
		render(
			<CampaignContent
				campaignId={ 3 }
				api={ api }
				subs
				onSubs={ jest.fn() }
				layout="grid"
				onLayout={ jest.fn() }
				onAdd={ onAdd }
			/>
		);
		await act( async () => {} );
		expect(
			screen.getByText( 'No content in this campaign yet.' )
		).toBeTruthy();
		fireEvent.click( screen.getByRole( 'button', { name: 'Add task' } ) );
		expect( onAdd ).toHaveBeenCalled();
	} );
} );
