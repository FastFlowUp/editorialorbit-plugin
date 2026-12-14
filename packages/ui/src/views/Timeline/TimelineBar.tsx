/**
 * TimelineBar (components/timeline.md parts 3 and 4): what a row's bar shows. A campaign
 * shows its name and health (word and glyph, never colour alone); a task its 7px status
 * dot and title; a collapsed campaign the number of rows folded into it. A milestone is
 * a diamond with no text (its name is the bar's label).
 *
 * It only draws the content: Timeline wraps it in the button or link that opens, drags
 * and resizes the row.
 */
import { forwardRef } from 'react';
import type { HTMLAttributes } from 'react';
import { StatusPill } from '@editorialorbit/ui';
import type { FlagSlug, HealthSlug } from '@editorialorbit/ui';
import { cx } from '../../internal/cx';

export interface TimelineRowData {
	id: string;
	label: string;
	kind: 'campaign' | 'task' | 'milestone';
	/** `YYYY-MM-DD` (site dates). A milestone uses `start` (or `end`). */
	start?: string;
	end?: string;
	/** Campaign colour name (`violet` …), hex or CSS colour: the bar's tint (a milestone's diamond). */
	color?: string;
	/** Task status slug (or a custom one with `statusColor` and `statusLabel`). */
	status?: string;
	statusColor?: string;
	statusLabel?: string;
	/** A campaign's health: On track, At risk or Off track (word and glyph). */
	health?: HealthSlug;
	/** A task's flag: `overdue`, `not-scheduled` … */
	flag?: FlagSlug;
	/** The campaign or task page: the bar becomes a link. */
	href?: string;
	/** `false` when this person can't change the dates: no handles, `aria-readonly`. */
	editable?: boolean;
	/** A warning shown as an amber "!" (dates outside the parent are found automatically). */
	warning?: string;
	children?: TimelineRowData[];
}

export interface TimelineBarProps extends HTMLAttributes< HTMLSpanElement > {
	row: TimelineRowData;
	/** Rows folded into a collapsed campaign. */
	count?: number;
	/** Appended to `eo-timeline-bar`; the ref is forwarded to the `span`. */
	className?: string;
}

export const TimelineBar = forwardRef< HTMLSpanElement, TimelineBarProps >(
	function TimelineBar( { row, count, className, ...rest }, ref ) {
		return (
			<span
				ref={ ref }
				className={ cx(
					'eo-timeline-bar',
					`eo-timeline-bar--${ row.kind }`,
					className
				) }
				{ ...rest }
			>
				{ row.kind === 'task' && row.status && (
					<StatusPill
						status={ row.status }
						color={ row.statusColor }
						label={ row.statusLabel }
						variant="dot"
						className="eo-timeline-bar__dot"
					/>
				) }
				{ row.kind !== 'milestone' && (
					<span className="eo-timeline-bar__title">
						{ row.label }
					</span>
				) }
				{ !! count && (
					<span className="eo-timeline-bar__count" aria-hidden="true">
						{ count }
					</span>
				) }
				{ row.health && row.kind === 'campaign' && (
					<StatusPill
						status={ row.health }
						variant="health"
						size="sm"
						className="eo-timeline-bar__flag"
					/>
				) }
				{ row.flag && row.kind === 'task' && (
					<StatusPill
						flag={ row.flag }
						size="sm"
						className="eo-timeline-bar__flag"
					/>
				) }
			</span>
		);
	}
);
