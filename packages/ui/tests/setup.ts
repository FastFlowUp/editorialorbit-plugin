import '@testing-library/jest-dom';

// jsdom has no CSS.supports(); Ariakit's dialog checks scrollbar-gutter support with it.
if (
	typeof window !== 'undefined' &&
	typeof window.CSS?.supports !== 'function'
) {
	Object.defineProperty( window, 'CSS', {
		configurable: true,
		value: { ...( window.CSS ?? {} ), supports: () => false },
	} );
}
