/*
 * More › Version history (M1-T83, M1-T84, EO-WF-027, SCR-WF-06) with stand-ins for Orbit UI.
 *
 * @covers TC-WF-027b (unit part) picking a version shows it against the current text with
 *         additions and removals highlighted (`<ins>`, `<del>`), with its author, time and
 *         the step it was kept at.
 * @covers TC-WF-027c (unit part) Restore asks first, then sends `confirm: true`, says
 *         "Restored as vN" and refreshes the task (the server applies the approval reset).
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		return {
			__toast: toast,
			useToast: () => toast,
			useDateAdapter: () => ( {
				today: () => '2026-12-04',
				toLocalDate: ( value ) => String( value ).slice( 0, 10 ),
				format: ( value, style ) => `${ style || 'date' }:${ value }`,
			} ),
			Avatar: ( { name } ) => <span data-avatar="">{ name }</span>,
			Badge: ( { children } ) => <span data-badge="">{ children }</span>,
			Banner: ( { children, actions } ) => (
				<div role="status">
					{ children }
					{ actions }
				</div>
			),
			Button: ( { children, onClick, disabled } ) => (
				<button type="button" onClick={ onClick } disabled={ disabled }>
					{ children }
				</button>
			),
			Dialog: ( {
				open,
				title,
				description,
				primaryAction,
				children,
			} ) =>
				open ? (
					<div role="dialog" aria-label={ title }>
						<p>{ description }</p>
						{ children }
						<button
							type="button"
							onClick={ primaryAction.onAction }
						>
							{ primaryAction.label }
						</button>
					</div>
				) : null,
			EmptyState: ( { message } ) => <div>{ message }</div>,
			List: ( { children } ) => <ul>{ children }</ul>,
			ListGroup: ( { label, children } ) => (
				<li>
					<h3>{ label }</h3>
					<ul>{ children }</ul>
				</li>
			),
			ListItem: ( {
				title,
				meta,
				secondary,
				current,
				className,
				onClick,
				href,
			} ) => (
				<li
					className={ className }
					data-current={ current || undefined }
				>
					{ /* eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions */ }
					<a href={ href } onClick={ onClick }>
						{ title }
					</a>
					{ meta }
					{ secondary && <span>{ secondary }</span> }
				</li>
			),
			SegmentedControl: ( { options, value, onChange } ) => (
				<div>
					{ options.map( ( option ) => (
						<button
							type="button"
							key={ option.value }
							aria-pressed={ option.value === value }
							onClick={ () => onChange( option.value ) }
						>
							{ option.label }
						</button>
					) ) }
				</div>
			),
			Select: ( { inlineLabel, options, value, onChange } ) => (
				<span>
					{ inlineLabel }
					<select
						aria-label={ inlineLabel }
						value={ value }
						onChange={ ( event ) => onChange( event.target.value ) }
					>
						{ options.map( ( option ) => (
							<option key={ option.value } value={ option.value }>
								{ option.label }
							</option>
						) ) }
					</select>
				</span>
			),
			Skeleton: () => null,
		};
	},
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import VersionsView from '../VersionsView';
import { DiffView } from '../DiffView';
import { diffDocs } from '../../../editor/versions/diff';
import {
	CURRENT,
	initialSelection,
	keyName,
	parseVersionsParam,
	pick,
	restoredMessage,
	sides,
	versionNote,
	versionsUrl,
} from '../model';

const docOf = ( ...paragraphs ) => ( {
	type: 'doc',
	content: paragraphs.map( ( value ) => ( {
		type: 'paragraph',
		content: [ { type: 'text', text: value } ],
	} ) ),
} );

const ana = { id: 2, name: 'Ana Lopez', avatar: '' };
const run = { steps: [ { id: 7, name: 'Review' } ] };

