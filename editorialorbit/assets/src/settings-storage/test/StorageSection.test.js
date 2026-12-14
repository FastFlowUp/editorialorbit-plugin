/*
 * Settings › Storage & CDN section (SCR-SET-05).
 *
 * @covers TC-STO-001 (unit part) choosing Cloudflare R2 prefills endpoint, region `auto` and path-style.
 * @covers TC-STO-001b (unit part) inline errors plus "Fix 2 settings to save".
 * @covers TC-STO-001e (unit part) the switch is disabled with "Run Test connection first".
 * @covers TC-STO-001f (unit part) the privacy note names the provider.
 * @covers TC-STO-002 (unit part) a key set by a constant is read-only, shows •••• plus the last 4 and "Set in wp-config.php".
 * @covers TC-STO-004b (unit part) a failed step shows "Failed", its code and the hint.
 * @covers TC-STO-006 (unit part) the status is polled while moving files runs.
 * @covers TC-STO-008c (unit part) the paused banner reads "Moving files paused: check your keys".
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import StorageSection, { POLL_MS } from '../StorageSection';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

const mockApi = jest.fn();
jest.mock( '../../common/api', () => ( {
	apiFromBoot: () => mockApi,
	errorMessage: ( error ) => error?.message || 'Something went wrong.',
} ) );
jest.mock( '../../common/boot', () => ( {
	readBoot: () => ( { adminUrl: 'https://site/wp-admin/' } ),
} ) );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		const Plain = ( { children } ) => <div>{ children }</div>;
		const Row = ( { label, help, error, children } ) => (
			<div>
				<span>{ label }</span>
				{ help && <span>{ help }</span> }
				{ error && <span role="note">{ error }</span> }
				{ children }
			</div>
		);
		const ErrorSummary = ( { title, errors } ) => (
			<div role="alert">
				<p>{ title }</p>
				{ errors.map( ( e ) => (
					<span key={ e.fieldId }>{ e.message }</span>
				) ) }
			</div>
		);
		const FormField = Row;
		FormField.ErrorSummary = ErrorSummary;
		return {
			__toast: toast,
			useToast: () => toast,
			useConfirm: () => () => Promise.resolve( true ),
			Badge: ( { children } ) => <span>{ children }</span>,
			Banner: ( { title, children, actions } ) => (
				<div role="status">
					{ title && <strong>{ title }</strong> }
					{ children }
					{ actions }
				</div>
			),
			Button: ( { children, onClick, disabled } ) => (
				<button type="button" onClick={ onClick } disabled={ disabled }>
					{ children }
				</button>
			),
			Card: ( { title, children } ) => (
				<section>
					<h2>{ title }</h2>
					{ children }
				</section>
			),
			Dialog: ( { open, title, children } ) =>
				open ? (
					<div role="dialog" aria-label={ title }>
						{ children }
					</div>
				) : null,
			EmptyState: ( { message, action } ) => (
				<p>
					{ message }
					{ action }
				</p>
			),
			Fold: ( { title, open, children } ) => (
				<div data-open={ open ? 'yes' : 'no' }>
					<h2>{ title }</h2>
					{ children }
				</div>
			),
			FormField,
			IconError: () => null,
			IconSuccess: () => null,
			IconMinus: () => null,
			Input: require( '@wordpress/element' ).forwardRef( function Input(
				{ value, onChange, readOnly, placeholder, type },
				ref
			) {
				return (
					<input
						ref={ ref }
						value={ value }
						readOnly={ readOnly }
						placeholder={ placeholder }
						data-type={ type }
						onChange={ ( event ) =>
							onChange?.( event.target.value )
						}
					/>
				);
			} ),
			ProgressBar: ( { label, valueText } ) => (
				<div role="progressbar" aria-label={ label }>
					{ valueText }
				</div>
			),
			RadioGroup: Plain,
			Select: ( { value, options, onChange } ) => (
				<select
					aria-label="Storage provider"
					value={ value }
					onChange={ ( event ) => onChange( event.target.value ) }
				>
					{ options.map( ( o ) => (
						<option
							key={ o.value }
							value={ o.value }
							disabled={ o.disabled }
						>
							{ o.label }
						</option>
					) ) }
				</select>
			),
			SettingsRow: Row,
			SkeletonText: () => <p>Loading</p>,
			StatusPill: ( { label } ) => <span>{ label }</span>,
			Toggle: ( { label, checked, disabled, onChange } ) => (
				<button
					type="button"
					role="switch"
					aria-checked={ checked }
					disabled={ disabled }
					onClick={ () => onChange( ! checked ) }
				>
					{ label }
				</button>
			),
		};
	},
	{ virtual: true }
);

const VALUES = {
	provider: 'aws',
	bucket: 'lumen-media',
	endpoint: 'https://s3.us-east-1.amazonaws.com',
	region: 'us-east-1',
	path_prefix: 'wp-content/uploads/',
	path_style: false,
	send_acl: false,
	cdn_url: '',
	offload_enabled: false,
	offload_mode: 'keep_local',
	cache_control: 'public, max-age=31536000, immutable',
};

const STATUS = {
	configured: true,
	keys_unreadable: false,
	offload_enabled: false,
	paused: false,
	paused_reason: null,
	last_test: null,
	totals: { attachments: 10, offloaded: 0, failed: 0, local_only: 0 },
	errors: 0,
	bulk: { state: 'idle', done: 0, remaining: 0, failed: 0 },
	copy_back: { state: 'idle', done: 0, remaining: 0, failed: 0 },
};

let form;

function useFakeForm() {
	return form;
}

function setup( { status = STATUS, formPatch = {}, secrets = {} } = {} ) {
	form = {
		status: 'ready',
		values: { ...VALUES },
		locked: {},
		errors: {},
		loadError: '',
		saving: false,
		changed: [],
		reload: jest.fn(),
		setValue: jest.fn(),
		...formPatch,
	};
	window.editorialOrbit = {
		settings: { useSettingsForm: useFakeForm },
	};
	mockApi.mockImplementation( ( path ) => {
		if ( path === '/storage/status' ) {
			return Promise.resolve( status );
		}
		if ( path === '/settings/storage' ) {
			return Promise.resolve( {
				values: VALUES,
				locked: {},
				secrets,
			} );
		}
		return Promise.resolve( {} );
	} );
	return render( <StorageSection /> );
}

afterEach( () => {
	mockApi.mockReset();
	delete window.editorialOrbit;
	jest.useRealTimers();
} );

describe( 'StorageSection', () => {
	it( 'keeps the switch off until a test passes and names the provider', async () => {
		await act( async () => {
			setup();
		} );
		const toggle = screen.getAllByRole( 'switch' )[ 0 ];
		expect( toggle.disabled ).toBe( true );
		expect(
			screen.getAllByText( 'Run Test connection first' ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.getByText(
				/Media files are sent to Amazon S3\. Mention this on your privacy page\./
			)
		).toBeTruthy();
		expect( screen.getByText( 'Not checked yet' ) ).toBeTruthy();
	} );

	it( 'prefills Cloudflare R2', async () => {
		await act( async () => {
			setup();
		} );
		fireEvent.change( screen.getByLabelText( 'Storage provider' ), {
			target: { value: 'r2' },
		} );
		const calls = Object.fromEntries( form.setValue.mock.calls );
		expect( calls ).toEqual(
			expect.objectContaining( {
				provider: 'r2',
				endpoint: 'https://<account>.r2.cloudflarestorage.com',
				region: 'auto',
				path_style: true,
			} )
		);
	} );

	it( 'shows the error summary and opens Advanced', async () => {
		await act( async () => {
			setup( {
				formPatch: {
					errors: {
						bucket: 'Use 3 to 63 lower-case letters.',
						endpoint: 'Enter an https:// URL.',
					},
				},
			} );
		} );
		expect(
			screen.getByText(
				'Fix 2 settings to save. Each one is marked below.'
			)
		).toBeTruthy();
		expect(
			screen.getByText( 'Advanced' ).parentElement.dataset.open
		).toBe( 'yes' );
	} );

	it( 'shows a constant-set key as read-only with its last 4', async () => {
		await act( async () => {
			setup( {
				formPatch: { locked: { access_key: 'EORB_S3_KEY' } },
				secrets: {
					access_key: { set: true, last4: '3F9A', locked: true },
					secret: { set: true, last4: 'x2Lq', locked: false },
				},
			} );
		} );
		const locked = screen.getByDisplayValue( '••••••••3F9A' );
		expect( locked.readOnly ).toBe( true );
		expect(
			screen.getAllByText( 'Set in wp-config.php' ).length
		).toBeGreaterThan( 0 );
		expect( screen.getByPlaceholderText( '••••••••x2Lq' ).readOnly ).toBe(
			false
		);
	} );

	it( 'lists a failed check with its code and hint', async () => {
		await act( async () => {
			setup();
		} );
		mockApi.mockImplementation( ( path ) =>
			path === '/storage/test'
				? Promise.resolve( {
						passed: false,
						steps: [
							{ step: 'put', passed: true },
							{
								step: 'get',
								passed: false,
								code: 'NoSuchBucket',
								message: 'The bucket doesn’t exist.',
								hint: 'Check the storage space name.',
							},
						],
				  } )
				: Promise.resolve( STATUS )
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Check connection' } )
			);
		} );
		expect( mockApi ).toHaveBeenCalledWith( '/storage/test', {
			method: 'POST',
			data: { values: {} },
		} );
		expect( screen.getByText( 'Failed' ) ).toBeTruthy();
		expect( screen.getByText( 'Passed' ) ).toBeTruthy();
		expect( screen.getByText( 'NoSuchBucket' ) ).toBeTruthy();
		expect(
			screen.getByText(
				'The bucket doesn’t exist. Check the storage space name.'
			)
		).toBeTruthy();
	} );

	it( 'polls the status while moving files', async () => {
		jest.useFakeTimers();
		const running = {
			...STATUS,
			last_test: { at: '2026-12-06T08:12:00Z', passed: true },
			bulk: {
				state: 'running',
				done: 20,
				remaining: 40,
				failed: 0,
				eta_seconds: 120,
			},
		};
		await act( async () => {
			setup( { status: running } );
		} );
		expect( screen.getByRole( 'progressbar' ).textContent ).toBe(
			'20 of 60 files'
		);
		const before = mockApi.mock.calls.filter(
			( [ path ] ) => path === '/storage/status'
		).length;
		await act( async () => {
			jest.advanceTimersByTime( POLL_MS );
		} );
		const after = mockApi.mock.calls.filter(
			( [ path ] ) => path === '/storage/status'
		).length;
		expect( after ).toBe( before + 1 );
	} );

	it( 'explains a pause caused by the keys', async () => {
		await act( async () => {
			setup( {
				status: { ...STATUS, paused: true, paused_reason: 'auth' },
			} );
		} );
		expect(
			screen.getByText( 'Moving files paused: check your keys' )
		).toBeTruthy();
	} );
} );
