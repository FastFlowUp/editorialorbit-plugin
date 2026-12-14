/**
 * Play helpers for stories whose state is an open floating surface (Menu, Select,
 * Combobox, DatePicker …): open it the way a keyboard user does, then wait until the
 * surface has entered, so screenshots don't depend on timers.
 */
const wait = () => new Promise( ( resolve ) => setTimeout( resolve, 20 ) );

export async function waitForSurface( selector: string ): Promise< void > {
	for ( let tries = 0; tries < 50; tries++ ) {
		const surface = document.querySelector( `.eo-portal ${ selector }` );
		if ( surface && ! surface.hasAttribute( 'data-leave' ) ) {
			// One more tick for Floating UI to place it.
			await wait();
			return;
		}
		await wait();
	}
}

/** Focuses `trigger` inside the story and presses a key on it (default `ArrowDown`). */
export const openWith =
	( trigger: string, surface: string, key = 'ArrowDown' ) =>
	async ( { canvasElement }: { canvasElement: HTMLElement } ) => {
		const element = canvasElement.querySelector< HTMLElement >( trigger );
		if ( ! element ) {
			return;
		}
		element.focus();
		element.dispatchEvent(
			new KeyboardEvent( 'keydown', { key, bubbles: true } )
		);
		await waitForSurface( surface );
	};

/** Clicks `trigger` inside the story. */
export const openByClick =
	( trigger: string, surface: string ) =>
	async ( { canvasElement }: { canvasElement: HTMLElement } ) => {
		canvasElement.querySelector< HTMLElement >( trigger )?.click();
		await waitForSurface( surface );
	};
