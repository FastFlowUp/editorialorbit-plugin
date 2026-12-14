/**
 * Screen-reader announcements (README §8 "Announcements").
 *
 * In WordPress `mount()` passes `wp.a11y.speak`. Outside WordPress Orbit UI uses its own
 * pair of visually hidden live regions inside the portal root.
 */

export type Politeness = 'polite' | 'assertive';

export type Announce = ( message: string, politeness?: Politeness ) => void;

/**
 * Creates an announcer that writes into two live regions inside `container`.
 */
export function createLiveRegionAnnouncer( container: HTMLElement ): Announce {
	const regions: Partial< Record< Politeness, HTMLElement > > = {};

	const regionFor = ( politeness: Politeness ): HTMLElement => {
		const existing = regions[ politeness ];
		if ( existing && existing.isConnected ) {
			return existing;
		}
		const doc = container.ownerDocument;
		const region = doc.createElement( 'div' );
		region.className = 'eo-visually-hidden';
		region.setAttribute( 'data-eo-live', politeness );
		region.setAttribute( 'aria-live', politeness );
		region.setAttribute( 'aria-atomic', 'true' );
		region.setAttribute(
			'role',
			politeness === 'assertive' ? 'alert' : 'status'
		);
		container.appendChild( region );
		regions[ politeness ] = region;
		return region;
	};

	return ( message, politeness = 'polite' ) => {
		const region = regionFor( politeness );
		// Clear first so the same message twice is announced twice.
		region.textContent = '';
		const view = container.ownerDocument.defaultView;
		const write = () => {
			region.textContent = message;
		};
		if ( view ) {
			view.setTimeout( write, 50 );
		} else {
			write();
		}
	};
}
