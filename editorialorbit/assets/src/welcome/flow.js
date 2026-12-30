/**
 * The wizard's order and progress (SCR-CORE-01, EO-CORE-012), from `GET /onboarding`.
 *
 * Screen steps: Welcome, then the server steps in rest-api.md order (`site_mode`, `modules`,
 * `statuses_roles`, `workflow`, `team`, `service_keys`, `first_task`). Steps of modules that are off stay in the list as unavailable and are passed over.
 */
import { __ } from '@wordpress/i18n';

export const WELCOME = 'welcome';
export const DONE = 'done';

/** Server step keys, in order (rest-api.md `GET /onboarding`). */
export const STEP_KEYS = [
	'site_mode',
	'modules',
	'statuses_roles',
	'workflow',
	'team',
	'service_keys',
	'first_task',
];

/**
 * Stepper labels (one or two words, R48 terms).
 *
 * @return {Object<string, string>} Key => label.
 */
export function stepLabels() {
	return {
		[ WELCOME ]: __( 'Welcome', 'editorialorbit' ),
		site_mode: __( 'This site', 'editorialorbit' ),
		modules: __( 'Features', 'editorialorbit' ),
		statuses_roles: __( 'Statuses and roles', 'editorialorbit' ),
		workflow: __( 'Review steps', 'editorialorbit' ),
		team: __( 'Your team', 'editorialorbit' ),
		service_keys: __( 'Your services', 'editorialorbit' ),
		first_task: __( 'First task', 'editorialorbit' ),
	};
}

/**
 * Steps left out entirely when unavailable (This site for people who can't manage the site, Your keys when the server leaves it out, Your team for people who
 * can't add accounts); other unavailable steps show as such.
 */
const HIDDEN_WHEN_UNAVAILABLE = [ 'site_mode', 'team', 'service_keys' ];

/**
 * The steps the screen shows: Welcome plus the server steps, without Your keys or Your
 * team when they aren't available (TC-CORE-012, TC-SET-008k, R258).
 *
 * @param {Object} state `GET /onboarding`.
 * @return {Array<{key: string, done: boolean, skipped: boolean, available: boolean}>} Steps.
 */
export function screenSteps( state ) {
	const byKey = Object.fromEntries(
		( state?.steps || [] ).map( ( step ) => [ step.key, step ] )
	);
	const steps = [
		{ key: WELCOME, done: false, skipped: false, available: true },
	];
	STEP_KEYS.forEach( ( key ) => {
		const step = byKey[ key ];
		if ( ! step ) {
			return;
		}
		if ( HIDDEN_WHEN_UNAVAILABLE.includes( key ) && ! step.available ) {
			return;
		}
		steps.push( {
			key,
			done: Boolean( step.done ),
			skipped: Boolean( step.skipped ),
			available: Boolean( step.available ),
		} );
	} );
	return steps;
}

/**
 * The next available step after `key`, or DONE after the last.
 *
 * @param {Array}  steps From screenSteps().
 * @param {string} key   Current key.
 * @return {string} Next key.
 */
export function nextKey( steps, key ) {
	const index = steps.findIndex( ( step ) => step.key === key );
	const next = steps.slice( index + 1 ).find( ( step ) => step.available );
	return next ? next.key : DONE;
}

/**
 * The previous available step before `key`, or null on the first.
 *
 * @param {Array}  steps From screenSteps().
 * @param {string} key   Current key.
 * @return {string|null} Previous key.
 */
export function previousKey( steps, key ) {
	const index = steps.findIndex( ( step ) => step.key === key );
	const before = steps
		.slice( 0, Math.max( index, 0 ) )
		.reverse()
		.find( ( step ) => step.available );
	return before ? before.key : null;
}

/**
 * Where the wizard opens: the `step` in the URL when it is a known available step, else
 * Welcome on a fresh run, else where this admin left off (`current`).
 *
 * @param {Array}  steps   From screenSteps().
 * @param {Object} state   `GET /onboarding`.
 * @param {string} fromUrl `step` query value.
 * @return {string} Key.
 */
