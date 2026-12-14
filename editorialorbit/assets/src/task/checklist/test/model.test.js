/*
 * Checklist rows (M1-T45, EO-WF-015).
 *
 * @covers TC-WF-015e (unit part) the Checks panel says "3 of 4 checks pass" and lists failing
 *         rules first.
 * @covers TC-WF-015c (unit part) a blocking "before publish" rule that fails is an Approval
 *         check row with its label and a link to fix it; the lock reason names it.
 * @covers TC-WF-015d (unit part) an advisory rule that fails is a warning, not a block.
 * @covers TC-WF-015f (unit part) a skipped rule never blocks.
 */
import {
	checklistItems,
	firstBlocking,
	fixHref,
	summaryText,
	taskResults,
} from '../model';
import {
	approvalPassed,
	checkItems,
	lockReason,
	refusalItems,
} from '../../publish/model';

const rule = ( key, extra = {} ) => ( {
	rule: key,
	label: key,
	mode: 'blocking',
	when: 'before_approval',
	status: 'pass',
	passed: true,
	detail: '',
	fix: 'write',
	...extra,
} );

const list = [
	rule( 'featured_image', { fix: 'details' } ),
	rule( 'alt_text', {
		when: 'before_publish',
		status: 'fail',
		passed: false,
		detail: '1 image has no description.',
		label: 'Every image has alt text',
	} ),
	rule( 'word_count', {
		mode: 'advisory',
		status: 'fail',
		passed: false,
		label: 'At least 600 words',
		detail: '420 words. Add 180 more.',
	} ),
	rule( 'focus_keyword', { status: 'skipped', detail: 'Not available' } ),
];

describe( 'checklist model', () => {
	it( 'counts passing checks, skipped ones included', () => {
		expect( summaryText( list ) ).toBe( '2 of 4 checks pass' );
		expect( summaryText( [] ) ).toBe( '' );
		expect( summaryText( list.slice( 0, 1 ) ) ).toBe(
			'1 of 1 checks pass'
		);
	} );

	it( 'puts blocking, then suggested, then skipped, then passing rows', () => {
		const items = checklistItems( list, {
			href: ( result ) => fixHref( result, { id: 7 } ),
		} );
		expect( items.map( ( item ) => item.status ) ).toEqual( [
			'blocking',
			'missing',
			'open',
			'done',
		] );
		expect( items[ 0 ] ).toMatchObject( {
			label: 'Every image has alt text',
			description: '1 image has no description.',
			href: 'admin.php?page=eorb-task&id=7&tab=write',
		} );
		expect( items[ 1 ].description ).toContain(
			'Warning only: it can still be approved.'
		);
		// No fix link on passing or skipped rows.
		expect( items[ 2 ].href ).toBeUndefined();
		expect( items[ 3 ].href ).toBeUndefined();
	} );

	it( 'filters by moment and finds the first blocking failure', () => {
		expect(
			checklistItems( list, { when: 'before_publish' } )
		).toHaveLength( 1 );
		expect( firstBlocking( list, 'before_publish' )?.rule ).toBe(
			'alt_text'
		);
		expect( firstBlocking( list, 'before_approval' ) ).toBeNull();
		expect(
			taskResults( { run: { gate: { checklist: list } } } )
		).toHaveLength( 4 );
		expect( taskResults( {} ) ).toEqual( [] );
	} );
} );

describe( 'Approval check with checklist rules', () => {
	const task = {
		id: 7,
		post_id: 9,
		status: 'approved',
		can: { publish: true },
		run: {
			gate: {
				passed: false,
				reasons: [ 'checklist:alt_text' ],
				checklist: list,
			},
			current_step: null,
		},
	};

	it( 'keeps the approval row done and adds the failing rule', () => {
		expect( approvalPassed( task ) ).toBe( true );
		const items = checkItems( task );
		expect( items[ 0 ] ).toMatchObject( {
			label: 'Every image has alt text',
			status: 'blocking',
		} );
		expect( items.find( ( item ) => item.id === 'approval' )?.status ).toBe(
			'done'
		);
		expect( lockReason( task ) ).toBe( 'Every image has alt text' );
	} );

	it( 'still says it needs approval while it does', () => {
		const waiting = {
			...task,
			run: {
				...task.run,
				gate: {
					...task.run.gate,
					reasons: [ 'approval_pending', 'checklist:alt_text' ],
				},
			},
		};
		expect( approvalPassed( waiting ) ).toBe( false );
		expect( lockReason( waiting ) ).toBe(
			'Needs approval before publishing'
		);
	} );

	it( 'lists the rules of a refused publish and of a refused approval', () => {
		const publish = refusalItems(
			{
				code: 'eorb_publish_gate',
				data: {
					reasons: [ 'checklist:alt_text' ],
					labels: {
						'checklist:alt_text': 'Every image has alt text',
					},
				},
			},
			task
		);
		expect( publish[ 0 ] ).toMatchObject( {
			label: 'Every image has alt text',
			status: 'blocking',
			href: 'admin.php?page=eorb-task&id=7&tab=write',
		} );

		const approve = refusalItems(
			{
				code: 'eorb_checklist_blocking',
				data: {
					rules: [
						rule( 'featured_image', {
							passed: false,
							status: 'fail',
							label: 'Featured image set',
							fix: 'details',
						} ),
					],
				},
			},
			task
		);
		expect( approve ).toEqual( [
			expect.objectContaining( {
				label: 'Featured image set',
				status: 'blocking',
				href: 'admin.php?page=eorb-task&id=7&tab=details#eo-detail-featured',
			} ),
		] );
	} );
} );
