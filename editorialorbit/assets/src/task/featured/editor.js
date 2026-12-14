/**
 * Opens **Edit image** (SCR-WF-23) through the `registerEditor` seam (slots.js, R217).
 * `openImageEditor( {image, task, onSaved} )` asks; an `ImageEditorHost` shows the dialog.
 * Details and Choose featured image each render a host, and the newest one mounted wins, so
 * the editor opened from the Selected panel sits inside (on top of) Choose featured image.
 * The dialog's code loads the first time it opens.
 */
import {
	Suspense,
	lazy,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';

const ImageEditDialog = lazy( () =>
	import( /* webpackChunkName: "task-image-edit" */ './ImageEditDialog' )
);

/** The hosts mounted, oldest first: each is `( request ) => void`. */
const hosts = [];
let request = null;

const notify = () =>
	hosts.forEach( ( host, index ) =>
		host( index === hosts.length - 1 ? request : null )
	);

/**
 * Open Edit image.
 *
 * @param {Object}   options
 * @param {Object}   options.image   FeaturedImage (Details: saving sets it on the task) or a
 *                                   Library image (Choose featured image: replaces the selection).
 * @param {Object}   options.task    Task (`id`).
 * @param {Function} options.onSaved `( image ) => void` with the new version in the same shape.
 */
export function openImageEditor( { image, task, onSaved } ) {
	if ( ! image ) {
		return;
	}
	request = { image, task, onSaved, open: true, key: Date.now() };
	notify();
}

/** Close Edit image (kept mounted, closed, so focus goes back to the button). */
export function closeImageEditor() {
	request = request ? { ...request, open: false } : null;
	notify();
}

/**
 * Where Edit image shows.
 *
 * @param {Object}   props
 * @param {Function} props.api      Fetcher.
 * @param {Function} [props.onOpen] `( request|null ) => void` when it opens or closes here.
 */
export function ImageEditorHost( { api, onOpen } ) {
	const [ current, setCurrent ] = useState( null );
	const onOpenRef = useRef( onOpen );
	onOpenRef.current = onOpen;

	useEffect( () => {
		const host = ( next ) => {
			setCurrent( next );
			onOpenRef.current?.( next );
		};
		hosts.push( host );
		notify();
		return () => {
			hosts.splice( hosts.indexOf( host ), 1 );
			notify();
		};
	}, [] );

	if ( ! current ) {
		return null;
	}
	return (
		<Suspense fallback={ null }>
			<ImageEditDialog
				key={ current.key }
				open={ current.open }
				onOpenChange={ ( open ) => ! open && closeImageEditor() }
				image={ current.image }
				task={ current.task }
				api={ api }
				onSaved={ current.onSaved }
			/>
		</Suspense>
	);
}

/** Tests: forget every request. */
export function resetImageEditor() {
	request = null;
}
