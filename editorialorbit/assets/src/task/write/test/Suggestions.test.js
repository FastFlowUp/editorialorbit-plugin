/*
 * Suggested edits in the Write tab (M1-T82, EO-WF-026) with a fake REST server and stand-ins
 * for Orbit UI and the editor.
 *
 * @covers TC-WF-026 (unit part) the mode menu switches to Suggesting and is remembered; the
 *         panel lists each suggestion with the person's name and time.
 * @covers TC-WF-026b (unit part) Accept and Reject apply the decision in the editor, save at
 *         once, then post `decisions [{mark_id, decision, kind, text}]`; Accept all asks first.
 * @covers TC-WF-026c (unit part) "2 suggestions are still open" before Submit, from the Write
 *         tab's live count or `include[]=content`; Submit anyway goes on, Cancel stops.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		return {
			__toast: toast,
			useToast: () => toast,
			useDateAdapter: () => ( { format: ( iso ) => `at ${ iso }` } ),
			Avatar: () => null,
			EmptyState: ( { message } ) => <p>{ message }</p>,
			Button: ( { children, onClick, disabled } ) => (
				<button type="button" onClick={ onClick } disabled={ disabled }>
					{ children }
				</button>
			),
			Dialog: ( { open, title, primaryAction, onOpenChange } ) =>
				open ? (
					<div role="dialog" aria-label={ title }>
						<button
							type="button"
							onClick={ () => primaryAction.onAction() }
						>
							{ primaryAction.label }
						</button>
						<button
							type="button"
							onClick={ () => onOpenChange( false ) }
						>
							Cancel
						</button>
					</div>
				) : null,
		};
	},
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import {
	SuggestionsPanel,
	decisionsFor,
	liveOpenSuggestions,
	stillOpenText,
	useSubmitSuggestionsCheck,
	useSuggestions,
} from '../Suggestions';

const mark = ( type, id, user ) => ( {
	type,
	attrs: { mark_id: id, user_id: user, at: '2026-12-04T10:00:00Z' },
} );

const DOC = {
	type: 'doc',
	content: [
		{
			type: 'paragraph',
			content: [
				{ type: 'text', text: 'The plan ' },
				{
					type: 'text',
					text: 'quietly ',
					marks: [ mark( 'eoInsertion', 's_ins', 5 ) ],
				},
				{ type: 'text', text: 'ships ' },
				{
					type: 'text',
					text: 'in Q4',
					marks: [ mark( 'eoDeletion', 's_del', 9 ) ],
				},
				{ type: 'text', text: '.' },
			],
		},
	],
};

function Harness( { api, editorApi, saver, editable = true, onReady } ) {
	const suggestions = useSuggestions( {
		taskId: 12,
		api,
		editorApi,
		saver,
		editable,
		boot: { user: { id: 9, name: 'Daniel Ortiz' } },
		content: { suggesters: [ { id: 5, name: 'Maya Chen' } ] },
	} );
	onReady( suggestions );
	return (
		<SuggestionsPanel suggestions={ suggestions } editable={ editable } />
	);
}

function setup( { editable = true } = {} ) {
	const api = jest.fn( async () => null );
	const editorApi = {
		current: { decideSuggestions: jest.fn( () => true ) },
	};
	const saver = {
		current: {
			saveNow: jest.fn( async () => {} ),
			status: () => ( { state: 'saved' } ),
		},
	};
	const hook = { current: null };
	render(
		<Harness
			api={ api }
			editorApi={ editorApi }
			saver={ saver }
			editable={ editable }
			onReady={ ( value ) => ( hook.current = value ) }
		/>
	);
	act( () => hook.current.track( DOC ) );
	return { api, editorApi, saver, hook };
}

beforeEach( () => {
	toast.show.mockClear();
	window.localStorage.clear();
} );

describe( 'useSuggestions and the panel', () => {
	it( 'lists suggestions with who and when, and shares the count', () => {
		setup();

		expect(
			screen.getByText( '2 suggestions are still open' )
		).toBeTruthy();
		expect( screen.getByText( 'Maya Chen' ) ).toBeTruthy();
		expect( screen.getByText( 'Daniel Ortiz' ) ).toBeTruthy();
		expect( screen.getAllByText( 'at 2026-12-04T10:00:00Z' ) ).toHaveLength(
			2
		);
		expect( liveOpenSuggestions( 12 ) ).toBe( 2 );
	} );

	it( 'describes a suggestion for its hover title', () => {
		const { hook } = setup();
		expect(
			hook.current.describe( { user_id: 5, at: 'now' }, 'insertion' )
		).toBe( 'Suggested by Maya Chen · at now' );
		expect( hook.current.describe( { user_id: 77 }, 'deletion' ) ).toBe(
			'Deletion suggested by Someone'
		);
	} );

	it( 'switches to Suggesting and remembers it', () => {
		const { hook } = setup();
		expect( hook.current.editorProp.mode ).toBe( 'editing' );

		act( () => hook.current.editorProp.onModeChange( 'suggesting' ) );

		expect( hook.current.editorProp.mode ).toBe( 'suggesting' );
		expect( hook.current.suggesting ).toBe( true );
		expect( window.localStorage.getItem( 'eorb_editor_mode_9' ) ).toBe(
			'suggesting'
		);
	} );

	it( 'accepts one: applied, saved, then recorded', async () => {
		const { api, editorApi, saver } = setup();

		await act( async () => {
			fireEvent.click( screen.getAllByText( 'Accept' )[ 0 ] );
		} );

		const body = [
			{
				mark_id: 's_ins',
				decision: 'accept',
				kind: 'insertion',
				text: 'quietly ',
			},
		];
		expect( editorApi.current.decideSuggestions ).toHaveBeenCalledWith(
			body
		);
		expect( saver.current.saveNow ).toHaveBeenCalled();
		expect( api ).toHaveBeenCalledWith(
			'/tasks/12/content/suggestions/decisions',
			{ method: 'POST', data: { decisions: body } }
		);
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'success',
			message: 'Suggestion accepted',
		} );
	} );

	it( 'rejects all after asking', async () => {
		const { api } = setup();

		fireEvent.click( screen.getByText( 'Reject all' ) );
		expect(
			screen.getByRole( 'dialog', { name: 'Reject all 2 suggestions?' } )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				screen.getAllByText( 'Reject all' ).slice( -1 )[ 0 ]
			);
		} );

		expect( api.mock.calls[ 0 ][ 1 ].data.decisions ).toEqual(
			decisionsFor(
				[
					{ mark_id: 's_ins', kind: 'insertion', text: 'quietly ' },
					{ mark_id: 's_del', kind: 'deletion', text: 'in Q4' },
				],
				'reject'
			)
		);
	} );

	it( 'doesn’t record a decision whose text couldn’t be saved', async () => {
		const { api, saver } = setup();
		saver.current.status = () => ( { state: 'conflict' } );

		await act( async () => {
			fireEvent.click( screen.getAllByText( 'Reject' )[ 0 ] );
		} );

		expect( api ).not.toHaveBeenCalled();
		expect( toast.show.mock.calls[ 0 ][ 0 ].variant ).toBe( 'error' );
	} );

	it( 'offers no decisions on a read-only canvas', () => {
		setup( { editable: false } );
		expect( screen.queryByText( 'Accept' ) ).toBeNull();
		expect( screen.getByText( 'Maya Chen' ) ).toBeTruthy();
	} );
} );

describe( 'useSubmitSuggestionsCheck', () => {
	function CheckHarness( { api, taskId, onReady } ) {
		const check = useSubmitSuggestionsCheck( { api, taskId } );
		onReady( check );
		return check.dialog;
	}

	function mount( api, taskId ) {
		const ref = { current: null };
		render(
			<CheckHarness
				api={ api }
				taskId={ taskId }
				onReady={ ( value ) => ( ref.current = value ) }
			/>
		);
		return ref;
	}

	it( 'goes on at once without open suggestions', async () => {
		const api = jest.fn( async () => ( {
			content: { open_suggestions: 0 },
		} ) );
		const ref = mount( api, 31 );

		await expect( ref.current.confirm() ).resolves.toBe( true );
		expect( api ).toHaveBeenCalledWith( '/tasks/31', {
			query: { include: [ 'content' ] },
		} );
	} );

	it( 'warns "2 suggestions are still open" and waits for the choice', async () => {
		const api = jest.fn( async () => ( {
			content: { open_suggestions: 2 },
		} ) );
		const ref = mount( api, 32 );

		let answer;
		await act( async () => {
			answer = ref.current.confirm();
		} );
		expect(
			screen.getByRole( 'dialog', {
				name: '2 suggestions are still open.',
			} )
		).toBeTruthy();
		fireEvent.click( screen.getByText( 'Submit anyway' ) );
		await expect( answer ).resolves.toBe( true );

		await act( async () => {
			answer = ref.current.confirm();
		} );
		fireEvent.click( screen.getByText( 'Cancel' ) );
		await expect( answer ).resolves.toBe( false );
	} );

	it( 'uses the Write tab’s live count when it’s open', async () => {
		setup();
		const api = jest.fn();
		const ref = mount( api, 12 );

		let answer;
		await act( async () => {
			answer = ref.current.confirm();
		} );
		expect( api ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'dialog' ).getAttribute( 'aria-label' )
		).toBe( `${ stillOpenText( 2 ) }.` );
		fireEvent.click( screen.getByText( 'Cancel' ) );
		await expect( answer ).resolves.toBe( false );
	} );
} );
