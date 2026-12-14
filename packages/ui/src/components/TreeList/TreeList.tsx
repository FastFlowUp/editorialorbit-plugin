/**
 * TreeList (components/tree-list.md): nested things (campaigns and sub-campaigns,
 * Library folders) with WAI-ARIA `tree` semantics and one tab stop (EO-DS-007).
 *
 * Keyboard: ↑ ↓ move between visible items, → expands then enters the first child,
 * ← collapses then moves to the parent (TC-DS-007d), Home / End, Enter opens the link or
 * selects, Space toggles selection. With `onMove`, Space picks an item up, ↑ ↓ move it
 * among its siblings, Space drops (`onMove( id, { parentId, index } )`) and Esc cancels;
 * every step is announced. Children load lazily through `loadChildren`: a spinner
 * replaces the chevron, and a failure shows a "Try again" item under the parent.
 */
import { forwardRef, useCallback, useEffect, useRef, useState } from 'react';
import type { HTMLAttributes, KeyboardEvent, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useControllableState } from '../../internal/useControllableState';
import { formatMessage } from '../../provider/messages';
import { useLinkComponent, useOrbit } from '../../provider/OrbitProvider';
import { Spinner } from '../../primitives/Spinner';
import { IconCheck, IconChevronRight, iconDefaults } from '../../icons';
import './TreeList.css';

export interface TreeNode {
	id: string;
	label: ReactNode;
	href?: string;
	children?: TreeNode[];
	/** Children exist but load on first expand (`loadChildren`). */
	hasChildren?: boolean;
	/** Number of children, shown as a grey count. */
	count?: number;
	/** Row end: status, health chip, actions. */
	trailing?: ReactNode;
	/** No permission to view: grey, not selectable, still announced. */
	disabled?: boolean;
}

export interface TreeListProps
	extends Omit< HTMLAttributes< HTMLUListElement >, 'onChange' > {
	items: TreeNode[];
	/** Accessible name. */
	label: string;
	expanded?: string[];
	onExpandedChange?: ( expanded: string[] ) => void;
	defaultExpanded?: string[];
	/** The current item (`aria-current`). */
	current?: string;
	selectionMode?: 'none' | 'single' | 'multiple';
	selected?: string[];
	onSelectedChange?: ( selected: string[] ) => void;
	/** Lazy levels: called on the first expand of an item with `hasChildren`. */
	loadChildren?: ( id: string ) => Promise< TreeNode[] >;
	/** Enables keyboard reordering among siblings. */
	onMove?: (
		id: string,
		to: { parentId: string | null; index: number }
	) => void;
	/** Deepest level shown (campaigns use 5). */
	maxDepth?: number;
	/** Appended to `eo-tree`; the ref is forwarded to the root `ul`. */
	className?: string;
}

type Loaded = Record< string, TreeNode[] | 'loading' | 'error' >;

interface Visible {
	node: TreeNode;
	parentId: string | null;
	level: number;
	children: TreeNode[] | undefined;
	expandable: boolean;
}

interface Moving {
	id: string;
	parentId: string | null;
	from: number;
	index: number;
}

const textOf = ( label: ReactNode ) =>
	typeof label === 'string' || typeof label === 'number'
		? String( label )
		: '';

