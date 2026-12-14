/**
 * The inline PDF viewer of an uploaded campaign brief (EO-BRF-008 AC2, SCR-PLAN-08 "Brief"):
 * page navigation, zoom, download and full screen, drawn with `pdfjs-dist` (loaded on first
 * use, so the campaign page doesn't carry it).
 *
 * The canvas is decorative; each page's text is in the page for screen readers, and the
 * Download link always works (SCR-PLAN-08 accessibility notes).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	IconButton,
	IconChevronLeft,
	IconChevronRight,
	IconMinus,
	IconPlus,
	Skeleton,
} from '@editorialorbit/ui';
import { loadPdfJs } from './pdfjs';

/** Zoom steps, in percent. */
export const ZOOMS = [ 50, 75, 100, 125, 150, 200 ];

/**
 * The next zoom step up or down.
 *
 * @param {number} current Percent.
 * @param {number} step    +1 or -1.
 * @return {number} Percent.
 */
export function nextZoom( current, step ) {
	const at = ZOOMS.indexOf( current );
	const index = at === -1 ? ZOOMS.indexOf( 100 ) : at;
	return ZOOMS[ Math.min( ZOOMS.length - 1, Math.max( 0, index + step ) ) ];
}

/**
 * @param {Object}   props
 * @param {string}   props.url       The PDF.
 * @param {string}   props.filename  File name (for Download).
 * @param {Function} [props.load]    Loads pdf.js (replaceable in tests).
 * @param {Function} [props.onPages] Called with the page count once known.
 * @return {Element} The viewer.
 */
export function PdfViewer( { url, filename, load = loadPdfJs, onPages } ) {
	const frame = useRef( null );
	const canvas = useRef( null );
	const [ doc, setDoc ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const [ page, setPage ] = useState( 1 );
	const [ zoom, setZoom ] = useState( 100 );
	const [ text, setText ] = useState( '' );

	useEffect( () => {
		let live = true;
		let task = null;
		setDoc( null );
		setFailed( false );
		setPage( 1 );
		load()
			.then( ( pdfjs ) => {
				task = pdfjs.getDocument( { url, withCredentials: true } );
				return task.promise;
			} )
			.then( ( loaded ) => {
				if ( live ) {
					setDoc( loaded );
					onPages?.( loaded.numPages );
				}
			} )
			.catch( () => {
				if ( live ) {
					setFailed( true );
				}
			} );
		return () => {
			live = false;
			task?.destroy?.();
		};
		// `onPages` only reports; a new function must not reload the file.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ url, load ] );

	useEffect( () => {
		if ( ! doc || ! canvas.current ) {
			return undefined;
		}
		let live = true;
		let render = null;
		doc.getPage( page )
			.then( ( current ) => {
				if ( ! live ) {
					return;
				}
				const ratio = window.devicePixelRatio || 1;
				const viewport = current.getViewport( { scale: zoom / 100 } );
				const node = canvas.current;
				node.width = Math.floor( viewport.width * ratio );
				node.height = Math.floor( viewport.height * ratio );
				node.style.width = `${ Math.floor( viewport.width ) }px`;
				node.style.height = `${ Math.floor( viewport.height ) }px`;
				render = current.render( {
					canvasContext: node.getContext( '2d' ),
					viewport,
					transform:
						ratio === 1 ? null : [ ratio, 0, 0, ratio, 0, 0 ],
				} );
				current
					.getTextContent()
					.then( ( content ) => {
						if ( live ) {
							setText(
								( content.items || [] )
									.map( ( item ) => item.str || '' )
									.join( ' ' )
									.replace( /\s+/g, ' ' )
									.trim()
							);
						}
					} )
					.catch( () => setText( '' ) );
				return render.promise;
			} )
			.catch( () => {} );
		return () => {
			live = false;
			render?.cancel?.();
		};
	}, [ doc, page, zoom ] );

	const pages = doc?.numPages || 0;

	const fullScreen = () => {
		const node = frame.current;
		if ( node?.requestFullscreen ) {
			node.requestFullscreen().catch( () => {} );
		}
	};

	const download = (
		<a href={ url } download={ filename || true }>
			{ __( 'Download', 'editorialorbit' ) }
		</a>
	);

	if ( failed ) {
		return (
			<div className="eo-pdf-viewer eo-pdf-viewer--failed">
				<p>
					{ __( 'This PDF can’t be shown here.', 'editorialorbit' ) }{ ' ' }
					{ download }
				</p>
			</div>
		);
	}

	return (
		<div className="eo-pdf-viewer" ref={ frame }>
			<div
				className="eo-pdf-viewer__bar"
				role="toolbar"
				aria-label={ __( 'Document', 'editorialorbit' ) }
			>
				<IconButton
					icon={ IconChevronLeft }
					label={ __( 'Previous page', 'editorialorbit' ) }
					size="sm"
					disabled={ ! doc || page <= 1 }
					onClick={ () => setPage( ( value ) => value - 1 ) }
				/>
				<span className="eo-pdf-viewer__page" aria-live="polite">
					{ pages
						? sprintf(
								/* translators: 1: page number, 2: number of pages. */
								__( '%1$d / %2$d', 'editorialorbit' ),
								page,
								pages
						  )
						: '–' }
				</span>
				<IconButton
					icon={ IconChevronRight }
					label={ __( 'Next page', 'editorialorbit' ) }
					size="sm"
					disabled={ ! doc || page >= pages }
					onClick={ () => setPage( ( value ) => value + 1 ) }
				/>
				<span className="eo-pdf-viewer__sep" aria-hidden="true" />
				<IconButton
					icon={ IconMinus }
					label={ __( 'Zoom out', 'editorialorbit' ) }
					size="sm"
					disabled={ zoom <= ZOOMS[ 0 ] }
					onClick={ () =>
						setZoom( ( value ) => nextZoom( value, -1 ) )
					}
				/>
				<span className="eo-pdf-viewer__zoom">{ `${ zoom }%` }</span>
				<IconButton
					icon={ IconPlus }
					label={ __( 'Zoom in', 'editorialorbit' ) }
					size="sm"
					disabled={ zoom >= ZOOMS[ ZOOMS.length - 1 ] }
					onClick={ () =>
						setZoom( ( value ) => nextZoom( value, 1 ) )
					}
				/>
				<span className="eo-pdf-viewer__spacer" />
				{ download }
				<Button variant="tertiary" size="sm" onClick={ fullScreen }>
					{ __( 'Full screen', 'editorialorbit' ) }
				</Button>
			</div>
			<div className="eo-pdf-viewer__stage">
				{ ! doc && (
					<Skeleton
						lines={ 6 }
						label={ __( 'Loading the document', 'editorialorbit' ) }
					/>
				) }
				<canvas
					ref={ canvas }
					className="eo-pdf-viewer__canvas"
					aria-hidden="true"
					hidden={ ! doc }
				/>
				{ text && (
					<div className="eo-visually-hidden">
						<h4>
							{ sprintf(
								/* translators: %d: page number. */
								__( 'Page %d', 'editorialorbit' ),
								page
							) }
						</h4>
						<p>{ text }</p>
					</div>
				) }
			</div>
		</div>
	);
}

export default PdfViewer;
