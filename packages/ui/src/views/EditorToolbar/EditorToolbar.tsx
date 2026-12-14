/**
 * EditorToolbar (components/editor-toolbar.md, SCR-WF-05, SCR-AI-03): the formatting
 * controls of the EditorialOrbit editor and the selection toolbar (Comment, Suggest,
 * Rewrite). Orbit UI owns layout, roving focus, overflow and pressed states; the editor
 * package (`assets/src/editor/`) owns the Tiptap commands and which marks are active, so
 * Orbit UI never imports Tiptap.
 *
 * - `role="toolbar"` (Ariakit Toolbar, from the core) with one tab stop: `←`/`→` between
 *   items (mirrored in RTL), `Home`/`End`, `Enter`/`Space` run, `Esc` hands focus back to
 *   the canvas (`onEscape`). `Alt` + `F10` from the editor (`controls`) focuses it; when the
 *   selection toolbar is showing, it gets focus instead.
 * - `top`: block type, groups divided by hairlines, the mode menu and the save state;
 *   groups that don't fit move into ⋯ (a `ResizeObserver`), so it never wraps.
 * - `selection`: a floating bar above the selection (`anchorRect`), text labels, shown
 *   150ms after `open` turns on; it never takes focus while someone types.
 * - `compact`: the small set for the brief panel and the comment composer.
 * - Toggles use `aria-pressed`; unavailable commands stay focusable with
 *   `aria-disabled`. Save state changes are announced (politely; errors assertively).
 *
 * Lives in the lazy `editor` chunk with `ToolbarButton`, `ToolbarGroup` and
 * `SelectionToolbar`; the Ariakit toolbar itself comes from `@editorialorbit/ui`.
 */
