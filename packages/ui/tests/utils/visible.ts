/**
 * jsdom has no layout, so `getClientRects()` is empty and Ariakit treats every element
 * as invisible (it then focuses the menu or list instead of its first item). Call this
 * in a suite's `beforeAll` to make connected elements count as visible.
 */
export function mockVisibleLayout(): () => void {
	const original = Element.prototype.getClientRects;
	const scroll = Element.prototype.scrollIntoView;
	// jsdom has no scrolling either.
	Element.prototype.scrollIntoView = function scrollIntoView() {};
	Element.prototype.getClientRects = function getClientRects(
		this: Element
	) {
		if ( ! this.isConnected || this.closest( '[hidden]' ) ) {
			return original.call( this );
		}
		const rect = {
			x: 0,
			y: 0,
			top: 0,
			left: 0,
			bottom: 20,
			right: 100,
			width: 100,
			height: 20,
		};
		return Object.assign( [ rect ], {
			item: () => rect,
		} ) as unknown as DOMRectList;
	};
	return () => {
		Element.prototype.getClientRects = original;
		Element.prototype.scrollIntoView = scroll;
	};
}
