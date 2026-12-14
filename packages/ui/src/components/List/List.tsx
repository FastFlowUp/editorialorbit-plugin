/**
 * List, ListItem and ListGroup (components/list.md): one raised surface with divided,
 * sentence-like rows (EO-DS-007).
 *
 * A `ul` with one `li` per row; give `label` when no ListGroup heading names it. A row
 * with `href` makes its title the row's main link, stretched over the row, and its
 * actions sit in a group labelled by the title so "Approve" reads with the task's name.
 * `selectable` adds a roving focus over the row links (↑ ↓ Home End) and marks the
 * `current` row. `busy` shows SkeletonRows at the real row height (TC-DS-006f), and
 * `empty` replaces the rows when there are none.
 */
import {
	Children,
	createContext,
	forwardRef,
	useCallback,
	useContext,
	useId,
	useLayoutEffect,
	useRef,
} from 'react';
import type {
	FocusEvent,
	ForwardedRef,
	HTMLAttributes,
	KeyboardEvent,
	ReactNode,
	Ref,
} from 'react';
import { cx } from '../../internal/cx';
import { useMergedRef } from '../../internal/useMergedRef';
import { useLinkComponent } from '../../provider/OrbitProvider';
import { SkeletonRows } from '../../primitives/Skeleton';
import { tokens } from '../../tokens';
import './List.css';

export interface ListProps< T = unknown >
	extends Omit< HTMLAttributes< HTMLUListElement >, 'children' > {
	/** Data rows, drawn by `renderItem`; or pass `ListItem` children. */
	items?: T[];
	renderItem?: ( item: T, index: number ) => ReactNode;
	/** Accessible name; required when no visible heading (ListGroup) names the list. */
	label?: string;
	variant?: 'static' | 'selectable' | 'flush';
	/** Minimum row height: `md` 60px, `lg` 72px (Home). */
	size?: 'md' | 'lg';
	/** Shows skeleton rows at the real row height. */
	busy?: boolean;
	/** Rendered when there are no rows: an EmptyState or one plain line. */
	empty?: ReactNode;
	/** Appended to `eo-list`; the ref is forwarded to the `ul`. */
	className?: string;
	children?: ReactNode;
}

export interface ListItemProps
	extends Omit< HTMLAttributes< HTMLLIElement >, 'title' > {
	/** The row's title; with `href` it is the row's main link. */
	title: ReactNode;
	href?: string;
	/** Second line in ink-2: "Webinar: Content ops · Your step: Write". */
	secondary?: ReactNode;
	/** Before the title: a checkbox, avatar or icon. */
	leading?: ReactNode;
	/** After the title: a status chip, a flag, the ref ID. */
	meta?: ReactNode;
	/** Row end: a date or a count. */
	trailing?: ReactNode;
	/** Secondary or text buttons, or a ⋯ menu. */
	actions?: ReactNode;
	/** `selectable` lists: the current row (`aria-current`). */
	current?: boolean;
	/** Read-only row: grey text, no actions. */
	disabled?: boolean;
	className?: string;
}

export interface ListGroupProps extends HTMLAttributes< HTMLElement > {
	/** Sentence-case group label: "Due today". */
	label: string;
	count?: number;
	headingLevel?: 2 | 3 | 4;
	className?: string;
	children?: ReactNode;
}

const GroupLabelContext = createContext< string | undefined >( undefined );

const TARGET = '.eo-list__target';

export const ListItem = forwardRef< HTMLLIElement, ListItemProps >(
	function ListItem(
		{
			title,
			href,
			secondary,
			leading,
			meta,
			trailing,
			actions,
			current = false,
			disabled = false,
			className,
			...rest
		},
		ref
	) {
		const Link = useLinkComponent();
		const titleId = useId();
		return (
			<li
				ref={ ref }
				className={ cx(
					'eo-list__item',
					href && ! disabled && 'eo-list__item--linked',
					className
				) }
				data-current={ current || undefined }
				data-disabled={ disabled || undefined }
				{ ...rest }
			>
				{ leading && (
					<div className="eo-list__leading">{ leading }</div>
				) }
				<div className="eo-list__main">
					<div className="eo-list__title-row">
						<span id={ titleId } className="eo-list__title">
							{ href && ! disabled ? (
								<Link
									href={ href }
									className="eo-list__target eo-list__link"
									aria-current={ current || undefined }
								>
									{ title }
								</Link>
							) : (
								title
							) }
						</span>
						{ meta && (
							<span className="eo-list__meta">{ meta }</span>
						) }
					</div>
					{ secondary && (
						<div className="eo-list__secondary">{ secondary }</div>
					) }
				</div>
				{ trailing && (
					<div className="eo-list__trailing">{ trailing }</div>
				) }
				{ actions && ! disabled && (
					<div
						className="eo-list__actions"
						role="group"
						aria-labelledby={ titleId }
					>
						{ actions }
					</div>
				) }
			</li>
		);
	}
);