import {
	Fragment,
	forwardRef,
	useCallback,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { createPortal } from 'react-dom';
import {
	Button,
	IconButton,
	IconCheck,
	IconChevronDown,
	IconMore,
	Menu,
	Select,
	Spinner,
	Toolbar,
	ToolbarItem,
	useAnnounce,
	useMessages,
	usePortal,
} from '@editorialorbit/ui';
import type { MenuEntry, OrbitIcon, SelectOption } from '@editorialorbit/ui';
import { cx } from '../../internal/cx';
import { useMergedRef } from '../../internal/useMergedRef';
import './EditorToolbar.css';

/** One command, as the editor package describes it. */
export interface ToolbarItemDef {
	id: string;
	/** The action's name, also the tooltip: "Bold", "Bulleted list". */
	label: string;
	icon?: OrbitIcon;
	/** Shown in the tooltip: "⌘B". */
	shortcut?: string;
	/** Items with the same group sit together between hairlines. */
	group: string;
	/** The mark is on at the caret: `aria-pressed="true"`. */
	isActive?: boolean;
	/** The command can't apply here: `aria-disabled`, still focusable. */
	isDisabled?: boolean;
	/** A spinner on the button (the media frame is loading). */
	isBusy?: boolean;
	/** Opens a menu instead of running a command ("Rewrite ▾"). */
	menu?: MenuEntry[];
	onSelect?: () => void;
}

export type EditorSaveState = 'saved' | 'saving' | 'error' | 'offline';

export interface EditorToolbarProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'children' > {
	items: ToolbarItemDef[];
	variant?: 'top' | 'selection' | 'compact';
	/** `selection` only: where the selection is, in viewport pixels. */
	anchorRect?: () => DOMRect | null;
	/** `selection` only: show it (after the selection settles for 150ms). */
	open?: boolean;
	/** `top`: the Paragraph ▾ select. */
	blockType?: {
		value: string;
		options: SelectOption[];
		onChange: ( value: string ) => void;
	};
	/** `top`: "Editing ▾ / Suggesting". */
	mode?: {
		value: 'editing' | 'suggesting';
		onChange: ( value: 'editing' | 'suggesting' ) => void;
	};
	/** `top`: "Saved", "Saving…", "Couldn't save", "Offline". */
	saveState?: EditorSaveState;
	/** "Couldn't save": the Try again button. */
	onRetry?: () => void;
	/** The editor's id: `aria-controls`, and where `Alt` + `F10` is listened for. */
	controls?: string;
	/** `Esc` in the toolbar: give focus back to the canvas. */
	onEscape?: () => void;
	/** The toolbar's name; "Formatting" from messages. */
	label?: string;
	/** Appended to `eo-editor-toolbar`; the ref is forwarded to the toolbar. */
	className?: string;
}

export interface ToolbarButtonProps
	extends Omit<
		HTMLAttributes< HTMLButtonElement >,
		'children' | 'onClick' | 'onSelect'
	> {
	label: string;
	icon?: OrbitIcon;
	/** "⌘B": added to the tooltip ("Bold · ⌘B"). */
	shortcut?: string;
	/** A toggle: `aria-pressed`. */
	pressed?: boolean;
	disabled?: boolean;
	loading?: boolean;
	/** Text button (selection toolbar), with the icon before the text. */
	showLabel?: boolean;
	onClick?: () => void;
	/** Appended to `eo-editor-toolbar__button`; the ref is forwarded to the button. */
	className?: string;
}

/** One toolbar command: an icon button (or a text button) that is a toolbar item. */
export const ToolbarButton = forwardRef<
	HTMLButtonElement,
	ToolbarButtonProps
>( function ToolbarButton(
	{
		label,
		icon,
		shortcut,
		pressed,
		disabled = false,
		loading = false,
		showLabel = false,
		onClick,
		className,
		...rest
	},
	ref
) {
	const tooltip = shortcut ? `${ label } · ${ shortcut }` : label;
	const classes = cx(
		'eo-editor-toolbar__button',
		pressed && 'eo-editor-toolbar__button--pressed',
		className
	);
	if ( showLabel || ! icon ) {
		return (
			<ToolbarItem
				ref={ ref }
				{ ...rest }
				render={
					<Button
						variant="tertiary"
						size="sm"
						icon={ icon }
						loading={ loading }
						disabled={ disabled }
						aria-pressed={ pressed }
						className={ classes }
						onClick={ onClick }
					/>
				}
			>
				{ label }
			</ToolbarItem>
		);
	}
	return (
		<ToolbarItem
			ref={ ref }
			{ ...rest }
			render={
				<IconButton
					icon={ icon }
					label={ label }
					tooltip={ tooltip }
					pressed={ pressed }
					loading={ loading }
					disabled={ disabled }
					className={ classes }
					onClick={ onClick }
				/>
			}
		/>
	);
} );

export interface ToolbarGroupProps extends HTMLAttributes< HTMLDivElement > {
	/** Names the group for screen readers ("Text marks"); optional. */
	label?: string;
	children?: ReactNode;
	/** Appended to `eo-editor-toolbar__group`; the ref is forwarded. */
	className?: string;
}

/** Buttons that belong together, divided from the next group by a 1px line. */
export const ToolbarGroup = forwardRef< HTMLDivElement, ToolbarGroupProps >(
	function ToolbarGroup( { label, className, ...rest }, ref ) {
		return (
			<div
				ref={ ref }
				role="group"
				aria-label={ label }
				className={ cx( 'eo-editor-toolbar__group', className ) }
				{ ...rest }
			/>
		);
	}
);

/** The selection's floating toolbar: `EditorToolbar variant="selection"`. */
export const SelectionToolbar = forwardRef<
	HTMLDivElement,
	Omit< EditorToolbarProps, 'variant' >
>( function SelectionToolbar( props, ref ) {
	return <EditorToolbar ref={ ref } { ...props } variant="selection" />;
} );

const SETTLE_MS = 150;
const GAP = 8;

const groupsOf = ( items: ToolbarItemDef[] ) => {
	const groups: Array< { name: string; items: ToolbarItemDef[] } > = [];
	for ( const item of items ) {
		const group = groups.find( ( entry ) => entry.name === item.group );
		if ( group ) {
			group.items.push( item );
		} else {
			groups.push( { name: item.group, items: [ item ] } );
		}
	}
	return groups;
};

function renderItem( item: ToolbarItemDef, showLabel: boolean ) {
	const button = (
		<ToolbarButton
			key={ item.id }
			label={ item.label }
			icon={ item.icon }
			shortcut={ item.shortcut }
			pressed={ item.menu ? undefined : item.isActive }
			disabled={ item.isDisabled }
			loading={ item.isBusy }
			showLabel={ showLabel }
			data-item={ item.id }
			onClick={ item.menu ? undefined : item.onSelect }
		/>
	);
	return item.menu ? (
		<Menu key={ item.id } trigger={ button } items={ item.menu } />
	) : (
		button
	);
}

/** Where the selection toolbar sits: above the selection, or below near the top. */
function place( anchor: DOMRect, bar: HTMLElement ) {
	const view = bar.ownerDocument.defaultView;
	const width = bar.offsetWidth;
	const height = bar.offsetHeight;
	const viewport = view?.innerWidth ?? width;
	let top = anchor.top - height - GAP;
	if ( top < GAP ) {
		top = anchor.bottom + GAP;
	}
	const centre = anchor.left + anchor.width / 2 - width / 2;
	const left = Math.min( Math.max( centre, GAP ), viewport - width - GAP );
	return { top, left: Math.max( left, GAP ) };
}

export const EditorToolbar = forwardRef< HTMLDivElement, EditorToolbarProps >(
	function EditorToolbar(
		{
			items,
			variant = 'top',
			anchorRect,
			open = true,
			blockType,
			mode,
			saveState,
			onRetry,
			controls,
			onEscape,
			label,
			className,
			style,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const announce = useAnnounce();
		const portal = usePortal();
		const toolbarRef = useRef< HTMLDivElement | null >( null );
		const mergedRef = useMergedRef( ref, toolbarRef );
		const selection = variant === 'selection';
		const groups = groupsOf( items );

		// Overflow: how many groups fit; the rest go into ⋯ (top only).
		const [ fit, setFit ] = useState( groups.length );
		const widths = useRef( new Map< string, number >() );
		const measure = useCallback( () => {
			const bar = toolbarRef.current;
			if ( ! bar || variant !== 'top' ) {
				return;
			}
			bar.querySelectorAll< HTMLElement >( '[data-group]' ).forEach(
				( element ) =>
					widths.current.set(
						element.dataset.group ?? '',
						element.offsetWidth
					)
			);
			const total = bar.clientWidth;
			if ( ! total ) {
				setFit( groups.length );
				return;
			}
			let fixed = 0;
			bar.querySelectorAll< HTMLElement >( '[data-fixed]' ).forEach(
				( element ) => {
					fixed += element.offsetWidth + GAP;
				}
			);
			const all = groups.reduce(
				( sum, group ) =>
					sum + ( widths.current.get( group.name ) ?? 0 ) + GAP,
				0
			);
			if ( fixed + all <= total ) {
				setFit( groups.length );
				return;
			}
			// Room for ⋯ (a 36px button) once something moves into it.
			let room = total - fixed - ( 36 + GAP );
			let count = 0;
			for ( const group of groups ) {
				room -= ( widths.current.get( group.name ) ?? 0 ) + GAP;
				if ( room < 0 ) {
					break;
				}
				count++;
			}
			setFit( count );
		}, [ variant, groups ] );
		const groupKey = groups.map( ( group ) => group.name ).join( '|' );
		useLayoutEffect( () => {
			setFit( groups.length );
		}, [ groupKey ] ); // eslint-disable-line react-hooks/exhaustive-deps
		useLayoutEffect( () => {
			const bar = toolbarRef.current;
			if (
				! bar ||
				variant !== 'top' ||
				typeof ResizeObserver === 'undefined'
			) {
				return;
			}
			const observer = new ResizeObserver( () => measure() );
			observer.observe( bar );
			return () => observer.disconnect();
		}, [ measure, variant ] );

		// Selection: show after the selection settles; follow it on scroll and resize.
		const [ shown, setShown ] = useState( false );
		const [ position, setPosition ] = useState< {
			top: number;
			left: number;
		} | null >( null );
		useEffect( () => {
			if ( ! selection ) {
				return;
			}
			if ( ! open ) {
				setShown( false );
				return;
			}
			const timer = setTimeout( () => setShown( true ), SETTLE_MS );
			return () => clearTimeout( timer );
		}, [ selection, open ] );
		const reposition = useCallback( () => {
			const bar = toolbarRef.current;
			const rect = anchorRect?.();
			if ( bar && rect ) {
				setPosition( place( rect, bar ) );
			}
		}, [ anchorRect ] );
		useLayoutEffect( () => {
			if ( ! selection || ! shown ) {
				return;
			}
			reposition();
			const view = toolbarRef.current?.ownerDocument.defaultView;
			view?.addEventListener( 'scroll', reposition, true );
			view?.addEventListener( 'resize', reposition );
			return () => {
				view?.removeEventListener( 'scroll', reposition, true );
				view?.removeEventListener( 'resize', reposition );
			};
		}, [ selection, shown, reposition ] );

		// Alt + F10 from the editor focuses the toolbar (the selection one first).
		useEffect( () => {
			const doc = toolbarRef.current?.ownerDocument ?? document;
			const onKeyDown = ( event: KeyboardEvent ) => {
				const bar = toolbarRef.current;
				if ( event.key !== 'F10' || ! event.altKey || ! bar ) {
					return;
				}
				if ( selection && ! shown ) {
					return;
				}
				if (
					! selection &&
					doc.querySelector(
						'.eo-editor-toolbar--selection.eo-editor-toolbar--shown'
					)
				) {
					return;
				}
				const editor = controls ? doc.getElementById( controls ) : null;
				if ( editor && ! editor.contains( doc.activeElement ) ) {
					return;
				}
				event.preventDefault();
				(
					bar.querySelector< HTMLElement >(
						'.eo-editor-toolbar__button[tabindex="0"], .eo-editor-toolbar__item[tabindex="0"]'
					) ??
					bar.querySelector< HTMLElement >(
						'.eo-editor-toolbar__button, .eo-editor-toolbar__item'
					)
				)?.focus();
			};
			doc.addEventListener( 'keydown', onKeyDown );
			return () => doc.removeEventListener( 'keydown', onKeyDown );
		}, [ controls, selection, shown ] );

		// Save state changes are announced: politely, errors assertively.
		const lastSave = useRef( saveState );
		useEffect( () => {
			if ( lastSave.current === saveState ) {
				return;
			}
			lastSave.current = saveState;
			if ( saveState === 'error' ) {
				announce( messages.saveError, 'assertive' );
			} else if ( saveState === 'saved' ) {
				announce( messages.saveSaved );
			} else if ( saveState === 'offline' ) {
				announce( messages.saveOffline );
			}
		}, [ saveState, announce, messages ] );

		const visible = variant === 'top' ? groups.slice( 0, fit ) : groups;
		const hidden = variant === 'top' ? groups.slice( fit ) : [];
		const overflow: MenuEntry[] = hidden.map( ( group ) => ( {
			group: group.name,
			items: group.items.map( ( item ) => ( {
				label: item.label,
				icon: item.icon,
				disabled: item.isDisabled,
				...( item.menu
					? { items: item.menu }
					: { onSelect: () => item.onSelect?.() } ),
			} ) ),
		} ) );

		const modeLabel =
			mode?.value === 'suggesting'
				? messages.modeSuggesting
				: messages.modeEditing;

		const toolbar = (
			<Toolbar
				ref={ mergedRef }
				aria-label={ label ?? messages.formatting }
				aria-controls={ controls }
				className={ cx(
					'eo-editor-toolbar',
					`eo-editor-toolbar--${ variant }`,
					selection && shown && 'eo-editor-toolbar--shown',
					className
				) }
				style={
					selection
						? {
								...style,
								top: position?.top ?? 0,
								left: position?.left ?? 0,
								visibility: position ? undefined : 'hidden',
						  }
						: style
				}
				onKeyDown={ ( event ) => {
					if (
						event.key === 'Escape' &&
						! event.defaultPrevented &&
						toolbarRef.current?.contains( event.target as Node )
					) {
						event.preventDefault();
						onEscape?.();
					}
				} }
				{ ...rest }
			>
				{ variant === 'top' && blockType && (
					<div className="eo-editor-toolbar__fixed" data-fixed="">
						<ToolbarItem
							render={
								<Select
									variant="ghost"
									size="sm"
									aria-label={ messages.blockType }
									value={ blockType.value }
									options={ blockType.options }
									onChange={ blockType.onChange }
									className="eo-editor-toolbar__item eo-editor-toolbar__block"
								/>
							}
						/>
					</div>
				) }
				{ visible.map( ( group ) => (
					<ToolbarGroup key={ group.name } data-group={ group.name }>
						{ group.items.map( ( item ) => (
							<Fragment key={ item.id }>
								{ renderItem( item, selection ) }
							</Fragment>
						) ) }
					</ToolbarGroup>
				) ) }
				{ overflow.length > 0 && (
					<div className="eo-editor-toolbar__group" data-fixed="">
						<Menu
							placement="bottom-end"
							trigger={
								<ToolbarItem
									render={
										<IconButton
											icon={ IconMore }
											label={ messages.moreActions }
											className="eo-editor-toolbar__button"
										/>
									}
								/>
							}
							items={ overflow }
						/>
					</div>
				) }
				{ variant === 'top' && ( mode || saveState ) && (
					<div className="eo-editor-toolbar__end" data-fixed="">
						{ mode && (
							<Menu
								placement="bottom-end"
								trigger={
									<ToolbarItem
										render={
											<Button
												variant="tertiary"
												size="sm"
												trailing={
													<IconChevronDown
														size={ 14 }
														strokeWidth={ 1.75 }
														aria-hidden="true"
													/>
												}
												aria-label={ `${ messages.editingMode }: ${ modeLabel }` }
												className="eo-editor-toolbar__item eo-editor-toolbar__mode"
											/>
										}
									>
										{ modeLabel }
									</ToolbarItem>
								}
								items={ (
									[ 'editing', 'suggesting' ] as const
								 ).map( ( value ) => ( {
									label:
										value === 'editing'
											? messages.modeEditing
											: messages.modeSuggesting,
									icon:
										value === mode.value
											? IconCheck
											: undefined,
									onSelect: () => mode.onChange( value ),
								} ) ) }
							/>
						) }
						{ saveState && (
							<span
								className={ cx(
									'eo-editor-toolbar__save',
									`eo-editor-toolbar__save--${ saveState }`
								) }
							>
								{ saveState === 'saving' && (
									<Spinner size="sm" aria-hidden="true" />
								) }
								{ saveState === 'saved' && (
									<span
										className="eo-editor-toolbar__save-dot"
										aria-hidden="true"
									/>
								) }
								{
									{
										saved: messages.saveSaved,
										saving: messages.saveSaving,
										error: messages.saveError,
										offline: messages.saveOffline,
									}[ saveState ]
								}
								{ saveState === 'error' && onRetry && (
									<ToolbarItem
										render={
											<Button
												variant="tertiary"
												size="sm"
												className="eo-editor-toolbar__item"
												onClick={ onRetry }
											/>
										}
									>
										{ messages.tryAgain }
									</ToolbarItem>
								) }
							</span>
						) }
					</div>
				) }
			</Toolbar>
		);

		if ( selection ) {
			if ( ! open && ! shown ) {
				return null;
			}
			return portal ? createPortal( toolbar, portal ) : toolbar;
		}
		return toolbar;
	}
);
