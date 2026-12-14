/**
 * Helpers for the task page's lazy chunks (design-system.md §5): the parts people don't
 * need on first paint load the first time they're shown.
 */
import { Suspense, useRef } from '@wordpress/element';
import { Skeleton } from '@editorialorbit/ui';

/**
 * The loading shape of a lazy tab, view or panel: a skeleton block, no spinner
 * (SCR-WF-05 States).
 *
 * @param {Object} props
 * @param {string} props.label    What is loading, for screen readers.
 * @param {number} [props.height] Height in px.
 */
export function LoadingBlock( { label, height = 320 } ) {
	return <Skeleton width="100%" height={ height } aria-label={ label } />;
}

/**
 * Renders a lazy dialog only once it has been opened, then keeps it mounted, so its chunk
 * loads on first use and closing still runs the dialog's own focus return.
 *
 * @param {Object}  props
 * @param {boolean} props.when     Whether the dialog is open.
 * @param {*}       props.children The lazy dialog.
 */
export function Deferred( { when, children } ) {
	const seen = useRef( false );
	if ( when ) {
		seen.current = true;
	}
	return seen.current ? (
		<Suspense fallback={ null }>{ children }</Suspense>
	) : null;
}
