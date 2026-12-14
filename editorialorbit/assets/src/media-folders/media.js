/**
 * The `wp.media` side (EO-LIB-002, TC-LIB-002d, TC-LIB-002e, TC-LIB-002h): every attachments
 * browser whose collection is a library query gets the folder pane; our filter keys travel as
 * library props (core's `Query.get()` copies props it doesn't know into the request's
 * `query[…]`, which MediaModalFilters reads); uploads carry `eorb_folder` while a folder is
 * open; tiles can be dragged onto a folder; the attachment details get the File details
 * extras and the "Used in N published posts" warning before a permanent delete.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { mount } from '@editorialorbit/ui/wp';
import { FolderPane } from './FolderPane';
import { FileDetails } from './FileDetails';
import {
	filterFromParams,
	filterToProps,
	uploadFolder,
	watchesUploads,
	withUploadFolder,
} from './query';
import { startDrag, clearDrag } from './drag';
import { keepPortalVisible } from './portal';
import { watchUpload } from './duplicates';
import { publishedUsage } from './asset';
import { api } from './store';
import { confirmDialog } from './feedback';

/** Hosts of mounted panes, newest last. */
const hosts = new Set();

const visible = ( element ) =>
	!! element &&
	element.isConnected &&
	( element.offsetParent !== null || element.getClientRects().length > 0 );

/**
 * The pane the user is looking at: the newest one on screen.
 *
 * @return {Object|null} Host.
 */
function activeHost() {
	const list = [ ...hosts ].filter( ( host ) => visible( host.el ) );
	return list.length ? list[ list.length - 1 ] : null;
}

/** Requery every on-screen library that has a filter of ours (after a change in details). */
function refreshFiltered() {
	hosts.forEach( ( host ) => {
		if (
			host.filter.view !== 'all' ||
			host.filter.rights ||
			host.filter.label
		) {
			host.refresh();
		}
	} );
}

/**
 * Stop keys typed in our React trees from reaching Backbone's handlers (the details view's
 * `keydown` selection toggle, the frame's shortcuts).
 *
 * @param {HTMLElement} node Container.
 */
function isolateKeys( node ) {
	node.addEventListener( 'keydown', ( event ) => event.stopPropagation() );
}

/**
 * The host object FolderPane drives, for one attachments browser.
 *
 * @param {Object}      browser `wp.media.view.AttachmentsBrowser`.
 * @param {HTMLElement} el      Pane element.
 * @return {Object} Host.
 */
function browserHost( browser, el ) {
	const media = window.wp.media;
	const library = browser.collection;
	const selection = browser.options.selection;
	const host = {
		el,
		// The library can carry our props from an earlier browser of the same frame state.
		filter: filterFromParams( library.props.toJSON() ),
		apply( filter ) {
			host.filter = filter;
			library.props.set( filterToProps( filter ) );
		},
		selectedIds() {
			return selection
				? selection
						.map( ( model ) => model.id )
						.filter( ( id ) => Number.isInteger( id ) && id > 0 )
				: [];
		},
		onSelection( listener ) {
			if ( ! selection ) {
				return undefined;
			}
			const handler = () => listener( host.selectedIds() );
			selection.on( 'add remove reset', handler );
			return () => selection.off( 'add remove reset', handler );
		},
		hide( ids ) {
			const models = ids
				.map( ( id ) => library.get( id ) )
				.filter( Boolean );
			library.remove( models );
			return () => library.add( models );
		},
		refresh() {
			if ( typeof library._requery === 'function' ) {
				library._requery( true );
			}
		},
		use( existingId, newId ) {
			const fresh = media.model.Attachment.get( newId );
			// The server deleted the new file: take it out of every collection.
			fresh.trigger( 'destroy', fresh, fresh.collection );
			const existing = media.model.Attachment.get( existingId );
			existing.fetch().then( () => {
				library.add( existing, { at: 0 } );
				const grid =
					typeof browser.controller?.isModeActive === 'function' &&
					browser.controller.isModeActive( 'grid' );
				if ( selection && ! grid ) {
					selection.add( existing );
				}
			} );
		},
	};
	return host;
}

