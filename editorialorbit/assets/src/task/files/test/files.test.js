/*
 * The Files panel (M1-T75, EO-PLAN-035) with stand-ins for Orbit UI.
 *
 * @covers TC-PLAN-035 (unit part) rows show a thumbnail or type tag, name, size, who and when;
 *         an upload is sent as multipart with the nonce and the new row is added.
 * @covers TC-PLAN-035b (unit part) a 413 or 415 refusal shows the server's words on the row.
 * @covers TC-PLAN-035c (unit part) Remove from task sends DELETE and says the file stays in
 *         the Media Library.
 * @covers TC-PLAN-035d (unit part) with the Library's expiry dates an expiry date shows as "Expires …" or
 *         "Expired".
 * @covers TC-PLAN-028 (unit part) on a campaign the panel lists, uploads to and removes from
 *         `/campaigns/{id}/attachments`.
 * @covers TC-PLAN-028c (unit part) without campaign edit rights the files are read-only.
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
				format: ( value ) => `on ${ String( value ).slice( 0, 10 ) }`,
			} ),
			Badge: ( { children } ) => <span>{ children }</span>,
			Banner: ( { children } ) => <div role="status">{ children }</div>,
			Button: ( { children, onClick } ) => (
				<button type="button" onClick={ onClick }>
					{ children }
				</button>
			),
			FileDrop: ( { onFiles, items } ) => (
				<div>
					<button
						type="button"
						onClick={ () =>
							onFiles( [
								new File( [ 'x' ], 'hero.png', {
									type: 'image/png',
								} ),
							] )
						}
					>
						drop
					</button>
					{ items.map( ( row ) => (
						<p key={ row.id } data-error={ row.error || '' }>
							{ row.name } { row.error }
						</p>
					) ) }
				</div>
			),
			IconButton: ( { label } ) => <span>{ label }</span>,
			IconMore: () => null,
			IconTile: () => <span data-icon-tile="" />,
			IconAudio: () => null,
			IconDocument: () => null,
			IconFile: () => null,
			IconImage: () => null,
			IconVideo: () => null,
			List: ( { children } ) => <ul>{ children }</ul>,
			ListItem: ( { title, secondary, meta, leading, actions } ) => (
				<li>
					{ leading }
					{ title }
					<small>{ secondary }</small>
					{ meta }
					{ actions }
				</li>
			),
			Menu: ( { items } ) => (
				<div>
					{ items
						.filter( ( item ) => item.onSelect )
						.map( ( item ) => (
							<button
								type="button"
								key={ item.id }
								onClick={ item.onSelect }
							>
								{ item.label }
							</button>
						) ) }
				</div>
			),
			Skeleton: () => null,
		};
	},
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { FilesPanel } from '../FilesPanel';
import { sendFile } from '../api';
import {
	expiryChip,
	fileDetails,
	fileTag,
	formatSize,
	mergeAttachments,
} from '../model';

const dates = {
	today: () => '2026-12-04',
	toLocalDate: ( value ) => String( value ).slice( 0, 10 ),
	format: ( value ) => `on ${ String( value ).slice( 0, 10 ) }`,
};

const row = ( overrides = {} ) => ( {
	id: 5,
	attachment_id: 90,
	kind: 'upload',
	title: 'interview-notes',
	mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
	size: 49152,
	thumb: '',
	url: 'http://lumen.test/wp-content/uploads/interview-notes.docx',
	added_by: { id: 3, name: 'Daniel Okafor' },
	created_at: '2026-11-06T10:00:00Z',
	...overrides,
} );

/**
 * A stand-in XMLHttpRequest answering with `status` and `body`.
 *
 * @param {number} status HTTP status.
 * @param {Object} body   JSON body.
 * @param {Object} seen   Collects what was sent.
 * @return {Function} Constructor.
 */
const fakeXhr = ( status, body, seen ) =>
	function Xhr() {
		this.upload = {};
		this.headers = {};
		this.open = ( method, url ) => Object.assign( seen, { method, url } );
		this.setRequestHeader = ( name, value ) => {
			this.headers[ name ] = value;
			seen.headers = this.headers;
		};
		this.send = ( form ) => {
			seen.form = form;
			this.status = status;
			this.responseText = JSON.stringify( body );
			this.onload();
		};
	};

