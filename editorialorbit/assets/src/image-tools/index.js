/**
 * Image panels in the media modal and the Media Library (SCR-IMG-03, SCR-IMG-05; M3-T55, M3-T57).
 *
 * Adds a container under WordPress's attachment details and mounts the panels there. Other
 * screens (File details, the task's Files panel) call
 * `window.editorialOrbit.imageTools.mount( element, attachmentId )`.
 */
import { mount as mountOrbit } from '@editorialorbit/ui/wp';
import { apiFromBoot } from '../common/api';
import ImageTools from './ImageTools';
import './image-tools.scss';

const mounted = new WeakMap();

/**
 * Mount the panels for one attachment into an element (replacing what was there).
 *
 * @param {HTMLElement} element      Container.
 * @param {number}      attachmentId Attachment ID.
 * @return {Function} Unmount.
 */
export function mount( element, attachmentId ) {
	if ( ! element || ! attachmentId ) {
		return () => {};
	}
	mounted.get( element )?.unmount();
	const root = mountOrbit(
		element,
		<ImageTools id={ Number( attachmentId ) } api={ apiFromBoot() } />
	);
	mounted.set( element, root );
	return () => {
		root?.unmount();
		mounted.delete( element );
	};
}

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.imageTools = { mount };

/**
 * Extend the attachment details views of the media modal and the Media Library grid.
 */
function extendMediaViews() {
	const media = window.wp?.media;
	if ( ! media?.view?.Attachment?.Details ) {
		return;
	}
	const extend = ( View ) => {
		if ( ! View || View.prototype.eorbImageTools ) {
			return;
		}
		const render = View.prototype.render;
		View.prototype.eorbImageTools = true;
		View.prototype.render = function () {
			render.apply( this, arguments );
			const model = this.model;
			if ( ! model || model.get( 'type' ) !== 'image' ) {
				return this;
			}
			let slot = this.el.querySelector( '.eo-img-tools-slot' );
			if ( ! slot ) {
				slot = document.createElement( 'div' );
				slot.className = 'eo-img-tools-slot';
				(
					this.el.querySelector( '.attachment-info' ) || this.el
				).appendChild( slot );
			}
			mount( slot, model.get( 'id' ) );
			return this;
		};
	};
	extend( media.view.Attachment.Details );
	extend( media.view.Attachment.Details.TwoColumn );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', extendMediaViews );
} else {
	extendMediaViews();
}