export function startKey( steps, state, fromUrl ) {
	const usable = ( key ) =>
		steps.some( ( step ) => step.key === key && step.available );
	if ( fromUrl && usable( fromUrl ) ) {
		return fromUrl;
	}
	const started = steps.some( ( step ) => step.done || step.skipped );
	if ( started && state?.current && usable( state.current ) ) {
		return state.current;
	}
	return WELCOME;
}

/**
 * Stepper data: done (ticked) for saved steps and those behind the current one,
 * unavailable for steps of modules that are off.
 *
 * @param {Array}  steps   From screenSteps().
 * @param {string} current Current key.
 * @return {Array<{id: string, label: string, status: string}>} Stepper steps.
 */
export function stepperSteps( steps, current ) {
	const labels = stepLabels();
	const currentIndex = steps.findIndex( ( step ) => step.key === current );
	return steps.map( ( step, index ) => {
		let status = 'upcoming';
		if ( ! step.available ) {
			status = 'unavailable';
		} else if ( step.key === current ) {
			status = 'current';
		} else if (
			step.done ||
			( currentIndex >= 0 && index < currentIndex ) ||
			current === DONE
		) {
			status = 'done';
		}
		return {
			id: step.key,
			label: labels[ step.key ],
			status,
			// The module is off: say so.
			...( 'unavailable' === status && {
				unavailableNote: __( 'Turned off', 'editorialorbit' ),
			} ),
		};
	} );
}

/**
 * Steps left open (neither done nor skipped) from `key` on: what "Skip setup" marks skipped.
 *
 * @param {Array}  steps From screenSteps().
 * @param {string} [key] First key to include; all when left out.
 * @return {string[]} Server step keys.
 */
export function openKeys( steps, key ) {
	const index = key ? steps.findIndex( ( step ) => step.key === key ) : 0;
	return steps
		.slice( Math.max( index, 0 ) )
		.filter(
			( step ) =>
				step.key !== WELCOME &&
				step.available &&
				! step.done &&
				! step.skipped
		)
		.map( ( step ) => step.key );
}

/**
 * The wizard URL for a step (keeps other query arguments).
 *
 * @param {string} href Current URL.
 * @param {string} key  Step key.
 * @return {string} URL.
 */
export function urlForStep( href, key ) {
	const url = new URL( href );
	if ( key === WELCOME || key === DONE ) {
		url.searchParams.delete( 'step' );
	} else {
		url.searchParams.set( 'step', key );
	}
	return url.toString();
}

/**
 * The module switches that changed, for `PUT /modules`.
 *
 * @param {Array}                   modules `GET /modules` rows.
 * @param {Object<string, boolean>} chosen  Key => on.
 * @return {Object<string, boolean>} Changed keys only.
 */
export function moduleChanges( modules, chosen ) {
	const changes = {};
	( modules || [] ).forEach( ( module ) => {
		if (
			typeof chosen?.[ module.key ] === 'boolean' &&
			chosen[ module.key ] !== Boolean( module.enabled )
		) {
			changes[ module.key ] = chosen[ module.key ];
		}
	} );
	return changes;
}

/**
 * The post types that need approval after a change, in a stable order.
 *
 * @param {string[]} gated Current gated post types.
 * @param {string}   slug  Post type.
 * @param {boolean}  on    Needs approval.
 * @return {string[]} Gated post types.
 */
export function toggleGated( gated, slug, on ) {
	const rest = ( gated || [] ).filter( ( item ) => item !== slug );
	return on ? [ ...rest, slug ] : rest;
}

/**
 * The content types ticked when Review steps opens: the saved ones, or Posts as an offer while
 * the step was never saved. Nothing applies until the administrator saves the step (R1002).
 *
 * @param {string[]} saved Saved `gated_post_types`.
 * @param {boolean}  done  Whether the step was saved before.
 * @return {string[]} Ticked types.
 */
export function offeredTypes( saved, done ) {
	const types = saved || [];
	return types.length === 0 && ! done ? [ 'post' ] : types;
}

/**
 * Whether two lists hold the same values, in any order.
 *
 * @param {Array} a First list.
 * @param {Array} b Second list.
 * @return {boolean} Same values.
 */
export function sameSet( a = [], b = [] ) {
	const left = new Set( a );
	const right = new Set( b );
	return (
		left.size === right.size && [ ...left ].every( ( v ) => right.has( v ) )
	);
}
