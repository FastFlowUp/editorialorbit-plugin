/**
 * axe-core settings shared by Storybook's a11y addon and `npm run test:a11y`
 * (EO-DS-003, TC-DS-003): WCAG 2.2 A and AA, colour contrast on.
 */
export const AXE_TAGS = [
	'wcag2a',
	'wcag2aa',
	'wcag21a',
	'wcag21aa',
	'wcag22aa',
];

/** Rules switched on explicitly, whatever their tags. */
export const AXE_RULES: Record< string, { enabled: boolean } > = {
	'color-contrast': { enabled: true },
	'target-size': { enabled: true },
	// Best-practice rules the M9 UI review found on our screens (moderate): kept on so a
	// component never again nests a banner landmark or skips a heading level.
	'landmark-banner-is-top-level': { enabled: true },
	'heading-order': { enabled: true },
	// WCAG 2.5.3 Label in Name (wcag21a, which AXE_TAGS missed until R964): named here too,
	// so a widget's aria-label always holds its visible text (Calendar days, Timeline bars).
	'label-content-name-mismatch': { enabled: true },
	// A best-practice rule: no h1 left empty while a skeleton stands in for the title.
	'empty-heading': { enabled: true },
};
