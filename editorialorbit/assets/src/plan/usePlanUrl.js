/**
 * The Plan page's URL state (R43, EO-PLAN-007): `view`, the filters (`f[…]`) and `search`.
 * Switching view pushes a history entry (Back returns to the last view); filters and search
 * replace the current one. Back and Forward update the page.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { PLAN_VIEWS, readPlanUrl, writePlanUrl } from '../common/plan-filters';

/**
 * The view to open: the URL's, else the remembered one, else Calendar.
 *
 * @param {string}  fromUrl     `view` in the URL ('' when absent).
 * @param {string}  remembered  `eorb_plan_prefs.last_view`.
 * @param {boolean} hasTimeline Timeline is available (its bundle registered it).
 * @return {string} View.
 */
export function startView( fromUrl, remembered, hasTimeline ) {
	const allowed = PLAN_VIEWS.filter(
		( view ) => hasTimeline || view !== 'timeline'
	);
	if ( allowed.includes( fromUrl ) ) {
		return fromUrl;
	}
	if ( allowed.includes( remembered ) ) {
		return remembered;
	}
	return 'calendar';
}

/**
 * @param {Object}  args
 * @param {string}  args.remembered  Remembered view.
 * @param {boolean} args.hasTimeline Timeline is available (its bundle registered it).
 * @return {Object} `{view, filters, search, setView, setFilters, setSearch}`.
 */
export function usePlanUrl( { remembered, hasTimeline } ) {
	const [ state, setState ] = useState( () => {
		const read = readPlanUrl( window.location.search );
		return {
			...read,
			view: startView( read.view, remembered, hasTimeline ),
		};
	} );

	// Put the chosen view in the URL so a reload or a shared link opens the same one.
	useEffect( () => {
		const next = writePlanUrl( window.location.href, state );
		if ( next !== window.location.href ) {
			window.history.replaceState( window.history.state, '', next );
		}
		// Only on the first render; later changes write the URL themselves.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	useEffect( () => {
		const sync = () => {
			const read = readPlanUrl( window.location.search );
			setState( {
				...read,
				view: startView( read.view, remembered, hasTimeline ),
			} );
		};
		window.addEventListener( 'popstate', sync );
		return () => window.removeEventListener( 'popstate', sync );
	}, [ remembered, hasTimeline ] );

	const write = useCallback( ( change, push ) => {
		setState( ( current ) => {
			const next = { ...current, ...change };
			const url = writePlanUrl( window.location.href, next );
			if ( push ) {
				window.history.pushState( window.history.state, '', url );
			} else {
				window.history.replaceState( window.history.state, '', url );
			}
			return next;
		} );
	}, [] );

	return {
		...state,
		setView: useCallback( ( view ) => write( { view }, true ), [ write ] ),
		setFilters: useCallback(
			( filters ) => write( { filters }, false ),
			[ write ]
		),
		setSearch: useCallback(
			( search ) => write( { search }, false ),
			[ write ]
		),
	};
}
