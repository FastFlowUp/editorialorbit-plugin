/**
 * @jest-environment node
 *
 * Orbit UI as an external in the plugin builds (architecture §2.2).
 *
 * @covers TC-DS-014c (unit part) Screen entries in Free and Pro take Orbit UI from the one
 *        `editorialorbit-ui` handle; only Free's orbit-ui entries compile it.
 * @covers TC-DS-014d (unit part) The chart, dnd, calendar, board (R100), timeline, editor
 *        (R102), table (R81), date, palette, filters and comments chunks are separate handles.
 */
import { join, resolve } from 'node:path';

// eslint-disable-next-line @typescript-eslint/no-var-requires
const helper = require( '../../config/webpack-plugin-config.cjs' );

const REPO = resolve( __dirname, '../../../..' );
const FREE_SRC = join( REPO, 'editorialorbit/assets/src' );

class DependencyExtractionWebpackPlugin {
	options: Record< string, unknown >;
	constructor( options = {} ) {
		this.options = { useDefaults: true, ...options };
	}
	externalizeWpDeps(
		{ request }: { request: string; context?: string },
		callback: ( err?: Error | null, result?: unknown ) => void
	) {
		const external = ( this.options.requestToExternal as any )?.( request );
		return external ? callback( null, external ) : callback();
	}
}

function externalFor( config: any, request: string, context: string ) {
	const plugin = config.plugins.find(
		( p: any ) => p.constructor.name === 'DependencyExtractionWebpackPlugin'
	);
	let result: unknown;
	plugin.externalizeWpDeps(
		{ request, context },
		( _: unknown, value: unknown ) => {
			result = value;
		}
	);
	return result;
}