export const TreeList = forwardRef< HTMLUListElement, TreeListProps >(
	function TreeList(
		{
			items,
			label,
			expanded: expandedProp,
			onExpandedChange,
			defaultExpanded = [],
			current,
			selectionMode = 'none',
			selected: selectedProp,
			onSelectedChange,
			loadChildren,
			onMove,
			maxDepth,
			className,
			...rest
		},
		ref
	) {
		const { messages, announce } = useOrbit();
		const Link = useLinkComponent();
		const [ expanded, setExpanded ] = useControllableState(
			expandedProp,
			defaultExpanded
		);
		const [ selected, setSelected ] = useControllableState< string[] >(
			selectedProp,
			[]
		);
		const [ loaded, setLoaded ] = useState< Loaded >( {} );
		const [ activeId, setActiveId ] = useState< string | null >( null );
		const [ moving, setMoving ] = useState< Moving | null >( null );
		const itemRefs = useRef( new Map< string, HTMLLIElement >() );
		const focusNext = useRef( false );

		const childrenOf = useCallback(
			( node: TreeNode ): TreeNode[] | undefined => {
				const lazy = loaded[ node.id ];
				return (
					node.children ??
					( Array.isArray( lazy ) ? lazy : undefined )
				);
			},
			[ loaded ]
		);

		const ordered = useCallback(
			( list: TreeNode[], parentId: string | null ) => {
				if ( ! moving || moving.parentId !== parentId ) {
					return list;
				}
				const node = list.find( ( item ) => item.id === moving.id );
				if ( ! node ) {
					return list;
				}
				const others = list.filter( ( item ) => item.id !== moving.id );
				others.splice( moving.index, 0, node );
				return others;
			},
			[ moving ]
		);

		// Visible items in order, for the keyboard model.
		const visible: Visible[] = [];
		const walk = (
			list: TreeNode[],
			parentId: string | null,
			level: number
		) => {
			for ( const node of ordered( list, parentId ) ) {
				const children = childrenOf( node );
				const deep = maxDepth !== undefined && level >= maxDepth;
				const expandable =
					! deep &&
					( ( children?.length ?? 0 ) > 0 ||
						( !! node.hasChildren && ! children ) );
				visible.push( { node, parentId, level, children, expandable } );
				if ( expandable && expanded.includes( node.id ) && children ) {
					walk( children, node.id, level + 1 );
				}
			}
		};
		walk( items, null, 1 );

		const activeVisible =
			visible.find( ( item ) => item.node.id === activeId ) ??
			visible.find( ( item ) => item.node.id === current ) ??
			visible[ 0 ];

		useEffect( () => {
			if ( focusNext.current && activeVisible ) {
				focusNext.current = false;
				itemRefs.current.get( activeVisible.node.id )?.focus();
			}
		} );

		const focusItem = ( id: string ) => {
			focusNext.current = true;
			setActiveId( id );
		};

		const load = ( node: TreeNode ) => {
			if ( ! loadChildren ) {
				return;
			}
			setLoaded( ( prev ) => ( { ...prev, [ node.id ]: 'loading' } ) );
			loadChildren( node.id ).then(
				( children ) =>
					setLoaded( ( prev ) => ( {
						...prev,
						[ node.id ]: children,
					} ) ),
				() =>
					setLoaded( ( prev ) => ( {
						...prev,
						[ node.id ]: 'error',
					} ) )
			);
		};

		const setOpen = ( node: TreeNode, open: boolean ) => {
			const next = open
				? [ ...expanded.filter( ( id ) => id !== node.id ), node.id ]
				: expanded.filter( ( id ) => id !== node.id );
			setExpanded( next );
			onExpandedChange?.( next );
			const state = loaded[ node.id ];
			if (
				open &&
				! node.children &&
				node.hasChildren &&
				( state === undefined || state === 'error' )
			) {
				load( node );
			}
		};

		const toggleSelected = ( node: TreeNode ) => {
			if ( selectionMode === 'none' || node.disabled ) {
				return;
			}
			const isOn = selected.includes( node.id );
			let next: string[];
			if ( selectionMode === 'single' ) {
				next = isOn ? [] : [ node.id ];
			} else {
				next = isOn
					? selected.filter( ( id ) => id !== node.id )
					: [ ...selected, node.id ];
			}
			setSelected( next );
			onSelectedChange?.( next );
		};

		const siblingsOf = ( parentId: string | null ) => {
			if ( parentId === null ) {
				return items;
			}
			const parent = visible.find(
				( item ) => item.node.id === parentId
			);
			return parent?.children ?? [];
		};

		const handleMoveKey = ( event: KeyboardEvent, item: Visible ) => {
			if ( ! moving ) {
				return false;
			}
			const total = siblingsOf( moving.parentId ).length;
			const name = textOf( item.node.label );
			const step = { ArrowUp: -1, ArrowDown: 1 }[ event.key ];
			if ( step !== undefined ) {
				const index = Math.min(
					Math.max( moving.index + step, 0 ),
					total - 1
				);
				setMoving( { ...moving, index } );
				announce(
					formatMessage( messages.treeMoved, {
						label: name,
						position: index + 1,
						total,
					} ),
					'assertive'
				);
				focusNext.current = true;
			} else if ( event.key === ' ' || event.key === 'Enter' ) {
				if ( moving.index !== moving.from ) {
					onMove?.( moving.id, {
						parentId: moving.parentId,
						index: moving.index,
					} );
				}
				setMoving( null );
				focusNext.current = true;
			} else if ( event.key === 'Escape' ) {
				setMoving( null );
				announce( messages.treeMoveCancelled, 'assertive' );
				focusNext.current = true;
			} else if ( event.key !== 'Tab' ) {
				return true;
			}
			return true;
		};

		const handleKeyDown = ( event: KeyboardEvent, item: Visible ) => {
			if ( event.target !== event.currentTarget ) {
				return;
			}
			if ( handleMoveKey( event, item ) ) {
				event.preventDefault();
				return;
			}
			const index = visible.indexOf( item );
			const { node } = item;
			const isOpen = expanded.includes( node.id );
			const rtl =
				( event.currentTarget as HTMLElement )
					.closest( '[dir]' )
					?.getAttribute( 'dir' ) === 'rtl';
			let key = event.key;
			if ( rtl && ( key === 'ArrowLeft' || key === 'ArrowRight' ) ) {
				key = key === 'ArrowLeft' ? 'ArrowRight' : 'ArrowLeft';
			}
			switch ( key ) {
				case 'ArrowDown':
					if ( visible[ index + 1 ] ) {
						focusItem( visible[ index + 1 ].node.id );
					}
					break;
				case 'ArrowUp':
					if ( visible[ index - 1 ] ) {
						focusItem( visible[ index - 1 ].node.id );
					}
					break;
				case 'Home':
					focusItem( visible[ 0 ].node.id );
					break;
				case 'End':
					focusItem( visible[ visible.length - 1 ].node.id );
					break;
				case 'ArrowRight':
					if ( isOpen && loaded[ node.id ] === 'error' ) {
						load( node );
					} else if ( item.expandable && ! isOpen ) {
						setOpen( node, true );
					} else if ( isOpen && item.children?.length ) {
						focusItem( item.children[ 0 ].id );
					}
					break;
				case 'ArrowLeft':
					if ( item.expandable && isOpen ) {
						setOpen( node, false );
					} else if ( item.parentId ) {
						focusItem( item.parentId );
					}
					break;
				case 'Enter':
					if ( node.href && ! node.disabled ) {
						itemRefs.current
							.get( node.id )
							?.querySelector< HTMLElement >( '.eo-tree__link' )
							?.click();
					} else {
						toggleSelected( node );
					}
					break;
				case ' ':
					if ( onMove && ! node.disabled ) {
						const from = siblingsOf( item.parentId ).findIndex(
							( sibling ) => sibling.id === node.id
						);
						setMoving( {
							id: node.id,
							parentId: item.parentId,
							from,
							index: from,
						} );
						announce(
							formatMessage( messages.treePickedUp, {
								label: textOf( node.label ),
							} ),
							'assertive'
						);
					} else {
						toggleSelected( node );
					}
					break;
				default:
					return;
			}
			event.preventDefault();
		};

		const renderLevel = (
			list: TreeNode[],
			parentId: string | null,
			level: number
		): ReactNode =>
			ordered( list, parentId ).map( ( node, index, all ) => {
				const item = visible.find(
					( entry ) => entry.node.id === node.id
				);
				if ( ! item ) {
					return null;
				}
				const isOpen = item.expandable && expanded.includes( node.id );
				const state = loaded[ node.id ];
				const isSelected = selected.includes( node.id );
				const isCurrent = current === node.id;
				return (
					<li
						key={ node.id }
						ref={ ( element ) => {
							if ( element ) {
								itemRefs.current.set( node.id, element );
							} else {
								itemRefs.current.delete( node.id );
							}
						} }
						role="treeitem"
						className="eo-tree__item"
						aria-level={ level }
						aria-setsize={ all.length }
						aria-posinset={ index + 1 }
						aria-expanded={ item.expandable ? isOpen : undefined }
						aria-selected={
							selectionMode !== 'none' ? isSelected : undefined
						}
						aria-current={ isCurrent || undefined }
						aria-disabled={ node.disabled || undefined }
						aria-busy={ state === 'loading' || undefined }
						tabIndex={ activeVisible?.node.id === node.id ? 0 : -1 }
						data-moving={ moving?.id === node.id || undefined }
						onKeyDown={ ( event ) => handleKeyDown( event, item ) }
						onFocus={ ( event ) => {
							if ( event.target === event.currentTarget ) {
								setActiveId( node.id );
							}
						} }
					>
						{ /* The row: mouse target; the keyboard works on the treeitem. */ }
						{ /* eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions */ }
						<div
							className="eo-tree__row"
							data-selected={ isSelected || undefined }
							data-current={ isCurrent || undefined }
							onClick={ ( event ) => {
								if (
									( event.target as HTMLElement ).closest(
										'.eo-tree__trailing'
									)
								) {
									return;
								}
								setActiveId( node.id );
								if (
									( event.target as HTMLElement ).closest(
										'.eo-tree__chevron'
									)
								) {
									setOpen( node, ! isOpen );
								} else if ( ! node.href ) {
									toggleSelected( node );
								}
							} }
						>
							<span
								className="eo-tree__chevron"
								aria-hidden="true"
							>
								{ state === 'loading' && (
									<Spinner size="sm" label="" />
								) }
								{ state !== 'loading' && item.expandable && (
									<IconChevronRight { ...iconDefaults } />
								) }
							</span>
							{ selectionMode !== 'none' && (
								<span
									className="eo-tree__check"
									aria-hidden="true"
								>
									{ isSelected && (
										<IconCheck
											{ ...iconDefaults }
											size={ 12 }
											strokeWidth={ 2.5 }
										/>
									) }
								</span>
							) }
							<span className="eo-tree__label">
								{ node.href && ! node.disabled ? (
									<Link
										href={ node.href }
										className="eo-tree__link"
										tabIndex={ -1 }
									>
										{ node.label }
									</Link>
								) : (
									node.label
								) }
							</span>
							{ node.count !== undefined && (
								<span className="eo-tree__count">
									{ node.count }
								</span>
							) }
							{ node.trailing && (
								<span className="eo-tree__trailing">
									{ node.trailing }
								</span>
							) }
						</div>
						{ isOpen && state === 'error' && (
							<ul role="group" className="eo-tree__group">
								<li
									role="treeitem"
									aria-level={ level + 1 }
									aria-selected={
										selectionMode !== 'none'
											? false
											: undefined
									}
									tabIndex={ -1 }
									className="eo-tree__item eo-tree__error"
									onClick={ () => load( node ) }
									onKeyDown={ ( event ) => {
										if (
											event.key === 'Enter' ||
											event.key === ' '
										) {
											event.preventDefault();
											load( node );
										}
									} }
								>
									{ messages.loadFailed }{ ' ' }
									<span className="eo-tree__retry">
										{ messages.tryAgain }
									</span>
								</li>
							</ul>
						) }
						{ isOpen &&
							item.children &&
							item.children.length > 0 && (
								<ul role="group" className="eo-tree__group">
									{ renderLevel(
										item.children,
										node.id,
										level + 1
									) }
								</ul>
							) }
					</li>
				);
			} );

		return (
			<ul
				ref={ ref }
				role="tree"
				aria-label={ label }
				aria-multiselectable={
					selectionMode === 'multiple' ? true : undefined
				}
				className={ cx(
					'eo-tree',
					onMove && 'eo-tree--reorderable',
					className
				) }
				{ ...rest }
			>
				{ renderLevel( items, null, 1 ) }
			</ul>
		);
	}
);
