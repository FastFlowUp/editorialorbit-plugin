/**
 * CalendarChip (components/calendar.md part 3): what a task looks like on a day. A 7px
 * status dot (its word is the dot's name, principles 1.4.1), the title up to three
 * lines, an optional flag icon and the campaign colour as a thin bar. `density="dot"`
 * keeps only the dot for the network calendar's site rows (the title stays readable to
 * screen readers).
 *
 * It only draws the chip: Calendar wraps it in the link or button that opens, drags
 * and moves the task.
 */
import { forwardRef } from 'react';
import type { CSSProperties, HTMLAttributes } from 'react';
import {
	StatusPill,
	campaignColors,
	flagStyle,
	useMessages,
} from '@editorialorbit/ui';
import type { FlagSlug, OrbitMessages } from '@editorialorbit/ui';
import { cx } from '../../internal/cx';
import { FlagIcon } from './flagIcon';

export interface CalendarEvent {
	id: string;
	/** `YYYY-MM-DD` (site date), `YYYY-MM-DDTHH:mm` (site wall time) or an ISO instant. */
	date: string;
	title: string;
	/** A built-in status slug (or a custom one with `statusColor` and `statusLabel`). */
	status: string;
	statusColor?: string;
	statusLabel?: string;
	flag?: FlagSlug;
	/** A campaign colour name (`violet` …) or hex. */
	campaignColor?: string;
	/** The task page: the chip becomes a link. */
	href?: string;
	/** `false` when this person can't move the task: no drag, no "Move to…". */
	movable?: boolean;
	/**
	 * Week view: `HH:mm` on the site's clock places the chip in that hour; `''` puts it in
	 * the "All day" row. When left out, the time comes from `date` (a wall time or an
	 * instant has one, a plain `YYYY-MM-DD` is all day).
	 */
	time?: string;
}

export interface CalendarChipProps extends HTMLAttributes< HTMLSpanElement > {
	event: CalendarEvent;
	/** `full`: dot, title and flag; `dot`: the dot only (network calendar sites). */
	density?: 'full' | 'dot';
	/** Appended to `eo-calendar-chip`; the ref is forwarded to the `span`. */
	className?: string;
}

/** The word for each flag (also the Timeline bar's name). */
export const FLAG_WORDS: Record< FlagSlug, keyof OrbitMessages > = {
	overdue: 'flagOverdue',
	'at-risk': 'flagAtRisk',
	'off-track': 'flagOffTrack',
	'not-scheduled': 'flagNotScheduled',
	'changed-on-site': 'flagChangedOnSite',
	'couldnt-publish': 'flagCouldntPublish',
	expired: 'flagExpired',
	ai: 'flagAi',
};

/** The campaign bar colour: a palette name through its token, or a hex as given. */
export function campaignColor( value: string | undefined ): string | undefined {
	if ( ! value ) {
		return undefined;
	}
	return campaignColors.some( ( color ) => color.name === value )
		? `var(--eo-color-campaign-${ value })`
		: value;
}

export const CalendarChip = forwardRef< HTMLSpanElement, CalendarChipProps >(
	function CalendarChip(
		{ event, density = 'full', className, style, ...rest },
		ref
	) {
		const messages = useMessages();
		const flag = event.flag ? flagStyle( event.flag ) : undefined;
		const bar = campaignColor( event.campaignColor );
		return (
			<span
				ref={ ref }
				className={ cx(
					'eo-calendar-chip',
					`eo-calendar-chip--${ density }`,
					!! bar && 'eo-calendar-chip--campaign',
					className
				) }
				style={
					bar
						? ( {
								...style,
								'--eo-calendar-campaign': bar,
						  } as CSSProperties )
						: style
				}
				{ ...rest }
			>
				<StatusPill
					status={ event.status }
					color={ event.statusColor }
					label={ event.statusLabel }
					variant="dot"
					className="eo-calendar-chip__dot"
				/>
				<span
					className={
						density === 'dot'
							? 'eo-visually-hidden'
							: 'eo-calendar-chip__title'
					}
				>
					{ event.title }
				</span>
				{ flag && (
					<span
						className="eo-calendar-chip__flag"
						role="img"
						aria-label={ messages[ FLAG_WORDS[ flag.slug ] ] }
						style={
							{
								'--eo-calendar-flag': `var(--eo-color-flag-${ flag.slug }-glyph)`,
							} as CSSProperties
						}
					>
						<FlagIcon slug={ flag.slug } />
					</span>
				) }
			</span>
		);
	}
);