describe( 'Files model', () => {
	it( 'formats sizes like WordPress', () => {
		expect( formatSize( 49152 ) ).toBe( '48 KB' );
		expect( formatSize( 1258291 ) ).toBe( '1.2 MB' );
		expect( formatSize( 0 ) ).toBe( '' );
	} );

	it( 'tags the type and writes size, who and when', () => {
		expect( fileTag( row() ) ).toBe( 'DOCX' );
		expect( fileDetails( row(), dates ) ).toMatch(
			/^48 KB · Daniel Okafor · /
		);
		expect( fileDetails( row( { kind: 'library' } ), dates ) ).toMatch(
			/^Media Library · /
		);
	} );

	it( 'shows expiry only when there is a date', () => {
		expect( expiryChip( row(), dates ) ).toBeNull();
		expect(
			expiryChip(
				row( { expires_on: '2026-12-31', expired: false } ),
				dates
			).text
		).toMatch( /^Expires / );
		expect(
			expiryChip(
				row( { expires_on: '2026-12-01', expired: true } ),
				dates
			)
		).toEqual( { text: 'Expired', expired: true, tone: 'error' } );
	} );

	it( 'merges new rows in server order', () => {
		expect(
			mergeAttachments(
				[ row(), row( { id: 6 } ) ],
				[ row( { id: 6, title: 'x' } ), row( { id: 7 } ) ]
			).map( ( item ) => [ item.id, item.title ] )
		).toEqual( [
			[ 5, 'interview-notes' ],
			[ 6, 'x' ],
			[ 7, 'interview-notes' ],
		] );
	} );
} );

describe( 'sendFile', () => {
	it( 'posts multipart with the nonce and resolves with the rows', async () => {
		const seen = {};
		const file = new window.File( [ 'x' ], 'hero.png', {
			type: 'image/png',
		} );
		const added = await sendFile( {
			url: 'http://lumen.test/wp-json/editorialorbit/v1/tasks/9/attachments',
			nonce: 'abc',
			file,
			Xhr: fakeXhr( 201, [ row( { id: 8 } ) ], seen ),
		} );
		expect( seen.method ).toBe( 'POST' );
		expect( seen.headers[ 'X-WP-Nonce' ] ).toBe( 'abc' );
		expect( seen.form.get( 'file' ).name ).toBe( 'hero.png' );
		expect( added[ 0 ].id ).toBe( 8 );
	} );

	it( 'rejects with the server error', async () => {
		await expect(
			sendFile( {
				url: '/x',
				file: new window.File( [ 'x' ], 'a.exe' ),
				Xhr: fakeXhr(
					415,
					{
						code: 'eorb_file_type',
						message: 'This site doesn’t accept that type of file.',
					},
					{}
				),
			} )
		).rejects.toMatchObject( { code: 'eorb_file_type' } );
	} );
} );

