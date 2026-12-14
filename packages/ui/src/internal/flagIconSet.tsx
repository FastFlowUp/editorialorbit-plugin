/**
 * The Lucide icon of a flag pill (tokens.md §2.2), as a factory over a set of icons.
 *
 * The core (StatusPill) passes the icons it bundles (internal/FlagIcon.tsx); the lazy
 * calendar and timeline chunks pass the ones the core exposes on `editorialOrbit.ui`
 * (views/Calendar/flagIcon.ts). This module imports no icons itself: importing
 * `../icons` from a lazy chunk would bundle every icon Orbit UI uses into it, because
 * the plugin build marks exports used across all entries (usedExports: 'global').
 */
import type { OrbitIcon, OrbitIconProps } from '../icons';
import type { FlagSlug } from '../tokens';

/** Which icon each flag draws (R960); the names are exports of `../icons`. */
export const FLAG_ICON_NAMES = {
	overdue: 'IconAlert',
	'at-risk': 'IconFlag',
	'off-track': 'IconFlag',
	'not-scheduled': 'IconNotScheduled',
	'changed-on-site': 'IconDrift',
	'couldnt-publish': 'IconRetry',
	expired: 'IconError',
	ai: 'IconAI',
} as const satisfies Record< FlagSlug, string >;

export type FlagIconName = ( typeof FLAG_ICON_NAMES )[ FlagSlug ];

export interface FlagIconProps {
	slug: FlagSlug;
	size?: number;
	className?: string;
}

/**
 * A FlagIcon component drawing from the given icons. `aria-hidden` (in the defaults):
 * the flag's word carries the meaning.
 *
 * @param icons    The icons, by their `../icons` export name.
 * @param defaults Orbit UI's default icon props (`iconDefaults`).
 */
export function makeFlagIcon(
	icons: Record< FlagIconName, OrbitIcon >,
	defaults: Partial< OrbitIconProps >
) {
	return function FlagIcon( { slug, size = 12, className }: FlagIconProps ) {
		const Icon = icons[ FLAG_ICON_NAMES[ slug ] ];
		return (
			<Icon
				{ ...defaults }
				size={ size }
				strokeWidth={ 2.25 }
				className={ className }
			/>
		);
	};
}
