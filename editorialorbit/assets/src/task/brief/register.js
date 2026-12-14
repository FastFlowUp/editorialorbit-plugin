/**
 * Puts the Brief panel in the Write tab's panel slot (R168,
 * `window.editorialOrbit.write.registerPanel`). The panel's code loads the first time it
 * opens; the strip button only carries the brief's state: "Brief attached" once the task
 * has one, "Updated since you started" while the writer hasn't opened the newer version
 * (EO-BRF-001 AC2, EO-BRF-007 AC2). With the Briefs module off the button isn't there
 * (BRF rule 5).
 */
import { Suspense, lazy, useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SkeletonText } from '@editorialorbit/ui';
import { registerPanel } from '../write/panels';
import { briefCalls } from './api';
import { briefsOn } from './model';
import { useBrief } from './store';
import './strip.scss';

const BriefPanel = lazy( () =>
	import( /* webpackChunkName: "task-brief" */ './BriefPanel' )
);

/**
 * The dot and words on the Brief button.
 *
 * @param {Object}   props
 * @param {Object}   props.task Task (`id`, `has_brief`).
 * @param {Function} props.api  Fetcher.
 * @return {Element|null} Indicator.
 */
export function BriefIndicator( { task, api } ) {
	const calls = useMemo( () => ( api ? briefCalls( api ) : null ), [ api ] );
	const { state } = useBrief( task.id, calls, {
		load: Boolean( task.has_brief && calls ),
	} );
	const attached =
		state.status === 'ready' ||
		( state.status !== 'empty' && Boolean( task.has_brief ) );
	if ( ! attached ) {
		return null;
	}
	const updated =
		state.status === 'ready' && Boolean( state.brief?.updated_since_start );
	return (
		<span
			className="eo-brief-dot"
			data-state={ updated ? 'updated' : 'attached' }
		>
			<span className="eo-visually-hidden">
				{ updated
					? __( ', updated since you started', 'editorialorbit' )
					: __( ', brief attached', 'editorialorbit' ) }
			</span>
		</span>
	);
}

/**
 * The panel body, loaded on first open.
 *
 * @param {Object} props Render props from the Write tab.
 * @return {Element} Panel.
 */
function render( props ) {
	return (
		<Suspense
			fallback={
				<SkeletonText
					lines={ 6 }
					label={ __( 'Loading the brief', 'editorialorbit' ) }
				/>
			}
		>
			<BriefPanel { ...props } />
		</Suspense>
	);
}

/** Register (or re-register, after resetPanels()) the Brief panel. */
export function registerBriefPanel() {
	registerPanel( {
		key: 'brief',
		label: __( 'Brief', 'editorialorbit' ),
		order: 10,
		available: ( { task } ) => briefsOn( task ),
		indicator: BriefIndicator,
		render,
	} );
}
