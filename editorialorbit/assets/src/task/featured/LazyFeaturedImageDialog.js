/**
 * Choose featured image (SCR-WF-22) in its own chunk, loaded the first time it opens from
 * the Write strip or Details (design-system.md §5). It saves through `store.js`, which
 * stays in task.js, so every chunk shares one store.
 */
import { lazy } from '@wordpress/element';
import { Deferred } from '../Deferred';

const FeaturedImageDialog = lazy( () =>
	import(
		/* webpackChunkName: "task-featured-dialog" */ './FeaturedImageDialog'
	).then( ( module ) => ( { default: module.FeaturedImageDialog } ) )
);

/**
 * @param {Object} props Props of FeaturedImageDialog (`open`, `onOpenChange`, …).
 */
export function LazyFeaturedImageDialog( props ) {
	return (
		<Deferred when={ props.open }>
			<FeaturedImageDialog { ...props } />
		</Deferred>
	);
}

export default LazyFeaturedImageDialog;