const versions = [
	{
		version: 3,
		label: '',
		step_event: 'approved',
		step_id: 7,
		title: 'Launch',
		author: ana,
		created_at: '2026-12-04T10:00:00Z',
	},
	{
		version: 2,
		label: 'Restored from version 1',
		step_event: null,
		step_id: null,
		title: 'Launch',
		author: ana,
		created_at: '2026-12-03T09:00:00Z',
	},
	{
		version: 1,
		label: '',
		step_event: null,
		step_id: null,
		title: 'Launch',
		author: ana,
		created_at: '2026-12-03T08:00:00Z',
	},
];

const docs = {
	1: docOf( 'We cut onboarding on average.' ),
	2: docOf( 'We cut onboarding on average.' ),
	3: docOf( 'We cut onboarding time.' ),
};

describe( 'Version history model', () => {
	it( 'reads and writes the versions URL value', () => {
		expect( parseVersionsParam( '13..current' ) ).toEqual( {
			selected: 13,
			against: CURRENT,
		} );
		expect( parseVersionsParam( 'x..0' ) ).toEqual( {
			selected: null,
			against: null,
		} );
		const url = new URL(
			versionsUrl(
				'http://x.test/wp-admin/admin.php?page=eorb-task&id=3&view=history',
				'2..3'
			)
		);
		expect( url.searchParams.get( 'tab' ) ).toBe( 'versions' );
		expect( url.searchParams.get( 'versions' ) ).toBe( '2..3' );
		expect( url.searchParams.has( 'view' ) ).toBe( false );
	} );

	it( 'reads the diff from older to newer, the current text newest', () => {
		expect( sides( 3, CURRENT ) ).toEqual( { older: 3, newer: CURRENT } );
		expect( sides( CURRENT, 1 ) ).toEqual( { older: 1, newer: CURRENT } );
		expect( sides( 2, 1 ) ).toEqual( { older: 1, newer: 2 } );
	} );

	it( 'opens on the newest version against the current text', () => {
		expect( initialSelection( {}, versions ) ).toEqual( {
			selected: 3,
			against: CURRENT,
		} );
		expect(
			initialSelection( { selected: 1, against: 2 }, versions )
		).toEqual( { selected: 1, against: 2 } );
		expect(
			initialSelection( { selected: 99, against: 99 }, versions )
		).toEqual( { selected: 3, against: CURRENT } );
		expect( initialSelection( {}, [] ) ).toBeNull();
	} );

	it( 'keeps the compared side when picking, and swaps when picking it', () => {
		const now = { selected: 3, against: CURRENT };
		expect( pick( now, 1, versions ) ).toEqual( {
			selected: 1,
			against: CURRENT,
		} );
		expect( pick( now, CURRENT, versions ) ).toEqual( {
			selected: CURRENT,
			against: 3,
		} );
	} );

	it( 'words a version row and the restore toast', () => {
		expect( versionNote( versions[ 0 ], run ) ).toBe( 'Approved · Review' );
		expect( versionNote( versions[ 1 ], run ) ).toBe(
			'Restored from version 1'
		);
		expect( keyName( 4 ) ).toBe( 'v4' );
		expect( keyName( CURRENT ) ).toBe( 'Current text' );
		expect( restoredMessage( { kept_as: 15 } ) ).toBe( 'Restored as v15' );
	} );
} );

