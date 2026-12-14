/**
 * Puts Details › Related posts (EO-CORE-023) in the Details tab's extra sections
 * (extra-slots.js), after the built-in rows. The section is a lazy chunk: it loads only when
 * the Details tab shows.
 */
import { Suspense, lazy } from '@wordpress/element';
import { detailsSections } from '../extra-slots';

const RelatedPostsSection = lazy( () =>
	import(
		/* webpackChunkName: "task-related-posts" */ './RelatedPostsSection'
	).then( ( module ) => ( { default: module.RelatedPostsSection } ) )
);

/**
 * @param {Object} props Details section props (`task`, `api`, `onChanged`).
 */
function LazyRelatedPosts( props ) {
	if ( ! props?.task?.post_id || ! props?.task?.can?.edit_post ) {
		return null;
	}
	return (
		<Suspense fallback={ null }>
			<RelatedPostsSection { ...props } />
		</Suspense>
	);
}

detailsSections.register( {
	key: 'related-posts',
	order: 30,
	render: LazyRelatedPosts,
} );
