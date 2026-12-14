/*
 * Import redirects dialog (SCR-SET-19, EO-CORE-022, R948).
 *
 * @covers TC-CORE-022v a small import answers with its report at once; a large one answers
 *         202, the dialog shows "Importing redirects: done of total" and follows the progress
 *         until the final report; closing it hands the running import to the screen.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import ImportDialog from '../ImportDialog';
import { POLL_MS } from '../ImportProgress';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => ( {
		Banner: ( { children, title } ) => (
			<div role="alert">
				{ title }
				{ children }
			</div>
		),
		Button: ( { children, onClick } ) => (
			<button type="button" onClick={ onClick }>
				{ children }
			</button>
		),
		Dialog: ( { title, children, primaryAction, onOpenChange } ) => (
			<div role="dialog" aria-label={ title }>
				{ children }
				{ primaryAction && (
					<button type="button" onClick={ primaryAction.onAction }>
						{ primaryAction.label }
					</button>
				) }
				<button type="button" onClick={ () => onOpenChange( false ) }>
					Close
				</button>
			</div>
		),
		FileDrop: () => null,
		SkeletonText: ( { label } ) => <p>{ label }</p>,
		ProgressBar: ( { label, value, max } ) => (
			<p>{ `${ label }: ${ value } of ${ max }` }</p>
		),
	} ),
	{ virtual: true }
);

const JOB = 'abcdefghij0123456789';

const report = ( dryRun, added ) => ( {
	dry_run: dryRun,
	total: added,
	added,
	updated: 0,
	skipped: 0,
	errors: [],
	preview: [],
} );

/**
 * Let pending promises settle.
 */
const settle = () => act( async () => {} );

/**
 * Open the dialog for Redirection's redirects (checked on open) with a REST stand-in.
 *
 * @param {Function} answer `( path, options ) => answer` for the real import and progress.
 */
async function openDialog( answer ) {
	const api = jest.fn( async ( path, options = {} ) =>
		options.data?.dry_run ? report( true, 600 ) : answer( path, options )
	);
	const onDone = jest.fn();
	const onClose = jest.fn();
	render(
		<ImportDialog
			open
			source="redirection"
			api={ api }
			onClose={ onClose }
			onDone={ onDone }
		/>
	);
	await settle();

	return { api, onDone, onClose };
}

describe( 'ImportDialog', () => {
	afterEach( () => jest.useRealTimers() );

	it( 'hands on the report of a small import at once', async () => {
		const done = report( false, 600 );
		const { onDone } = await openDialog( () => done );

		fireEvent.click( screen.getByText( 'Import 600 redirects' ) );
		await settle();

		expect( onDone ).toHaveBeenCalledWith( done );
		expect( screen.queryByText( /Importing redirects/ ) ).toBeNull();
	} );

	it( 'follows a large import in the background until it ends', async () => {
		jest.useFakeTimers();
		const final = report( false, 600 );
		const steps = [
			{ job_id: JOB, state: 'running', total: 600, done: 250 },
			{
				job_id: JOB,
				state: 'done',
				total: 600,
				done: 600,
				report: final,
			},
		];
		const { api, onDone } = await openDialog( ( path ) =>
			path === '/redirects/import/redirection'
				? { job_id: JOB, state: 'queued', total: 600, done: 0 }
				: steps.shift()
		);

		fireEvent.click( screen.getByText( 'Import 600 redirects' ) );
		await settle();
		expect(
			screen.getByText( 'Importing redirects: 0 of 600' )
		).toBeTruthy();
		expect( screen.getByText( /imported in the background/ ) ).toBeTruthy();
		expect( screen.queryByText( 'Import 600 redirects' ) ).toBeNull();

		await act( async () => jest.advanceTimersByTime( POLL_MS ) );
		await settle();
		expect( api ).toHaveBeenLastCalledWith( `/redirects/import/${ JOB }` );
		expect(
			screen.getByText( 'Importing redirects: 250 of 600' )
		).toBeTruthy();
		expect( onDone ).not.toHaveBeenCalled();

		await act( async () => jest.advanceTimersByTime( POLL_MS ) );
		await settle();
		expect( onDone ).toHaveBeenCalledWith( final );
	} );

	it( 'hands a running import to the screen when closed', async () => {
		jest.useFakeTimers();
		const started = { job_id: JOB, state: 'queued', total: 600, done: 0 };
		const { onClose } = await openDialog( () => started );

		fireEvent.click( screen.getByText( 'Import 600 redirects' ) );
		await settle();
		fireEvent.click( screen.getByText( 'Close' ) );

		expect( onClose ).toHaveBeenCalledWith( started, true );
	} );

	it( 'shows why a second import is refused', async () => {
		const { onDone } = await openDialog( () => {
			throw {
				code: 'eorb_redirects_import_running',
				message: 'Redirects are still being imported.',
			};
		} );

		fireEvent.click( screen.getByText( 'Import 600 redirects' ) );
		await settle();

		expect(
			screen.getByText( 'Redirects are still being imported.' )
		).toBeTruthy();
		expect( onDone ).not.toHaveBeenCalled();
	} );
} );