describe( 'DiffView', () => {
	const diff = diffDocs(
		docOf( 'Keep this. Old words here.' ),
		docOf( 'Keep this. New words here.', 'A new paragraph.' )
	);

	it( 'shows insertions and deletions inline', () => {
		const { container } = render(
			<DiffView
				diff={ diff }
				mode="inline"
				onModeChange={ () => {} }
				olderName="v1"
				newerName="Current text"
			/>
		);
		expect(
			[ ...container.querySelectorAll( 'del' ) ].map(
				( node ) => node.textContent
			)
		).toEqual( [ 'Old' ] );
		expect(
			[ ...container.querySelectorAll( 'ins' ) ].map(
				( node ) => node.textContent
			)
		).toEqual( [ 'New', 'A new paragraph.' ] );
		expect( screen.getByText( '+4 words' ) ).toBeTruthy();
		expect( screen.getByText( '−1 word' ) ).toBeTruthy();
		expect( screen.getByText( '2 changes' ) ).toBeTruthy();
	} );

	it( 'shows the older side without insertions and the newer without deletions', () => {
		const { container } = render(
			<DiffView
				diff={ diff }
				mode="side"
				onModeChange={ () => {} }
				olderName="v1"
				newerName="Current text"
			/>
		);
		const [ older, newer ] = container.querySelectorAll(
			'.eo-vdiff__block--changed .eo-vdiff__side'
		);
		expect( older.querySelector( 'ins' ) ).toBeNull();
		expect( older.querySelector( 'del' ).textContent ).toBe( 'Old' );
		expect( newer.querySelector( 'del' ) ).toBeNull();
		expect( newer.querySelector( 'ins' ).textContent ).toBe( 'New' );
		// The added paragraph has an empty older side.
		const added = container.querySelector( '.eo-vdiff__block--added' );
		expect(
			added
				.querySelector( '.eo-vdiff__side' )
				.hasAttribute( 'data-empty' )
		).toBe( true );
	} );

	it( 'moves focus from change to change', () => {
		const { container } = render(
			<DiffView
				diff={ diff }
				mode="inline"
				onModeChange={ () => {} }
				olderName="v1"
				newerName="Current text"
			/>
		);
		fireEvent.click( screen.getByText( 'Next change' ) );
		expect( document.activeElement ).toBe(
			container.querySelector( '[data-change="0"]' )
		);
		fireEvent.click( screen.getByText( 'Next change' ) );
		expect( document.activeElement ).toBe(
			container.querySelector( '[data-change="1"]' )
		);
		expect( screen.getByText( 'Change 2 of 2' ) ).toBeTruthy();
		expect( screen.getByText( 'Next change' ).disabled ).toBe( true );
	} );

	it( 'says when two versions are the same', () => {
		render(
			<DiffView
				diff={ diffDocs( docOf( 'Same' ), docOf( 'Same' ) ) }
				mode="inline"
				onModeChange={ () => {} }
				olderName="v1"
				newerName="v2"
			/>
		);
		expect( screen.getByText( 'v1 and v2 are the same.' ) ).toBeTruthy();
	} );
} );