function ListInner< T >(
	{
		items,
		renderItem,
		label,
		variant = 'static',
		size = 'md',
		busy = false,
		empty,
		className,
		children,
		onKeyDown,
		onFocus,
		...rest
	}: ListProps< T >,
	ref: ForwardedRef< HTMLUListElement >
) {
	const groupLabel = useContext( GroupLabelContext );
	const listRef = useRef< HTMLUListElement >( null );
	const mergedRef = useMergedRef( ref, listRef );
	const selectable = variant === 'selectable';
	const classes = cx(
		'eo-list',
		`eo-list--${ variant }`,
		`eo-list--${ size }`,
		className
	);
	const name = {
		'aria-label': label,
		'aria-labelledby': label ? undefined : groupLabel,
	};

	const rows = items
		? items.map( ( item, index ) => renderItem?.( item, index ) )
		: Children.toArray( children );

	// Roving focus over the row links in a selectable list: one tab stop.
	useLayoutEffect( () => {
		const list = listRef.current;
		if ( ! selectable || ! list ) {
			return;
		}
		const targets = [ ...list.querySelectorAll< HTMLElement >( TARGET ) ];
		const active =
			targets.find( ( target ) => target.dataset.eoActive ) ??
			targets.find( ( target ) =>
				target.hasAttribute( 'aria-current' )
			) ??
			targets[ 0 ];
		targets.forEach( ( target ) => {
			target.tabIndex = target === active ? 0 : -1;
		} );
	} );

	const activate = useCallback( ( target: HTMLElement ) => {
		listRef.current
			?.querySelectorAll< HTMLElement >( TARGET )
			.forEach( ( other ) => {
				other.tabIndex = other === target ? 0 : -1;
				if ( other === target ) {
					other.dataset.eoActive = '1';
				} else {
					delete other.dataset.eoActive;
				}
			} );
	}, [] );

	const handleFocus = ( event: FocusEvent< HTMLUListElement > ) => {
		onFocus?.( event );
		if ( selectable && event.target.matches( TARGET ) ) {
			activate( event.target );
		}
	};

	const handleKeyDown = ( event: KeyboardEvent< HTMLUListElement > ) => {
		onKeyDown?.( event );
		if ( ! selectable || event.defaultPrevented ) {
			return;
		}
		const targets = [
			...( listRef.current?.querySelectorAll< HTMLElement >( TARGET ) ??
				[] ),
		];
		const index = targets.indexOf( event.target as HTMLElement );
		if ( index < 0 ) {
			return;
		}
		const next = {
			ArrowDown: Math.min( index + 1, targets.length - 1 ),
			ArrowUp: Math.max( index - 1, 0 ),
			Home: 0,
			End: targets.length - 1,
		}[ event.key ];
		if ( next === undefined ) {
			return;
		}
		event.preventDefault();
		targets[ next ].focus();
	};

	if ( busy ) {
		return (
			<div className={ cx( classes, 'eo-list--busy' ) }>
				<SkeletonRows
					rows={ 4 }
					rowHeight={ parseInt(
						size === 'lg'
							? tokens.size.row[ 'list-lg' ]
							: tokens.size.row.list,
						10
					) }
				/>
			</div>
		);
	}

	if ( rows.length === 0 && empty ) {
		return (
			<div className={ cx( classes, 'eo-list--empty' ) } { ...name }>
				{ empty }
			</div>
		);
	}

	return (
		// Arrow keys come from the row links inside (roving focus, `selectable`).
		// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions
		<ul
			ref={ mergedRef }
			className={ classes }
			{ ...name }
			onKeyDown={ handleKeyDown }
			onFocus={ handleFocus }
			{ ...rest }
		>
			{ rows }
		</ul>
	);
}

export const List = forwardRef( ListInner ) as < T = unknown >(
	props: ListProps< T > & { ref?: Ref< HTMLUListElement > }
) => ReturnType< typeof ListInner >;

export function ListGroup( {
	label,
	count,
	headingLevel = 3,
	className,
	children,
	...rest
}: ListGroupProps ) {
	const id = useId();
	const Heading = `h${ headingLevel }` as const;
	return (
		<section className={ cx( 'eo-list-group', className ) } { ...rest }>
			<Heading id={ id } className="eo-list-group__label">
				{ label }
				{ count !== undefined && (
					<span className="eo-list-group__count"> · { count }</span>
				) }
			</Heading>
			<GroupLabelContext.Provider value={ id }>
				{ children }
			</GroupLabelContext.Provider>
		</section>
	);
}