describe( 'withOrbitUi()', () => {
	const base = {
		entry: {},
		plugins: [ new DependencyExtractionWebpackPlugin() ],
	};

	it( 'maps every Orbit UI request to a global and a handle', () => {
		expect( helper.requestToExternal( '@editorialorbit/ui' ) ).toEqual( [
			'editorialOrbit',
			'ui',
		] );
		expect( helper.requestToExternal( '@editorialorbit/ui/wp' ) ).toEqual( [
			'editorialOrbit',
			'ui',
			'wp',
		] );
		expect( helper.requestToHandle( '@editorialorbit/ui' ) ).toBe(
			'editorialorbit-ui'
		);
		expect( helper.requestToHandle( '@editorialorbit/ui/wp' ) ).toBe(
			'editorialorbit-ui'
		);
		expect( helper.requestToHandle( '@editorialorbit/ui/chart' ) ).toBe(
			'editorialorbit-ui-chart'
		);
		expect( helper.requestToHandle( '@editorialorbit/ui/dnd' ) ).toBe(
			'editorialorbit-ui-dnd'
		);
		expect( helper.requestToHandle( '@editorialorbit/ui/table' ) ).toBe(
			'editorialorbit-ui-table'
		);
		expect(
			helper.requestToExternal( '@editorialorbit/ui/table' )
		).toEqual( [ 'editorialOrbit', 'uiTable' ] );
		expect( helper.requestToHandle( '@editorialorbit/ui/date' ) ).toBe(
			'editorialorbit-ui-date'
		);
		expect( helper.requestToExternal( '@editorialorbit/ui/date' ) ).toEqual(
			[ 'editorialOrbit', 'uiDate' ]
		);
		expect( helper.requestToHandle( '@editorialorbit/ui/palette' ) ).toBe(
			'editorialorbit-ui-palette'
		);
		expect(
			helper.requestToExternal( '@editorialorbit/ui/palette' )
		).toEqual( [ 'editorialOrbit', 'uiPalette' ] );
		// M1-T127: the filters and comments chunks.
		expect( helper.requestToHandle( '@editorialorbit/ui/filters' ) ).toBe(
			'editorialorbit-ui-filters'
		);
		expect(
			helper.requestToExternal( '@editorialorbit/ui/filters' )
		).toEqual( [ 'editorialOrbit', 'uiFilters' ] );
		expect( helper.requestToHandle( '@editorialorbit/ui/comments' ) ).toBe(
			'editorialorbit-ui-comments'
		);
		expect(
			helper.requestToExternal( '@editorialorbit/ui/comments' )
		).toEqual( [ 'editorialOrbit', 'uiComments' ] );
		// M1-T128: the calendar and board chunks (R100).
		expect( helper.requestToHandle( '@editorialorbit/ui/calendar' ) ).toBe(
			'editorialorbit-ui-calendar'
		);
		expect(
			helper.requestToExternal( '@editorialorbit/ui/calendar' )
		).toEqual( [ 'editorialOrbit', 'uiCalendar' ] );
		expect( helper.requestToHandle( '@editorialorbit/ui/board' ) ).toBe(
			'editorialorbit-ui-board'
		);
		expect(
			helper.requestToExternal( '@editorialorbit/ui/board' )
		).toEqual( [ 'editorialOrbit', 'uiBoard' ] );
		// M1-T129: the timeline and editor chunks (R102).
		expect( helper.requestToHandle( '@editorialorbit/ui/timeline' ) ).toBe(
			'editorialorbit-ui-timeline'
		);
		expect(
			helper.requestToExternal( '@editorialorbit/ui/timeline' )
		).toEqual( [ 'editorialOrbit', 'uiTimeline' ] );
		expect( helper.requestToHandle( '@editorialorbit/ui/editor' ) ).toBe(
			'editorialorbit-ui-editor'
		);
		expect(
			helper.requestToExternal( '@editorialorbit/ui/editor' )
		).toEqual( [ 'editorialOrbit', 'uiEditor' ] );
		expect( helper.requestToExternal( 'lodash' ) ).toBeUndefined();
	} );

	it( 'keeps Orbit UI external everywhere in a build that doesn’t compile it', () => {
		const other = helper.withOrbitUi( base );
		expect(
			externalFor(
				other,
				'@editorialorbit/ui',
				join( REPO, 'editorialorbit/assets/src/campaigns' )
			)
		).toEqual( [ 'editorialOrbit', 'ui' ] );
		expect(
			other.resolve?.alias?.[ '@editorialorbit/ui$' ]
		).toBeUndefined();
	} );

	it( 'compiles Orbit UI only in Free’s orbit-ui entries and src/wp', () => {
		const free = helper.withOrbitUi( base, {
			compileFrom: join( FREE_SRC, 'orbit-ui' ),
		} );
		expect(
			externalFor(
				free,
				'@editorialorbit/ui',
				join( FREE_SRC, 'orbit-ui' )
			)
		).toBeUndefined();
		expect(
			externalFor(
				free,
				'@editorialorbit/ui',
				join( REPO, 'packages/ui/src/wp' )
			)
		).toBeUndefined();
		expect(
			externalFor(
				free,
				'@editorialorbit/ui',
				join( FREE_SRC, 'plan-board' )
			)
		).toEqual( [ 'editorialOrbit', 'ui' ] );
		expect(
			externalFor(
				free,
				'@editorialorbit/ui',
				join( REPO, 'packages/ui/src/views/Chart' )
			)
		).toEqual( [ 'editorialOrbit', 'ui' ] );
		expect( free.resolve.alias[ '@editorialorbit/ui$' ] ).toBe(
			join( REPO, 'packages/ui/src/index.ts' )
		);
		expect( Object.keys( free.entry ) ).toEqual(
			expect.arrayContaining( [
				'orbit-ui-chart',
				'orbit-ui-dnd',
				'orbit-ui-calendar',
				'orbit-ui-board',
				'orbit-ui-timeline',
				'orbit-ui-editor',
				'orbit-ui-table',
				'orbit-ui-date',
				'orbit-ui-palette',
			] )
		);
		// The date and palette chunks take the core from the page's one copy too.
		expect(
			externalFor(
				free,
				'@editorialorbit/ui',
				join( REPO, 'packages/ui/src/components/DatePicker' )
			)
		).toEqual( [ 'editorialOrbit', 'ui' ] );
		// The calendar and board chunks take the core and dnd kit from their chunks.
		for ( const view of [ 'Calendar', 'Board', 'Timeline' ] ) {
			const context = join( REPO, `packages/ui/src/views/${ view }` );
			expect(
				externalFor( free, '@editorialorbit/ui', context )
			).toEqual( [ 'editorialOrbit', 'ui' ] );
			expect(
				externalFor( free, '@editorialorbit/ui/dnd', context )
			).toEqual( [ 'editorialOrbit', 'uiDnd' ] );
		}
		// The editor chunk takes the core (and its Ariakit toolbar) from the core.
		expect(
			externalFor(
				free,
				'@editorialorbit/ui',
				join( REPO, 'packages/ui/src/views/EditorToolbar' )
			)
		).toEqual( [ 'editorialOrbit', 'ui' ] );
		// The table chunk takes the core from the page's one copy.
		expect(
			externalFor(
				free,
				'@editorialorbit/ui',
				join( REPO, 'packages/ui/src/views/DataTable' )
			)
		).toEqual( [ 'editorialOrbit', 'ui' ] );
	} );

	it( 'minifies the shield without merging its selectors', () => {
		expect(
			helper.minifyCss(
				'/* x */\n:is(.eo-root, #eo-x) :is(button, a) {\n\tall: revert-layer;\n}\n'
			)
		).toBe( ':is(.eo-root,#eo-x) :is(button,a){all: revert-layer}\n' );
	} );
} );
