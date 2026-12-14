/*
 * Settings › Storage & CDN helpers (SCR-SET-05).
 *
 * @covers TC-STO-001 (unit part) AWS prefills the endpoint and region from the region; R2
 *         prefills `https://<account>.r2.cloudflarestorage.com`, region `auto` and path-style
 *         on; Other shows an empty endpoint.
 * @covers TC-STO-001b (unit part) the summary reads "Fix 2 settings to save".
 * @covers TC-STO-001d (unit part) EditorialOrbit Cloud is listed but disabled.
 * @covers TC-STO-003b (unit part) a saved key shows as dots plus the last 4.
 * @covers TC-STO-004 (unit part) steps carry Passed / Failed / Skipped text and the code.
 * @covers TC-STO-006 (unit part) aria-valuetext reads "n of 60 files".
 */
import {
	advancedHasError,
	connectionSummary,
	errorSummaryTitle,
	etaText,
	jobProgress,
	jobRunning,
	localFilesText,
	maskedSecret,
	pausedBanner,
	prefillFor,
	providerDefaults,
	providerName,
	providerOptions,
	r2Account,
	regionChanges,
	stepRows,
	summaryItems,
	testValues,
} from '../model';

describe( 'providers', () => {
	it( 'lists the services with Cloud disabled', () => {
		const options = providerOptions();
		expect( options.map( ( o ) => o.value ) ).toEqual( [
			'aws',
			'r2',
			'wasabi',
			'b2',
			'spaces',
			'other',
			'cloud',
		] );
		const cloud = options.find( ( o ) => o.value === 'cloud' );
		expect( cloud.disabled ).toBe( true );
		expect( cloud.description ).toBe( 'Coming in EditorialOrbit Cloud' );
		expect( providerName( 'r2' ) ).toBe( 'Cloudflare R2' );
	} );

	it( 'mirrors Endpoints::defaults()', () => {
		expect( providerDefaults( 'aws', 'eu-west-2' ) ).toEqual( {
			endpoint: 'https://s3.eu-west-2.amazonaws.com',
			region: 'eu-west-2',
			path_style: false,
			send_acl: false,
		} );
		expect( providerDefaults( 'aws' ).endpoint ).toBe(
			'https://s3.us-east-1.amazonaws.com'
		);
		expect( providerDefaults( 'r2' ) ).toEqual( {
			endpoint: 'https://<account>.r2.cloudflarestorage.com',
			region: 'auto',
			path_style: true,
			send_acl: false,
		} );
		expect( providerDefaults( 'other' ).endpoint ).toBe( '' );
		expect( providerDefaults( 'other' ).path_style ).toBe( true );
		expect( providerDefaults( 'spaces' ).endpoint ).toBe(
			'https://fra1.digitaloceanspaces.com'
		);
	} );

	it( 'reads the R2 account from an endpoint', () => {
		expect( r2Account( 'https://8c1e.r2.cloudflarestorage.com' ) ).toBe(
			'8c1e'
		);
		expect(
			r2Account( 'https://<account>.r2.cloudflarestorage.com' )
		).toBe( '' );
		expect( r2Account( 'https://s3.amazonaws.com' ) ).toBe( '' );
	} );

	it( 'prefills on a provider change and keeps locked fields', () => {
		expect(
			prefillFor( 'r2', { provider: 'aws', region: 'eu-west-2' } )
		).toEqual( {
			provider: 'r2',
			endpoint: 'https://<account>.r2.cloudflarestorage.com',
			region: 'auto',
			path_style: true,
			send_acl: false,
		} );
		// AWS keeps a regional region it had.
		expect(
			prefillFor( 'aws', { provider: 'wasabi', region: 'eu-central-1' } )
				.endpoint
		).toBe( 'https://s3.eu-central-1.amazonaws.com' );
		// From R2 (`auto`) AWS falls back to us-east-1.
		expect(
			prefillFor( 'aws', { provider: 'r2', region: 'auto' } ).region
		).toBe( 'us-east-1' );
		expect(
			prefillFor( 'other', { provider: 'aws' }, { endpoint: 'X' } )
		).not.toHaveProperty( 'endpoint' );
	} );

	it( 'rebuilds the endpoint when the region changes', () => {
		expect( regionChanges( 'ap-south-1', { provider: 'aws' } ) ).toEqual( {
			region: 'ap-south-1',
			endpoint: 'https://s3.ap-south-1.amazonaws.com',
		} );
		expect( regionChanges( 'auto', { provider: 'r2' } ) ).toEqual( {
			region: 'auto',
		} );
		expect(
			regionChanges( 'x', { provider: 'aws' }, { endpoint: 'C' } )
		).toEqual( { region: 'x' } );
	} );
} );