/**
 * Put the pane into a browser.
 *
 * @param {Object} browser `wp.media.view.AttachmentsBrowser`.
 * @param {Object} boot    Boot data.
 */
function attachPane( browser, boot ) {
	const media = window.wp.media;
	const library = browser.collection;
	if (
		! library?.props ||
		! library.props.get( 'query' ) ||
		browser._eoPane
	) {
		return;
	}
	const Pane = media.View.extend( {
		tagName: 'aside',
		className: 'eo-mf-pane',
	} );
	const pane = new Pane( { controller: browser.controller } );
	const host = browserHost( browser, pane.el );
	isolateKeys( pane.el );
	const root = mount( pane.el, <FolderPane boot={ boot } host={ host } /> );
	hosts.add( host );
	browser._eoPane = pane;
	browser.$el.addClass( 'eo-mf-has-pane' );
	browser.views.add( pane, { at: 0 } );

	const dispose = pane.dispose;
	pane.dispose = function ( ...args ) {
		hosts.delete( host );
		root?.unmount();
		return dispose.apply( this, args );
	};
}

/**
 * Tiles: draggable onto a folder (with `eorb_manage_library`).
 *
 * @param {Object} media `wp.media`.
 */
function patchTiles( media ) {
	const Library = media.view.Attachment?.Library;
	if ( ! Library ) {
		return;
	}
	const render = Library.prototype.render;
	Library.prototype.render = function ( ...args ) {
		const result = render.apply( this, args );
		if ( this.model?.id && ! this.model.get( 'uploading' ) ) {
			this.el.setAttribute( 'draggable', 'true' );
			if ( ! this._eoDrag ) {
				this._eoDrag = true;
				this.el.addEventListener( 'dragstart', ( event ) => {
					const selection = this.options.selection;
					const ids =
						selection && selection.get( this.model.id )
							? selection.map( ( model ) => model.id )
							: [ this.model.id ];
					startDrag( event, ids );
				} );
				this.el.addEventListener( 'dragend', clearDrag );
			}
		}
		return result;
	};
}

/**
 * Library queries: keep showing new uploads in a folder view (core stops watching the
 * upload queue once a query has args it doesn't know).
 *
 * @param {Object} media `wp.media`.
 */
function patchQuery( media ) {
	const Query = media.model.Query;
	if ( ! Query ) {
		return;
	}
	const initialize = Query.prototype.initialize;
	Query.prototype.initialize = function ( ...args ) {
		initialize.apply( this, args );
		if ( window.wp.Uploader?.queue && watchesUploads( this.args || {} ) ) {
			this.observe( window.wp.Uploader.queue );
		}
	};
}

/**
 * Uploads: file them in the open folder, then check for a duplicate (EO-LIB-006).
 */
function patchUploader() {
	const Uploader = window.wp.Uploader;
	if ( ! Uploader?.prototype ) {
		return;
	}
	const init = Uploader.prototype.init;
	Uploader.prototype.init = function ( ...args ) {
		const result = init.apply( this, args );
		this.uploader?.bind?.( 'BeforeUpload', ( up ) => {
			const params = { ...( up.settings.multipart_params || {} ) };
			const host = activeHost();
			const folder = host ? uploadFolder( host.filter ) : 0;
			if ( folder ) {
				params.eorb_folder = folder;
			} else {
				delete params.eorb_folder;
			}
			if ( typeof up.setOption === 'function' ) {
				up.setOption( 'multipart_params', params );
			} else {
				up.settings.multipart_params = params;
			}
		} );
		return result;
	};

	Uploader.queue?.on?.( 'change:uploading', ( model ) => {
		if ( ! model.get( 'uploading' ) && model.id ) {
			watchUpload( model.id );
		}
	} );
}

/**
 * WordPress 7.1+ uploads from the browser through `POST /wp/v2/media`: add the open folder
 * to that request (R979). Older versions go through plupload (patchUploader()).
 */
function patchRestUploads() {
	const apiFetch = window.wp?.apiFetch;
	if ( typeof apiFetch?.use !== 'function' || apiFetch._eoFolders ) {
		return;
	}
	apiFetch._eoFolders = true;
	apiFetch.use( ( options, next ) => {
		const host = activeHost();
		const folder = host ? uploadFolder( host.filter ) : 0;
		return next( withUploadFolder( options, folder ) );
	} );
}