describe( 'FilesPanel', () => {
	const flush = () => act( () => Promise.resolve() );
	const boot = {
		restRoot: 'http://lumen.test/wp-json/editorialorbit/v1',
		restNonce: 'abc',
		task: { uploads: { max_size: 2097152, can_upload: true } },
	};

	it( 'lists files and removes one, keeping it in the Media Library', async () => {
		const api = jest.fn( ( path, options = {} ) =>
			Promise.resolve(
				options.method === 'DELETE'
					? { deleted: true }
					: [
							row(),
							row( {
								id: 6,
								kind: 'library',
								expires_on: '2026-12-31',
								expired: false,
							} ),
					  ]
			)
		);
		render(
			<FilesPanel
				taskId={ 9 }
				task={ { id: 9, can: { edit: true } } }
				boot={ boot }
				api={ api }
			/>
		);
		await flush();
		expect( screen.getAllByText( 'interview-notes' ) ).toHaveLength( 2 );
		expect( screen.getByText( /^Expires / ) ).toBeTruthy();
		await act( async () => {
			fireEvent.click( screen.getAllByText( 'Remove from task' )[ 0 ] );
		} );
		expect( api ).toHaveBeenCalledWith( '/tasks/9/attachments/5', {
			method: 'DELETE',
		} );
		expect( toast.show ).toHaveBeenCalledWith(
			expect.objectContaining( {
				message:
					'Removed from the task. It’s still in the Media Library.',
			} )
		);
		expect( screen.getAllByText( 'interview-notes' ) ).toHaveLength( 1 );
	} );

	it( 'shows a refused upload on its row', async () => {
		const original = window.XMLHttpRequest;
		window.XMLHttpRequest = fakeXhr(
			413,
			{
				code: 'eorb_file_too_large',
				message:
					'That file is too big. The most this site takes is 2 MB.',
			},
			{}
		);
		const api = jest.fn( () => Promise.resolve( [] ) );
		render(
			<FilesPanel
				taskId={ 9 }
				task={ { id: 9, can: { edit: true } } }
				boot={ boot }
				api={ api }
			/>
		);
		await flush();
		await act( async () => {
			fireEvent.click( screen.getByText( 'drop' ) );
		} );
		expect(
			document
				.querySelector( '[data-error]' )
				.getAttribute( 'data-error' )
		).toBe( 'That file is too big. The most this site takes is 2 MB.' );
		window.XMLHttpRequest = original;
	} );

	it( 'hides upload controls without edit rights', async () => {
		render(
			<FilesPanel
				taskId={ 9 }
				task={ { id: 9, can: { edit: false } } }
				boot={ boot }
				api={ jest.fn( () => Promise.resolve( [] ) ) }
			/>
		);
		await flush();
		expect( screen.queryByText( 'drop' ) ).toBeNull();
		expect( screen.getByText( 'No files on this task yet.' ) ).toBeTruthy();
	} );
} );

describe( 'FilesPanel on a campaign', () => {
	const flush = () => act( () => Promise.resolve() );
	const boot = {
		restRoot: 'http://lumen.test/wp-json/editorialorbit/v1',
		restNonce: 'abc',
	};
	const uploads = { max_size: 2097152, can_upload: true };

	it( 'lists, uploads and removes campaign files', async () => {
		const original = window.XMLHttpRequest;
		const seen = {};
		window.XMLHttpRequest = fakeXhr(
			201,
			[ row( { id: 8, title: 'hero' } ) ],
			seen
		);
		const api = jest.fn( ( path, options = {} ) =>
			Promise.resolve(
				options.method === 'DELETE' ? { deleted: true } : [ row() ]
			)
		);
		render(
			<FilesPanel
				objectType="campaign"
				objectId={ 3 }
				canEdit
				uploads={ uploads }
				boot={ boot }
				api={ api }
			/>
		);
		await flush();
		expect( api ).toHaveBeenCalledWith( '/campaigns/3/attachments' );
		expect(
			screen.getByText(
				'Files on this campaign and items linked from the Media Library.'
			)
		).toBeTruthy();

		await act( async () => {
			fireEvent.click( screen.getByText( 'drop' ) );
		} );
		expect( seen.method ).toBe( 'POST' );
		expect( seen.url ).toBe(
			'http://lumen.test/wp-json/editorialorbit/v1/campaigns/3/attachments'
		);
		expect( screen.getByText( 'hero' ) ).toBeTruthy();
		window.XMLHttpRequest = original;

		await act( async () => {
			fireEvent.click(
				screen.getAllByText( 'Remove from campaign' )[ 0 ]
			);
		} );
		expect( api ).toHaveBeenCalledWith( '/campaigns/3/attachments/5', {
			method: 'DELETE',
		} );
		expect( toast.show ).toHaveBeenCalledWith(
			expect.objectContaining( {
				message:
					'Removed from the campaign. It’s still in the Media Library.',
			} )
		);
	} );

	it( 'is read-only for people who can’t edit the campaign', async () => {
		render(
			<FilesPanel
				objectType="campaign"
				objectId={ 3 }
				canEdit={ false }
				uploads={ uploads }
				boot={ boot }
				api={ jest.fn( () => Promise.resolve( [] ) ) }
			/>
		);
		await flush();
		expect( screen.queryByText( 'drop' ) ).toBeNull();
		expect( screen.queryByText( 'Remove from campaign' ) ).toBeNull();
		expect( screen.getByText( 'No files on this campaign.' ) ).toBeTruthy();
	} );
} );
