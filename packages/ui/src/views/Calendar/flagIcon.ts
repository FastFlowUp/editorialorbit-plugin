/**
 * CalendarChip's flag icon (R960). The icons come from the core (`editorialOrbit.ui`
 * in the plugin build), not from `../../icons`, so the lazy calendar and timeline
 * chunks don't each bundle a copy of every Orbit UI icon (design-system.md §5 budgets).
 */
import {
	IconAI,
	IconAlert,
	IconDrift,
	IconError,
	IconFlag,
	IconNotScheduled,
	IconRetry,
	iconDefaults,
} from '@editorialorbit/ui';
import { makeFlagIcon } from '../../internal/flagIconSet';

export const FlagIcon = makeFlagIcon(
	{
		IconAI,
		IconAlert,
		IconDrift,
		IconError,
		IconFlag,
		IconNotScheduled,
		IconRetry,
	},
	iconDefaults
);
