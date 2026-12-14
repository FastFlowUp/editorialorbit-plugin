/**
 * M1-T136 plugs into the featured image seams (slots.js, R217): the **From a link** tab
 * (needs `upload_files`; order 20, after Library and Upload) and **Edit image**. Both load
 * their code the first time they open, so the task page stays small. Imported once by the
 * Details section and the Write thumbnail.
 */
import { Suspense, lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Spinner } from '@editorialorbit/ui';
import { openImageEditor } from './editor';
import { registerEditor, registerSource } from './slots';

const LinkTab = lazy( () =>
	import( /* webpackChunkName: "task-image-link" */ './LinkTab' )
);

/**
 * The From a link tab, loaded when it first shows.
 *
 * @param {Object} props Source tab props (slots.js).
 * @return {Element} Tab body.
 */
function LinkSource( props ) {
	return (
		<Suspense fallback={ <Spinner size="sm" /> }>
			<LinkTab { ...props } />
		</Suspense>
	);
}

/** Register both; safe to call again (tests reset the seams). */
export function registerImageExtras() {
	registerSource( {
		key: 'link',
		label: __( 'From a link', 'editorialorbit' ),
		order: 20,
		available: ( { canUpload } ) => Boolean( canUpload ),
		Component: LinkSource,
	} );
	registerEditor( openImageEditor );
}

registerImageExtras();
