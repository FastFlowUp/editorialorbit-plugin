/**
 * CommandPalette (components/command-palette.md): global search and quick actions.
 *
 * Built on Ariakit `Dialog` (modal, in the shared portal root at `--eo-z-dialog`, page
 * `inert` behind it) with a `Combobox` and an always-open `ComboboxList`: focus stays in
 * the input and the active option follows `aria-activedescendant` across groups
 * (EO-DS-005, TC-DS-005f). `Ctrl`/`⌘` + `K` opens it from anywhere; `Enter` opens the
 * active result or runs the action, `Ctrl`/`⌘` + `Enter` asks for a new tab; the first
 * `Esc` clears the query, the second closes and focus returns to the opener.
 *
 * Ships in the lazy `@editorialorbit/ui/palette` chunk (R81 follow-up), so the core
 * stays in budget; the option rows reuse the core's floating-list CSS.
 *
 * Searches are debounced 150ms and cancelled through the `AbortSignal` when the query
 * changes; a Spinner shows after 300ms while the previous results stay.
 */
import {
	Combobox,
	ComboboxGroup,
	ComboboxGroupLabel,
	ComboboxItem,
	ComboboxList,
	ComboboxProvider,
	Dialog as AriakitDialog,
} from '@ariakit/react';
import {
	forwardRef,
	useEffect,
	useId,
	useLayoutEffect,
	useMemo,
	useRef,
	useState,
} from 'react';
import type { KeyboardEvent, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { persistentElements } from '../../internal/overlay';
import { useHostDir } from '../../internal/useHostDir';
import { useControllableState } from '../../internal/useControllableState';
// The lazy `palette` chunk takes the core from the page's one copy (R81).
import {
	Button,
	IconSearch,
	IconTile,
	Kbd,
	Shortcut,
	Spinner,
	formatMessage,
	iconDefaults,
	useAnnounce,
	useMessages,
	usePortal,
} from '@editorialorbit/ui';
import './CommandPalette.css';
import type { OrbitIcon, TileTint } from '@editorialorbit/ui';

export type CommandScope = 'all' | 'tasks' | 'campaigns' | 'people';

export interface CommandResult {
	id: string;
	title: string;
	/** One status word (or a StatusPill). */
	status?: ReactNode;
	/** Small grey ref after the title ("TSK-123"); never first. */
	ref?: string;
	href?: string;
	/** A small pastel tile before the title (round 6): the kind of result. */
	icon?: OrbitIcon;
	tint?: TileTint;
}

export interface CommandResultGroup {
	/** `tasks`, `campaigns`, `people` … (scoped palettes keep only theirs). */
	id: string;
	label: string;
	results: CommandResult[];
}

export interface CommandAction {
	id: string;
	/** A verb: "New task", "Open the Plan calendar". */
	label: string;
	shortcut?: string[];
	/** A small pastel tile before the label (R869), e.g. the page it goes to. */
	icon?: OrbitIcon;
	tint?: TileTint;
	run: () => void;
}

export interface CommandPaletteProps {
	open?: boolean;
	onOpenChange?: ( open: boolean ) => void;
	search: (
		query: string,
		signal: AbortSignal
	) => Promise< CommandResultGroup[] >;
	/** Shown with an empty query as "Recently viewed" (6 at most). */
	recent?: CommandResult[];
	actions?: CommandAction[];
	scope?: CommandScope;
	placeholder?: string;
	onSelect?: ( result: CommandResult, newTab: boolean ) => void;
	/** Appended to `eo-command-palette`; the ref is forwarded to the dialog. */
	className?: string;
}

const DEBOUNCE = 150;
const SPINNER_DELAY = 300;

type Entry =
	| { kind: 'result'; result: CommandResult }
	| { kind: 'action'; action: CommandAction };

export const CommandPalette = forwardRef< HTMLDivElement, CommandPaletteProps >(
	function CommandPalette(
		{
			open,
			onOpenChange,
			search,
			recent = [],
			actions = [],
			scope = 'all',
			placeholder,
			onSelect,
			className,
		},
		ref
	) {
		const messages = useMessages();
		const announce = useAnnounce();
		const portalElement = usePortal();
		const { hostRef, dir } = useHostDir();
		const base = useId();
		const [ isOpen, setIsOpen ] = useControllableState( open, false );
		const setOpen = ( next: boolean ) => {
			setIsOpen( next );
			onOpenChange?.( next );
		};
		const [ query, setQuery ] = useState( '' );
		const [ groups, setGroups ] = useState< CommandResultGroup[] >( [] );
		const [ busy, setBusy ] = useState( false );
		const [ showSpinner, setShowSpinner ] = useState( false );
		const [ failed, setFailed ] = useState( false );
		const [ attempt, setAttempt ] = useState( 0 );
		const opener = useRef< HTMLElement | null >( null );

		// Ctrl/⌘ + K from anywhere, also inside text fields.
		const openRef = useRef( setOpen );
		openRef.current = setOpen;
		useEffect( () => {
			const onKey = ( event: globalThis.KeyboardEvent ) => {
				if (
					( event.ctrlKey || event.metaKey ) &&
					! event.altKey &&
					event.key.toLowerCase() === 'k'
				) {
					event.preventDefault();
					openRef.current( true );
				}
			};
			document.addEventListener( 'keydown', onKey );
			return () => document.removeEventListener( 'keydown', onKey );
		}, [] );

		useLayoutEffect( () => {
			if ( isOpen ) {
				const active = hostRef.current?.ownerDocument.activeElement;
				opener.current =
					active instanceof HTMLElement && active.tagName !== 'BODY'
						? active
						: null;
			} else {
				setQuery( '' );
			}
		}, [ isOpen, hostRef ] );

		const trimmed = query.trim();
		useEffect( () => {
			setFailed( false );
			if ( ! trimmed || ! isOpen ) {
				setGroups( [] );
				setBusy( false );
				return;
			}
			const controller = new AbortController();
			setBusy( true );
			const timer = setTimeout( () => {
				search( trimmed, controller.signal ).then(
					( found ) => {
						if ( controller.signal.aborted ) {
							return;
						}
						setGroups( found );
						setBusy( false );
					},
					() => {
						if ( controller.signal.aborted ) {
							return;
						}
						setFailed( true );
						setBusy( false );
					}
				);
			}, DEBOUNCE );
			return () => {
				clearTimeout( timer );
				controller.abort();
			};
		}, [ trimmed, isOpen, search, attempt ] );

		useEffect( () => {
			if ( ! busy ) {
				setShowSpinner( false );
				return;
			}
			const timer = setTimeout(
				() => setShowSpinner( true ),
				SPINNER_DELAY
			);
			return () => clearTimeout( timer );
		}, [ busy ] );

		const shownGroups = useMemo( () => {
			const list: Array< {
				id: string;
				label: string;
				entries: Entry[];
			} > = [];
			if ( ! trimmed ) {
				if ( recent.length && scope === 'all' ) {
					list.push( {
						id: 'recent',
						label: messages.recentlyViewed,
						entries: recent.slice( 0, 6 ).map( ( result ) => ( {
							kind: 'result',
							result,
						} ) ),
					} );
				}
			} else {
				groups
					.filter(
						( group ) => scope === 'all' || group.id === scope
					)
					.forEach( ( group ) => {
						if ( group.results.length ) {
							list.push( {
								id: group.id,
								label: group.label,
								entries: group.results.map( ( result ) => ( {
									kind: 'result',
									result,
								} ) ),
							} );
						}
					} );
			}
			const needle = trimmed.toLowerCase();
			const matching =
				scope === 'all'
					? actions.filter( ( action ) =>
							action.label.toLowerCase().includes( needle )
					  )
					: [];
			if ( matching.length ) {
				list.push( {
					id: 'actions',
					label: messages.actions,
					entries: matching.map( ( action ) => ( {
						kind: 'action',
						action,
					} ) ),
				} );
			}
			return list;
		}, [ trimmed, groups, recent, actions, scope, messages ] );

		const entries = useMemo( () => {
			const map = new Map< string, Entry >();
			shownGroups.forEach( ( group ) =>
				group.entries.forEach( ( entry, index ) =>
					map.set( `${ base }-${ group.id }-${ index }`, entry )
				)
			);
			return map;
		}, [ shownGroups, base ] );

		const resultCount = shownGroups.reduce(
			( sum, group ) =>
				sum +
				group.entries.filter( ( entry ) => entry.kind === 'result' )
					.length,
			0
		);
		useEffect( () => {
			if ( trimmed && ! busy && ! failed ) {
				announce(
					formatMessage( messages.resultCount, {
						count: resultCount,
					} ),
					'polite'
				);
			}
		}, [ trimmed, busy, failed, resultCount, announce, messages ] );

		const choose = ( entry: Entry | undefined, newTab: boolean ) => {
			if ( ! entry ) {
				return;
			}
			setOpen( false );
			if ( entry.kind === 'action' ) {
				entry.action.run();
			} else {
				onSelect?.( entry.result, newTab );
			}
		};

		const activeId = useRef< string | null >( null );
		const onInputKeyDown = ( event: KeyboardEvent< HTMLInputElement > ) => {
			if (
				event.key === 'Enter' &&
				( event.ctrlKey || event.metaKey ) &&
				activeId.current
			) {
				event.preventDefault();
				choose( entries.get( activeId.current ), true );
			}
		};

		const empty =
			!! trimmed && ! busy && ! failed && shownGroups.length === 0;

		return (
			<>
				<span ref={ hostRef } hidden />
				<AriakitDialog
					ref={ ref }
					open={ isOpen }
					onClose={ () => setOpen( false ) }
					portal
					portalElement={ portalElement ?? undefined }
					unmountOnHide
					hideOnEscape={ () => {
						if ( query ) {
							setQuery( '' );
							return false;
						}
						return true;
					} }
					getPersistentElements={ persistentElements }
					finalFocus={ opener }
					backdrop={
						<div className="eo-command-palette__backdrop" />
					}
					aria-label={ messages.search }
					dir={ dir }
					className={ cx( 'eo-command-palette', className ) }
				>
					<ComboboxProvider
						open
						value={ query }
						setValue={ setQuery }
						setActiveId={ ( id ) => {
							activeId.current = id ?? null;
						} }
						includesBaseElement={ false }
						focusLoop={ false }
					>
						<div className="eo-command-palette__search">
							<IconSearch
								{ ...iconDefaults }
								size={ 18 }
								className="eo-command-palette__search-icon"
							/>
							<Combobox
								autoSelect
								placeholder={
									placeholder ?? messages.searchPlaceholder
								}
								onKeyDown={ onInputKeyDown }
								className="eo-command-palette__input"
							/>
							{ showSpinner && <Spinner size="sm" /> }
							<Kbd
								variant="subtle"
								className="eo-command-palette__esc"
							>
								Esc
							</Kbd>
						</div>
						<ComboboxList
							className="eo-command-palette__list"
							aria-busy={ busy || undefined }
						>
							{ shownGroups.map( ( group ) => (
								<ComboboxGroup
									key={ group.id }
									className="eo-command-palette__group"
								>
									<ComboboxGroupLabel className="eo-command-palette__group-label">
										{ group.label }
									</ComboboxGroupLabel>
									{ group.entries.map( ( entry, index ) => {
										const id = `${ base }-${ group.id }-${ index }`;
										return (
											<ComboboxItem
												key={ id }
												id={ id }
												value={ id }
												setValueOnClick={ false }
												hideOnClick={ false }
												onClick={ ( event ) =>
													choose(
														entry,
														event.ctrlKey ||
															event.metaKey
													)
												}
												className="eo-option eo-command-palette__option"
											>
												{ entry.kind === 'result' ? (
													<>
														{ entry.result.icon && (
															<IconTile
																icon={
																	entry.result
																		.icon
																}
																tint={
																	entry.result
																		.tint
																}
																size="sm"
																className="eo-command-palette__tile"
															/>
														) }
														<span className="eo-option__label">
															{
																entry.result
																	.title
															}
														</span>
														{ entry.result
															.status && (
															<span className="eo-command-palette__status">
																{
																	entry.result
																		.status
																}
															</span>
														) }
														{ entry.result.ref && (
															<span className="eo-option__end eo-command-palette__ref">
																{
																	entry.result
																		.ref
																}
															</span>
														) }
													</>
												) : (
													<>
														{ entry.action.icon && (
															<IconTile
																icon={
																	entry.action
																		.icon
																}
																tint={
																	entry.action
																		.tint
																}
																size="sm"
																className="eo-command-palette__tile"
															/>
														) }
														<span className="eo-option__label">
															{
																entry.action
																	.label
															}
														</span>
														{ entry.action
															.shortcut && (
															<span className="eo-option__end">
																<Shortcut
																	keys={
																		entry
																			.action
																			.shortcut
																	}
																	variant="subtle"
																/>
															</span>
														) }
													</>
												) }
											</ComboboxItem>
										);
									} ) }
								</ComboboxGroup>
							) ) }
							{ empty && (
								<ComboboxItem
									disabled
									className="eo-floating-list__status eo-command-palette__status-row"
								>
									{ formatMessage( messages.noResultsFor, {
										query: trimmed,
									} ) }
								</ComboboxItem>
							) }
						</ComboboxList>
						{ failed && (
							<div
								role="alert"
								className="eo-command-palette__error"
							>
								<span>{ messages.searchFailed }</span>
								<Button
									size="sm"
									onClick={ () =>
										setAttempt( ( count ) => count + 1 )
									}
								>
									{ messages.tryAgain }
								</Button>
							</div>
						) }
						<div
							className="eo-command-palette__footer"
							aria-hidden="true"
						>
							<span>
								<Kbd variant="subtle">↑</Kbd>
								<Kbd variant="subtle">↓</Kbd>{ ' ' }
								{ messages.hintMove }
							</span>
							<span>
								<Kbd variant="subtle">Enter</Kbd>{ ' ' }
								{ messages.hintOpen }
							</span>
							<span>
								<Kbd variant="subtle">Esc</Kbd>{ ' ' }
								{ messages.hintClose }
							</span>
						</div>
					</ComboboxProvider>
				</AriakitDialog>
			</>
		);
	}
);
