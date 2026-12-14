/**
 * BoardColumn (components/board.md parts 1, 3 and 4): one column of the Board. A
 * `section` with its heading (the title, usually a StatusPill, and the count in tabular
 * figures), a `ul` of cards on the tray background and an optional footer ("+ Add
 * task"). `collapsed` turns it into a 48px strip whose button expands it ("Expand
 * Published, 12 tasks"). Board renders it; screens can use it for custom layouts.
 */
import { forwardRef, useId } from 'react';
import type { CSSProperties, HTMLAttributes, ReactNode } from 'react';
import {
	IconButton,
	IconMore,
	Menu,
	formatMessage,
	useMessages,
} from '@editorialorbit/ui';
import type { MenuEntry } from '@editorialorbit/ui';
import { cx } from '../../internal/cx';

export interface BoardColumnProps
	extends Omit< HTMLAttributes< HTMLElement >, 'title' > {
	title: ReactNode;
	/** The name in words: the collapsed strip shows it vertically (a pill can't turn). */
	label?: string;
	count?: number;
	collapsed?: boolean;
	/** The collapsed strip's button. */
	onExpand?: () => void;
	/** The header's ⋯ menu. */
	menu?: MenuEntry[];
	/** Under the cards: "+ Add task". */
	footer?: ReactNode;
	busy?: boolean;
	/** No cards: one line "No tasks". */
	empty?: boolean;
	/** A card is over it (accent tint). */
	target?: boolean;
	/** A card is moving and this column refuses it (not-allowed cursor). */
	refusing?: boolean;
	/** Why it refuses, shown while a card moves ("Needs approval"). */
	refusedHint?: string;
	/**
	 * The column's colour (a CSS colour, usually its status dot token): tints the tray and
	 * the count, so each status reads at a glance (R862). The words still say the status.
	 */
	accent?: string;
	/** `li` items: cards and the drop indicator. */
	children?: ReactNode;
	/** Appended to `eo-board-column`; the ref is forwarded to the `section`. */
	className?: string;
}

export const BoardColumn = forwardRef< HTMLElement, BoardColumnProps >(
	function BoardColumn(
		{
			title,
			label,
			count = 0,
			collapsed = false,
			onExpand,
			menu,
			footer,
			busy = false,
			empty = false,
			target = false,
			refusing = false,
			refusedHint,
			accent,
			children,
			className,
			style,
			...rest
		},
		ref
	) {
		const tone = accent
			? ( {
					...style,
					'--eo-board-accent': accent,
			  } as CSSProperties )
			: style;
		const messages = useMessages();
		const headingId = useId();
		const countText =
			count === 1
				? messages.taskCountOne
				: formatMessage( messages.taskCount, { count } );

		if ( collapsed ) {
			const strip = (
				<>
					<span className="eo-visually-hidden">
						{ messages.expand }
					</span>
					<span className="eo-board-column__strip-title">
						{ label ?? title }
					</span>
					<span className="eo-visually-hidden">, { countText }</span>
					<span className="eo-board-column__count" aria-hidden="true">
						{ count }
					</span>
				</>
			);
			return (
				<section
					ref={ ref }
					aria-labelledby={ headingId }
					className={ cx(
						'eo-board-column',
						'eo-board-column--collapsed',
						accent && 'eo-board-column--toned',
						className
					) }
					style={ tone }
					{ ...rest }
				>
					<h3 id={ headingId } className="eo-board-column__heading">
						{ onExpand ? (
							<button
								type="button"
								className="eo-board-column__strip"
								onClick={ onExpand }
							>
								{ strip }
							</button>
						) : (
							<span className="eo-board-column__strip">
								{ strip }
							</span>
						) }
					</h3>
				</section>
			);
		}

		return (
			<section
				ref={ ref }
				aria-labelledby={ headingId }
				className={ cx(
					'eo-board-column',
					target && 'eo-board-column--target',
					refusing && 'eo-board-column--refusing',
					accent && 'eo-board-column--toned',
					className
				) }
				style={ tone }
				{ ...rest }
			>
				<div className="eo-board-column__header">
					<h3 id={ headingId } className="eo-board-column__heading">
						<span className="eo-board-column__title">
							{ title }
						</span>
						<span className="eo-visually-hidden">
							, { countText }
						</span>
						<span
							className="eo-board-column__count"
							aria-hidden="true"
						>
							{ count }
						</span>
					</h3>
					{ menu && menu.length > 0 && (
						<Menu
							placement="bottom-end"
							trigger={
								<IconButton
									icon={ IconMore }
									label={ messages.moreActions }
									size="sm"
								/>
							}
							items={ menu }
						/>
					) }
				</div>
				{ refusedHint && (
					<p className="eo-board-column__hint">{ refusedHint }</p>
				) }
				<ul
					className="eo-board-column__list"
					aria-labelledby={ headingId }
					aria-busy={ busy || undefined }
				>
					{ children }
				</ul>
				{ empty && (
					<p className="eo-board-column__empty">
						{ messages.noTasks }
					</p>
				) }
				{ footer && (
					<div className="eo-board-column__footer">{ footer }</div>
				) }
			</section>
		);
	}
);