/**
 * Attachment details: the File details extras and the delete warning.
 *
 * @param {Object} media `wp.media`.
 * @param {Object} boot  Boot data.
 */
function patchDetails( media, boot ) {
	const Details = media.view.Attachment?.Details;
	if ( ! Details ) {
		return;
	}
	const render = Details.prototype.render;
	Details.prototype.render = function ( ...args ) {
		const result = render.apply( this, args );
		try {
			const id = this.model?.id;
			if ( id && ! this.model.get( 'uploading' ) ) {
				if ( ! this._eoDetails || this._eoDetails.id !== id ) {
					this._eoDetails?.root?.unmount();
					const node = document.createElement( 'div' );
					node.className = 'eo-mf-details-host';
					isolateKeys( node );
					this._eoDetails = {
						id,
						node,
						root: mount(
							node,
							<FileDetails
								id={ id }
								boot={ boot }
								onChange={ refreshFiltered }
							/>
						),
					};
				}
				const info = this.el.querySelector( '.attachment-info' );
				const target =
					info && info.querySelector( '.settings' ) ? info : this.el;
				if ( this._eoDetails.node.parentNode !== target ) {
					target.appendChild( this._eoDetails.node );
				}
			}
		} catch {
			// Core's details stay usable without ours.
		}
		return result;
	};

	const dispose = Details.prototype.dispose;
	Details.prototype.dispose = function ( ...args ) {
		this._eoDetails?.root?.unmount();
		this._eoDetails = null;
		return dispose.apply( this, args );
	};

	// EO-LIB-007, TC-LIB-007c: warn before deleting a file published posts still use.
	const remove = Details.prototype.deleteAttachment;
	if ( typeof remove !== 'function' ) {
		return;
	}
	Details.prototype.deleteAttachment = function ( event ) {
		event?.preventDefault?.();
		const view = this;
		const model = this.model;
		const passthrough = { preventDefault() {} };
		api( `/assets/${ model.id }` )
			.then( publishedUsage, () => 0 )
			.then( async ( published ) => {
				if ( ! published ) {
					remove.call( view, passthrough );
					return;
				}
				const ok = await confirmDialog( {
					title: sprintf(
						/* translators: %d: number of published posts. */
						_n(
							'Used in %d published post. Delete anyway?',
							'Used in %d published posts. Delete anyway?',
							published,
							'editorialorbit'
						),
						published
					),
					description: __(
						'Those posts will show a broken image or link. Archive the file instead to keep it working there.',
						'editorialorbit'
					),
					confirmLabel: __( 'Delete permanently', 'editorialorbit' ),
					tone: 'danger',
				} );
				if ( ! ok ) {
					return;
				}
				view.getFocusableElements?.();
				model.destroy( {
					wait: true,
					error() {
						// eslint-disable-next-line no-alert -- core's own message and behaviour.
						window.alert(
							window._wpMediaViewsL10n?.errorDeleting ||
								__(
									'Couldn’t delete the file.',
									'editorialorbit'
								)
						);
					},
				} );
				view.moveFocus?.();
			} );
	};
}

/**
 * Patch `wp.media`. Safe to call once; does nothing without the media scripts.
 *
 * @param {Object} boot Boot data.
 * @return {boolean} Patched.
 */
export function patchMedia( boot ) {
	const media = window.wp?.media;
	if ( ! media?.view?.AttachmentsBrowser || media._eoFolders ) {
		return false;
	}
	media._eoFolders = true;

	const Browser = media.view.AttachmentsBrowser;
	const initialize = Browser.prototype.initialize;
	Browser.prototype.initialize = function ( ...args ) {
		const result = initialize.apply( this, args );
		try {
			attachPane( this, boot );
		} catch {
			// The browser works without the pane.
		}
		return result;
	};

	if ( boot.canManage ) {
		patchTiles( media );
	}
	patchQuery( media );
	patchUploader();
	patchRestUploads();
	patchDetails( media, boot );
	// WordPress keeps the rule on the modal's FocusManager.
	keepPortalVisible( media.view.FocusManager );
	return true;
}