describe( 'secrets and errors', () => {
	it( 'masks a saved key', () => {
		expect( maskedSecret( { set: true, last4: '3F9A' } ) ).toBe(
			'••••••••3F9A'
		);
		expect( maskedSecret( { set: false } ) ).toBe( '' );
		expect( maskedSecret( undefined ) ).toBe( '' );
	} );

	it( 'tests unsaved values, secrets only when typed', () => {
		expect(
			testValues(
				{ bucket: 'other', access_key: '', secret: 'abc', region: 'x' },
				[ 'bucket', 'access_key', 'secret' ]
			)
		).toEqual( { bucket: 'other', secret: 'abc' } );
	} );

	it( 'builds the error summary', () => {
		expect( errorSummaryTitle( 2 ) ).toBe(
			'Fix 2 settings to save. Each one is marked below.'
		);
		expect(
			summaryItems(
				{ endpoint: 'Enter an https:// URL.', bucket: 'Too short.' },
				{ endpoint: 'Storage address', bucket: 'Storage space name' }
			)
		).toEqual( [
			{
				fieldId: 'eo-storage-bucket',
				message: 'Storage space name: Too short.',
			},
			{
				fieldId: 'eo-storage-endpoint',
				message: 'Storage address: Enter an https:// URL.',
			},
		] );
		expect( advancedHasError( { bucket: 'x' } ) ).toBe( true );
		expect( advancedHasError( { offload_enabled: 'x' } ) ).toBe( false );
	} );
} );

describe( 'connection', () => {
	const now = new Date( '2026-12-06T10:00:00' );

	it( 'says connected with the provider and the time', () => {
		const summary = connectionSummary(
			{
				configured: true,
				last_test: { at: '2026-12-06T08:12:00', passed: true },
			},
			'r2',
			now
		);
		expect( summary.state ).toBe( 'connected' );
		expect( summary.label ).toBe( 'Connected' );
		expect( summary.detail ).toMatch( /^Cloudflare R2 · checked 0?8:12/ );
	} );

	it( 'covers not set up, unchecked, failed and unreadable keys', () => {
		expect( connectionSummary( { configured: false }, 'aws' ).state ).toBe(
			'incomplete'
		);
		expect(
			connectionSummary( { configured: true, last_test: null }, 'aws' )
				.state
		).toBe( 'unchecked' );
		expect(
			connectionSummary(
				{
					configured: true,
					last_test: { at: '2026-12-06T08:12:00', passed: false },
				},
				'aws',
				now
			).state
		).toBe( 'failed' );
		expect(
			connectionSummary( { keys_unreadable: true }, 'aws' ).state
		).toBe( 'keys' );
	} );

	it( 'turns steps into rows with words and codes', () => {
		const rows = stepRows( [
			{ step: 'put', passed: true, http_status: 200 },
			{
				step: 'get',
				passed: false,
				code: 'AccessDenied',
				message: 'Access denied.',
				hint: 'Give the key read access.',
			},
			{ step: 'delete', passed: null },
		] );
		expect( rows.map( ( r ) => [ r.name, r.word, r.code ] ) ).toEqual( [
			[ 'Upload a test file', 'Passed', '' ],
			[ 'Read it back', 'Failed', 'AccessDenied' ],
			[ 'Delete the test file', 'Skipped', '' ],
		] );
		expect( rows[ 1 ].hint ).toBe( 'Give the key read access.' );
	} );
} );

describe( 'jobs', () => {
	it( 'reports progress with aria-valuetext', () => {
		const progress = jobProgress( {
			state: 'running',
			done: 6240,
			remaining: 4157,
			failed: 3,
			eta_seconds: 1080,
		} );
		expect( progress.value ).toBe( 6240 );
		expect( progress.max ).toBe( 10400 );
		expect( progress.valueText ).toBe( '6,240 of 10,400 files' );
		expect( progress.line ).toBe(
			'6,240 of 10,400 moved · about 18 minutes left'
		);
		expect( progress.running ).toBe( true );
	} );

	it( 'says paused and copied back', () => {
		const progress = jobProgress(
			{ state: 'paused', done: 5, remaining: 25, failed: 0 },
			'copied'
		);
		expect( progress.line ).toBe( '5 of 30 copied back · paused' );
		expect( progress.valueText ).toBe( '5 of 30 files' );
	} );

	it( 'estimates time left', () => {
		expect( etaText( null ) ).toBe( '' );
		expect( etaText( 20 ) ).toBe( 'less than a minute left' );
		expect( etaText( 60 ) ).toBe( 'about 1 minute left' );
		expect( etaText( 7200 ) ).toBe( 'about 2 hours left' );
	} );

	it( 'polls only while a job runs', () => {
		expect( jobRunning( { bulk: { state: 'running' } } ) ).toBe( true );
		expect( jobRunning( { copy_back: { state: 'running' } } ) ).toBe(
			true
		);
		expect( jobRunning( { bulk: { state: 'paused' } } ) ).toBe( false );
		expect( jobRunning( null ) ).toBe( false );
	} );

	it( 'describes the files on this server', () => {
		expect( localFilesText( { attachments: 0 } ) ).toBe(
			'No media files yet.'
		);
		expect(
			localFilesText( { attachments: 10400, offloaded: 10400 } )
		).toBe( 'All 10,400 files are in storage.' );
		expect(
			localFilesText( { attachments: 10400, offloaded: 6240 } )
		).toBe( '4,160 of 10,400 files aren’t in storage yet.' );
	} );

	it( 'explains a pause', () => {
		expect( pausedBanner( { paused: false } ) ).toBeNull();
		expect(
			pausedBanner( { paused: true, paused_reason: 'auth' } ).title
		).toBe( 'Moving files paused: check your keys' );
		const keys = pausedBanner( { paused: true, paused_reason: 'keys' } );
		expect( keys.reenter ).toBe( true );
		expect( keys.title ).toBe( 'Moving files paused: re-enter your keys' );
	} );
} );
