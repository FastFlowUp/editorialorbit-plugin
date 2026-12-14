/**
 * Breadcrumb (components/breadcrumb.md): where a page sits in a hierarchy, one click
 * back up. A `nav` with an ordered list; the current item has `aria-current="page"`;
 * separators are `aria-hidden` and mirror in RTL. More than `maxItems` levels collapse
 * to the first, a "…" Menu with the hidden levels, and the last two (EO-DS-008).
 */
import { forwardRef } from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useLinkComponent, useMessages } from '../../provider/OrbitProvider';
import { campaignColors } from '../../tokens';
import { Tooltip } from '../Tooltip';
import { Menu, MenuItem } from '../Menu';
import './Breadcrumb.css';

export interface BreadcrumbItem {
	label: string;
	/** Omitted: plain text (an ancestor the user can't open). */
	href?: string;
	/** Campaign dot: a campaign colour name (`violet`) or a hex colour. */
	color?: string;
	/**
	 * Your own control in place of the link (the task page's campaign picker). `label`
	 * still names the level when it collapses into the "…" menu.
	 */
	control?: ReactNode;
}

export interface BreadcrumbProps
	extends Omit< HTMLAttributes< HTMLElement >, 'children' > {
	/** Root first. */
	items: BreadcrumbItem[];
	/** `false` on the task page: the h1 is the current item. */
	withCurrent?: boolean;
	/** Deeper paths collapse into a menu. */
	maxItems?: number;
	/** `aria-label` of the `nav`. */
	label?: string;
	/** Appended to `eo-breadcrumb`; the ref is forwarded to the `nav`. */
	className?: string;
}

const MAX_LABEL = 32;

const dotColor = ( color: string ): string =>
	campaignColors.some( ( entry ) => entry.name === color )
		? `var(--eo-color-campaign-${ color })`
		: color;

function Crumb( {
	item,
	current,
}: {
	item: BreadcrumbItem;
	current: boolean;
} ) {
	const Link = useLinkComponent();
	if ( item.control ) {
		return <span className="eo-breadcrumb__control">{ item.control }</span>;
	}
	const long = item.label.length > MAX_LABEL;
	const text = long
		? `${ item.label.slice( 0, MAX_LABEL - 1 ).trimEnd() }…`
		: item.label;
	const content: ReactNode = (
		<>
			{ item.color && (
				<span
					className="eo-breadcrumb__dot"
					style={ { background: dotColor( item.color ) } }
					aria-hidden="true"
				/>
			) }
			{ text }
		</>
	);
	let element;
	if ( current ) {
		element = (
			<span
				className="eo-breadcrumb__current"
				aria-current="page"
				aria-label={ long ? item.label : undefined }
				tabIndex={ long ? 0 : undefined }
			>
				{ content }
			</span>
		);
	} else if ( item.href ) {
		element = (
			<Link
				href={ item.href }
				className="eo-breadcrumb__link"
				aria-label={ long ? item.label : undefined }
			>
				{ content }
			</Link>
		);
	} else {
		element = (
			<span
				className="eo-breadcrumb__text"
				aria-label={ long ? item.label : undefined }
				tabIndex={ long ? 0 : undefined }
			>
				{ content }
			</span>
		);
	}
	return long ? (
		<Tooltip content={ item.label } kind="description">
			{ element }
		</Tooltip>
	) : (
		element
	);
}

export const Breadcrumb = forwardRef< HTMLElement, BreadcrumbProps >(
	function Breadcrumb(
		{ items, withCurrent = true, maxItems = 4, label, className, ...rest },
		ref
	) {
		const messages = useMessages();
		if ( ! items.length ) {
			return null;
		}
		const last = items.length - 1;
		type Entry = { item: BreadcrumbItem; index: number } | 'more';
		let entries: Entry[] = items.map( ( item, index ) => ( {
			item,
			index,
		} ) );
		let hidden: BreadcrumbItem[] = [];
		if ( items.length > Math.max( maxItems, 3 ) ) {
			hidden = items.slice( 1, items.length - 2 );
			entries = [ entries[ 0 ], 'more', ...entries.slice( -2 ) ];
		}
		return (
			<nav
				ref={ ref }
				aria-label={ label ?? messages.breadcrumb }
				className={ cx( 'eo-breadcrumb', className ) }
				{ ...rest }
			>
				<ol className="eo-breadcrumb__list">
					{ entries.map( ( entry ) => {
						if ( entry === 'more' ) {
							return (
								<li key="more" className="eo-breadcrumb__item">
									<Menu
										trigger={
											<button
												type="button"
												className="eo-breadcrumb__more"
												aria-label={
													messages.breadcrumbHidden
												}
											>
												…
											</button>
										}
									>
										{ hidden.map( ( item, index ) => (
											<MenuItem
												key={ index }
												href={ item.href }
												disabled={ ! item.href }
											>
												{ item.label }
											</MenuItem>
										) ) }
									</Menu>
									<span
										className="eo-breadcrumb__separator"
										aria-hidden="true"
									>
										/
									</span>
								</li>
							);
						}
						const isCurrent = withCurrent && entry.index === last;
						return (
							<li
								key={ entry.index }
								className="eo-breadcrumb__item"
							>
								<Crumb
									item={ entry.item }
									current={ isCurrent }
								/>
								{ entry.index < last && (
									<span
										className="eo-breadcrumb__separator"
										aria-hidden="true"
									>
										/
									</span>
								) }
							</li>
						);
					} ) }
				</ol>
			</nav>
		);
	}
);
