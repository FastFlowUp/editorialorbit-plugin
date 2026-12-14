/**
 * The Lucide icon of a flag pill (tokens.md §2.2): StatusPill draws it instead of the
 * token's text glyph, so no symbol stands in for an icon (R960). The core's copy, with
 * the icons the core bundles; CalendarChip uses views/Calendar/flagIcon.ts.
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
} from '../icons';
import { makeFlagIcon } from './flagIconSet';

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
