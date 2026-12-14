/*
 * The managed-post notice on post.php (M1-T89, SCR-WF-08).
 *
 * @covers TC-WF-030b (unit part) the notice says "This post is edited in EditorialOrbit" and
 *         links to the task; "Edit in WordPress instead…" only for people who may detach;
 *         no task summary without access; the deleted-task message.
 */
jest.mock(
	'@editorialorbit/ui',
	() => {
		// eslint-disable-next-line import/no-extraneous-dependencies -- the test renderer's React.
		const { cloneElement } = require( 'react' );
		return {
			statusSlugs: [
				'draft',
				'in-review',
				'needs-changes',
				'approved',
				'scheduled',
				'published',
			],
			Avatar: ( { name } ) => <span data-avatar={ name } />,
			StatusPill: ( { status, label } ) => (
				<span data-status={ status }>{ label || status }</span>
			),
			DescriptionList: ( { items } ) => (
				<dl>
					{ items.map( ( item ) => (
						<div key={ item.term }>
							<dt>{ item.term }</dt>
							<dd>{ item.value }</dd>
						</div>
					) ) }
				</dl>
			),
			Button: ( { render, children } ) =>
				cloneElement( render, {}, children ),
		};
	},
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { fireEvent, render, screen } from '@testing-library/react';
import {
	ManagedPostNotice,
	noticeText,
	summaryRows,
} from '../ManagedPostNotice';

const SUMMARY = {
	ref: 'TSK-9',
	title: 'Pricing explained',
	campaign: 'Q4 launch',
	status: 'in-review',
	statusLabel: 'In review',
	step: 'Editorial review',
	people: [ { id: 2, name: 'Maya Chen', avatar: '' } ],
	sites: 3,
};

const DATA = {
	postId: 12,
	postTitle: 'Pricing explained',
	postExcerpt: 'Why we changed our prices.',
	postsUrl: 'http://site/wp-admin/edit.php',
	taskMissing: false,
	taskUrl: 'http://site/wp-admin/admin.php?page=eorb-task&id=9&tab=write',
	summary: SUMMARY,
	canDetach: true,
	detachUrl:
		'http://site/wp-admin/admin.php?page=eorb-task&id=9&tab=write&detach=1',
};

describe( 'summaryRows', () => {
	it( 'lists the task, campaign, step and sites', () => {
		const rows = summaryRows( SUMMARY );
		expect( rows.map( ( row ) => row.term ) ).toEqual( [
			'Task',
			'Campaign',
			'Step',
			'Sites',
		] );
		expect( rows[ 0 ].value ).toBe( 'TSK-9 · Pricing explained' );
		expect( rows[ 3 ].value ).toBe( 'Publishes to 3 sites' );
	} );

	it( 'leaves out the campaign and sites when there are none', () => {
		const rows = summaryRows( { ...SUMMARY, campaign: '', sites: 0 } );
		expect( rows.map( ( row ) => row.term ) ).toEqual( [ 'Task', 'Step' ] );
	} );

	it( 'is empty without access to the task', () => {
		expect( summaryRows( null ) ).toEqual( [] );
	} );
} );

describe( 'ManagedPostNotice', () => {
	it( 'explains, links to the Write tab and focuses it', () => {
		render( <ManagedPostNotice data={ DATA } /> );

		expect(
			screen.getByRole( 'dialog', { name: 'Managed in EditorialOrbit' } )
		).toBeTruthy();
		expect(
			screen.getByText( /This post is edited in EditorialOrbit/ )
		).toBeTruthy();
		const open = screen.getByText( 'Open in EditorialOrbit' );
		expect( open.getAttribute( 'href' ) ).toBe( DATA.taskUrl );
		expect( document.activeElement ).toBe( open );
		expect( screen.getByText( 'Editorial review' ) ).toBeTruthy();
		expect(
			screen
				.getByText( 'Edit in WordPress instead…' )
				.getAttribute( 'href' )
		).toBe( DATA.detachUrl );
	} );

	it( 'has no detach link without the capability', () => {
		render(
			<ManagedPostNotice
				data={ { ...DATA, canDetach: false, detachUrl: null } }
			/>
		);
		expect( screen.queryByText( 'Edit in WordPress instead…' ) ).toBeNull();
	} );

	it( 'shows no summary and no Open button without access to the task', () => {
		render(
			<ManagedPostNotice
				data={ { ...DATA, summary: null, taskUrl: null } }
			/>
		);
		expect( screen.queryByText( 'Task' ) ).toBeNull();
		expect( screen.queryByText( 'Open in EditorialOrbit' ) ).toBeNull();
		expect( document.activeElement ).toBe(
			screen.getByText( 'Back to posts' )
		);
	} );

	it( 'says when the task was deleted', () => {
		const data = {
			...DATA,
			taskMissing: true,
			summary: null,
			taskUrl: null,
			detachUrl: null,
		};
		expect( noticeText( data ) ).toMatch( /task was deleted/ );
		render( <ManagedPostNotice data={ data } /> );
		expect( screen.getByText( /task was deleted/ ) ).toBeTruthy();
	} );

	it( 'hands Edit in WordPress instead to onDetach when given (M1-T90)', () => {
		const onDetach = jest.fn();
		render( <ManagedPostNotice data={ DATA } onDetach={ onDetach } /> );
		fireEvent.click( screen.getByText( 'Edit in WordPress instead…' ) );
		expect( onDetach ).toHaveBeenCalledWith( DATA );
	} );
} );
