/**
 * Expired images in the EditorialOrbit editor (EO-LIB-005 AC3, EO-LIB-010, TC-LIB-010):
 * every image whose Library rights expired gets a red "Expired" badge above it and a red
 * outline. Decorations only; the doc and what the front end serves don't change (LIB rule 6).
 *
 *   setExpiredImages( editor, { 12: '2026-11-30' } );   // attachment ID => expiry date
 *
 * The expiry dates come from the Library (`eorb_expiry` on the attachment JSON, media.js);
 * with the Library off there are none and nothing is drawn.
 */
import { Extension } from '@tiptap/core';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';
import { __ } from '@wordpress/i18n';
import { expiredWarning } from '../common/expiry';

export const expiredImagesKey = new PluginKey( 'eoExpiredImages' );

/**
 * Attachment IDs of the images in a doc.
 *
 * @param {Object} doc ProseMirror doc (or its JSON).
 * @return {number[]} Unique IDs, in doc order.
 */
export function imageIds( doc ) {
	const ids = [];
	const add = ( id ) => {
		const value = Number( id );
		if (
			Number.isInteger( value ) &&
			value > 0 &&
			! ids.includes( value )
		) {
			ids.push( value );
		}
	};
	if ( typeof doc?.descendants === 'function' ) {
		doc.descendants( ( node ) => {
			if ( node.type.name === 'image' ) {
				add( node.attrs.id );
			}
		} );
		return ids;
	}
	const walk = ( node ) => {
		if ( node?.type === 'image' ) {
			add( node.attrs?.id );
		}
		( node?.content || [] ).forEach( walk );
	};
	walk( doc );
	return ids;
}

/**
 * The badge drawn above an expired image.
 *
 * @param {string} date Expiry date, `YYYY-MM-DD`.
 * @return {HTMLElement} Badge.
 */
function badge( date ) {
	const element = document.createElement( 'span' );
	element.className = 'eo-editor__expired';
	element.contentEditable = 'false';
	element.setAttribute( 'data-eo-expired', date );
	element.title = expiredWarning( date );
	element.textContent = __( 'Expired', 'editorialorbit' );
	return element;
}

/**
 * Decorations for the expired images of a doc.
 *
 * @param {Object}                 doc     ProseMirror doc.
 * @param {Object<number, string>} expired Attachment ID => expiry date.
 * @return {DecorationSet} Decorations.
 */
export function expiredDecorations( doc, expired ) {
	if ( ! expired || ! Object.keys( expired ).length ) {
		return DecorationSet.empty;
	}
	const decorations = [];
	doc.descendants( ( node, pos ) => {
		if ( node.type.name !== 'image' ) {
			return true;
		}
		const date = expired[ Number( node.attrs.id ) ];
		if ( date ) {
			decorations.push(
				Decoration.widget( pos, () => badge( date ), {
					side: -1,
					key: `eo-expired-${ node.attrs.id }-${ date }`,
					ignoreSelection: true,
				} ),
				Decoration.node( pos, pos + node.nodeSize, {
					class: 'is-expired',
				} )
			);
		}
		return false;
	} );
	return DecorationSet.create( doc, decorations );
}

/**
 * The expired images, kept in plugin state and redrawn on every change of the doc.
 */
export const ExpiredImages = Extension.create( {
	name: 'eoExpiredImages',
	addProseMirrorPlugins() {
		return [
			new Plugin( {
				key: expiredImagesKey,
				state: {
					init: () => ( { expired: {}, set: DecorationSet.empty } ),
					apply( tr, value, oldState, newState ) {
						const change = tr.getMeta( expiredImagesKey );
						if ( ! change && ! tr.docChanged ) {
							return value;
						}
						const expired = change || value.expired;
						return {
							expired,
							set: expiredDecorations( newState.doc, expired ),
						};
					},
				},
				props: {
					decorations( state ) {
						return expiredImagesKey.getState( state )?.set;
					},
				},
			} ),
		];
	},
} );

/**
 * Set which images are expired.
 *
 * @param {Object}                 editor  Tiptap editor.
 * @param {Object<number, string>} expired Attachment ID => expiry date.
 */
export function setExpiredImages( editor, expired ) {
	if ( ! editor || editor.isDestroyed ) {
		return;
	}
	editor.view.dispatch(
		editor.state.tr
			.setMeta( expiredImagesKey, { ...( expired || {} ) } )
			.setMeta( 'addToHistory', false )
	);
}