describe( 'VersionsView', () => {
	const flush = async () => {
		for ( let i = 0; i < 5; i++ ) {
			// eslint-disable-next-line no-await-in-loop
			await act( () => Promise.resolve() );
		}
	};

	const setup = ( {
		canEdit = true,
		list = versions,
		editing = null,
	} = {} ) => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=eorb-task&id=3&tab=versions'
		);
		const current = {
			version: 12,
			doc: docOf( 'We cut onboarding time by 40%.' ),
			title: 'Launch',
			can_edit: canEdit,
			detached: null,
			editing,
			updated_at: '2026-12-04T11:00:00Z',
		};
		const api = jest.fn( ( path, options = {} ) => {
			if ( path === '/tasks/3/content' ) {
				return Promise.resolve( current );
			}
			const restore = path.match( /versions\/(\d+)\/restore$/ );
			if ( restore && options.method === 'POST' ) {
				return Promise.resolve( {
					version: 13,
					restored_from: Number( restore[ 1 ] ),
					kept_as: 5,
					sync_state: 'ok',
					content: current,
				} );
			}
			const one = path.match( /versions\/(\d+)$/ );
			if ( one ) {
				return Promise.resolve( {
					version: Number( one[ 1 ] ),
					doc: docs[ one[ 1 ] ] || docOf( 'x' ),
					title: 'Launch',
				} );
			}
			return Promise.reject( new Error( `unexpected ${ path }` ) );
		} );
		api.list = jest.fn( () =>
			Promise.resolve( { data: list, total: list.length, totalPages: 1 } )
		);
		const onRestored = jest.fn();
		const view = render(
			<VersionsView
				taskId={ 3 }
				task={ { id: 3, title: 'Launch', run } }
				api={ api }
				boot={ { user: { id: 1 } } }
				onBack={ () => {} }
				onRestored={ onRestored }
			/>
		);
		return { api, onRestored, ...view };
	};

	beforeEach( () => toast.show.mockClear() );

	it( 'lists the current text and the versions by day', async () => {
		setup();
		await flush();
		expect(
			screen.getByRole( 'link', { name: 'Current text' } )
		).toBeTruthy();
		expect( screen.getByRole( 'link', { name: 'v3' } ) ).toBeTruthy();
		expect( screen.getByText( 'Today' ) ).toBeTruthy();
		expect(
			screen.getByText( 'Ana Lopez · Approved · Review' )
		).toBeTruthy();
		expect(
			screen.getByText( 'Ana Lopez · Restored from version 1' )
		).toBeTruthy();
	} );

	it( 'shows a picked version against the current text with author, time and step', async () => {
		const { container } = setup();
		await flush();
		// Opens on v3: approved at Review.
		expect( screen.getByText( 'Kept at: Approved · Review' ) ).toBeTruthy();
		fireEvent.click( screen.getByRole( 'link', { name: 'v1' } ) );
		await flush();
		expect(
			screen.getByText( 'v1 · Ana Lopez · datetime:2026-12-03T08:00:00Z' )
		).toBeTruthy();
		expect(
			screen.getByText( 'Changes from v1 to Current text' )
		).toBeTruthy();
		const diff = container.querySelector( '.eo-vdiff__doc' );
		expect(
			[ ...diff.querySelectorAll( 'del' ) ].map(
				( node ) => node.textContent
			)
		).toEqual( [ 'on average' ] );
		expect(
			[ ...diff.querySelectorAll( 'ins' ) ].map(
				( node ) => node.textContent
			)
		).toEqual( [ 'time by 40%' ] );
		expect(
			new URL( window.location.href ).searchParams.get( 'versions' )
		).toBe( '1..current' );
	} );

	it( 'compares with another version picked in Compare with', async () => {
		const { api } = setup();
		await flush();
		fireEvent.change( screen.getByRole( 'combobox' ), {
			target: { value: '2' },
		} );
		await flush();
		expect( api ).toHaveBeenCalledWith( '/tasks/3/content/versions/2' );
		expect( screen.getByText( 'Changes from v2 to v3' ) ).toBeTruthy();
	} );

	it( 'restores after confirming and refreshes the task', async () => {
		const { api, onRestored } = setup();
		await flush();
		fireEvent.click( screen.getByRole( 'link', { name: 'v1' } ) );
		await flush();
		fireEvent.click( screen.getByText( 'Restore v1' ) );
		const dialog = screen.getByRole( 'dialog' );
		expect(
			within( dialog ).getByText(
				'If this task was approved, it needs approval again.'
			)
		).toBeTruthy();
		fireEvent.click( within( dialog ).getByText( 'Restore v1' ) );
		await flush();
		expect( api ).toHaveBeenCalledWith(
			'/tasks/3/content/versions/1/restore',
			{ method: 'POST', data: { confirm: true } }
		);
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'success',
			message: 'Restored as v5',
		} );
		expect( onRestored ).toHaveBeenCalled();
		expect( api.list ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'warns when someone else is editing', async () => {
		setup( {
			editing: {
				user: { id: 9, name: 'Sam' },
				at: '2026-12-04T11:00:00Z',
			},
		} );
		await flush();
		fireEvent.click( screen.getByText( 'Restore v3' ) );
		expect( screen.getByText( /Sam is editing now/ ) ).toBeTruthy();
	} );

	it( 'hides Restore without edit rights', async () => {
		setup( { canEdit: false } );
		await flush();
		expect( screen.queryByText( /^Restore v/ ) ).toBeNull();
	} );

	it( 'says when there are no versions yet', async () => {
		setup( { list: [] } );
		await flush();
		expect( screen.getByText( 'No earlier versions yet.' ) ).toBeTruthy();
	} );
} );
