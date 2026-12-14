/**
 * BoardCard (components/board.md part 2): the shell of a task card on the Board. Ref,
 * campaign, title (up to three lines), current step and who, due date (red with "!"
 * when overdue) and any extra row the screen adds (site icons). The column already
 * says the status, so a full card carries no status pill; `compact` shows only the
 * title, a status dot and the due date.
 *
 * It only draws the card: Board wraps it in the element that opens, drags and moves
 * the task. The plugin's TaskCard composes it.
 */
import { forwardRef } from 'react';
import type { CSSProperties, HTMLAttributes, ReactNode } from 'react';
import {
	Avatar,
	IconAlert,
	StatusPill,
	iconDefaults,
	useDateAdapter,
	useMessages,
} from '@editorialorbit/ui';
import { formatYmd } from '../../components/DatePicker/dates';
import { cx } from '../../internal/cx';

export interface BoardCardProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'title' > {
	title: ReactNode;
	/** The task's ref ID ("TSK-123"), in mono. */
	reference?: string;
	/** Campaign name and colour (a palette name or hex) as a small square. */
	campaign?: { name: string; color?: string };
	/** Current step and who: "Review · Priya". */
	hint?: ReactNode;
	assignee?: { id?: number | string; name: string };
	/** `YYYY-MM-DD` (site date), shown short ("10 Nov"). */
	due?: string;
	overdue?: boolean;
	/** `compact` cards show the status dot. */
	status?: string;
	/** Title, status dot and due only. */
	compact?: boolean;
	/** An extra row at the bottom (site icons). */
	children?: ReactNode;
	/** Appended to `eo-board-card`; the ref is forwarded to the root. */
	className?: string;
}

const PALETTE = [
	'violet',
	'blue',
	'sky',
	'rose',
	'red',
	'green',
	'amber',
	'slate',
];

export const BoardCard = forwardRef< HTMLDivElement, BoardCardProps >(
	function BoardCard(
		{
			title,
			reference,
			campaign,
			hint,
			assignee,
			due,
			overdue = false,
			status,
			compact = false,
			children,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const adapter = useDateAdapter();
		const dueText = due
			? formatYmd( due.slice( 0, 10 ), adapter.locale, {
					day: 'numeric',
					month: 'short',
			  } )
			: undefined;
		const campaignColor =
			campaign?.color && PALETTE.includes( campaign.color )
				? `var(--eo-color-campaign-${ campaign.color })`
				: campaign?.color;
		const dueNode = dueText && (
			<span
				className={ cx(
					'eo-board-card__due',
					overdue && 'eo-board-card__due--overdue'
				) }
			>
				{ overdue && (
					<IconAlert
						{ ...iconDefaults }
						size={ 12 }
						aria-hidden={ false }
						aria-label={ messages.flagOverdue }
						role="img"
					/>
				) }
				{ dueText }
			</span>
		);
		return (
			<div
				ref={ ref }
				className={ cx(
					'eo-board-card',
					compact && 'eo-board-card--compact',
					className
				) }
				{ ...rest }
			>
				{ ! compact && ( reference || campaign ) && (
					<span className="eo-board-card__top">
						{ campaign && (
							<span className="eo-board-card__campaign">
								<span
									className="eo-board-card__square"
									aria-hidden="true"
									style={
										{
											'--eo-board-campaign':
												campaignColor,
										} as CSSProperties
									}
								/>
								{ campaign.name }
							</span>
						) }
						{ reference && (
							<span className="eo-board-card__ref">
								{ reference }
							</span>
						) }
					</span>
				) }
				<span className="eo-board-card__title-row">
					{ compact && status && (
						<StatusPill status={ status } variant="dot" />
					) }
					<span className="eo-board-card__title">{ title }</span>
				</span>
				{ ! compact && ( hint || assignee || dueNode ) && (
					<span className="eo-board-card__foot">
						<span className="eo-board-card__hint">
							{ assignee && (
								<Avatar
									name={ assignee.name }
									id={ assignee.id }
									size="xs"
									decorative={ !! hint }
								/>
							) }
							{ hint && <span>{ hint }</span> }
						</span>
						{ dueNode }
					</span>
				) }
				{ compact && dueNode }
				{ ! compact && children }
			</div>
		);
	}
);
