/**
 * FilterBar, FilterChip and FilterPanel (components/filter-bar.md): one quiet row that
 * narrows a view: search, the active filters as chips, "+ Add filter", "Clear filters"
 * and an optional Filters panel (a Drawer) with every filter grouped.
 *
 * Controlled: `value` is `{ [filterId]: FilterValue }` and the screen writes it to the
 * URL. The bar is `role="search"`; each chip is a button ("Status: In review, change")
 * that opens its value editor in a Popover, with a ✕ ("Remove Status filter");
 * `Backspace`/`Delete` on a chip removes it. "Clear filters" calls `onChange({})` once,
 * moves focus to "Add filter" and announces "Filters cleared" (TC-DS-007e). `/` focuses
 * the search (debounced 250ms) and `F` opens the panel when focus isn't in a text field
 * (neither when `OrbitProvider shortcutsEnabled` is false, WCAG 2.1.4).
 * Under 600px the chips fold into the Filters button.
 *
 * Date ranges: the date picker lives in the lazy `date` chunk, so a `date-range` filter
 * takes its editor from `renderEditor` (the screen passes DatePicker from
 * `@editorialorbit/ui/date`); without one it falls back to two text fields.
 */
import { forwardRef, useEffect, useRef, useState } from 'react';
import type {
	HTMLAttributes,
	KeyboardEvent as ReactKeyboardEvent,
	ReactNode,
} from 'react';
import {
	Button,
	Checkbox,
	Combobox,
	Drawer,
	FormField,
	IconClose,
	IconFilters,
	IconPlus,
	Input,
	Menu,
	Popover,
	RadioGroup,
	filterOptions,
	formatMessage,
	iconDefaults,
	useAnnounce,
	useDateAdapter,
	useMessages,
	useOrbit,
} from '@editorialorbit/ui';
import type {
	ComboboxLoader,
	ComboboxOption,
	DateAdapter,
	MenuEntry,
	MenuItemDef,
	OrbitMessages,
} from '@editorialorbit/ui';
import { cx } from '../../internal/cx';
import { useMergedRef } from '../../internal/useMergedRef';
import './FilterBar.css';

export type FilterType =
	| 'single'
	| 'multiple'
	| 'person'
	| 'date-range'
	| 'boolean'
	| 'number-range';

export interface FilterRange< T > {
	from?: T;
	to?: T;
}

export type FilterValue =
	| string
	| string[]
	| boolean
	| FilterRange< string >
	| FilterRange< number >;

export interface FilterEditorProps {
	value: FilterValue | undefined;
	onChange: ( value: FilterValue | undefined ) => void;
	filter: FilterDef;
}

export interface FilterDef {
	id: string;
	/** The field name: "Status", "Campaign". */
	label: string;
	type: FilterType;
	options?: ComboboxOption[];
	/** Remote options (people, campaigns): debounced search with its own error row. */
	loadOptions?: ComboboxLoader;
	/** Panel section: "Status", "People", "Campaign", "Labels", "Dates", "Sites". */
	group?: string;
	/** A custom value editor; `date-range` filters pass DatePicker here. */
	renderEditor?: ( props: FilterEditorProps ) => ReactNode;
	/** The chip's value text, when the default isn't right. */
	formatValue?: ( value: FilterValue ) => string;
}

export interface FilterBarProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'onChange' > {
	filters: FilterDef[];
	value: Record< string, FilterValue >;
	onChange: ( value: Record< string, FilterValue > ) => void;
	search?: string;
	onSearchChange?: ( search: string ) => void;
	/** "Search tasks". */
	searchPlaceholder?: string;
	/** Show the Filters panel trigger ("Filters (3)"). */
	panel?: boolean;
	/** `compact`: chips only, search hidden. */
	variant?: 'bar' | 'compact';
	onClear?: () => void;
	/** Announced after changes ("12 results"). */
	resultCount?: number;
	/** Appended to `eo-filter-bar`; the ref is forwarded to the root. */
	className?: string;
}

const SEARCH_DEBOUNCE = 250;
const CHECKBOX_SEARCH_OVER = 8;

/**
 * Whether a value means "no filter".
 * @param value
 */
export function isEmptyFilterValue( value: FilterValue | undefined ): boolean {
	if ( value === undefined || value === '' || value === false ) {
		return true;
	}
	if ( Array.isArray( value ) ) {
		return value.length === 0;
	}
	if ( typeof value === 'object' ) {
		return (
			( value.from === undefined || value.from === '' ) &&
			( value.to === undefined || value.to === '' )
		);
	}
	return false;
}

const isTextField = ( element: Element | null ) =>
	!! element &&
	( element.tagName === 'TEXTAREA' ||
		element.tagName === 'SELECT' ||
		( element as HTMLElement ).isContentEditable ||
		( element.tagName === 'INPUT' &&
			! [ 'checkbox', 'radio', 'button', 'submit' ].includes(
				( element as HTMLInputElement ).type
			) ) );

function rangeText(
	range: FilterRange< string | number >,
	format: ( part: string | number ) => string
) {
	const from =
		range.from === undefined || range.from === ''
			? ''
			: format( range.from );
	const to =
		range.to === undefined || range.to === '' ? '' : format( range.to );
	if ( from && to ) {
		return `${ from } – ${ to }`;
	}
	return from ? `≥ ${ from }` : `≤ ${ to }`;
}

/**
 * The chip's value text: "In review", "2 selected", "1 Nov – 9 Nov".
 * @param filter
 * @param value
 * @param messages
 * @param dates
 * @param labelOf
 */
export function filterValueText(
	filter: FilterDef,
	value: FilterValue,
	messages: OrbitMessages,
	dates: DateAdapter,
	labelOf: ( key: string ) => string = ( key ) => key
): string {
	if ( filter.formatValue ) {
		return filter.formatValue( value );
	}
	if ( Array.isArray( value ) ) {
		return value.length === 1
			? labelOf( value[ 0 ] )
			: formatMessage( messages.selectedCount, { count: value.length } );
	}
	if ( typeof value === 'string' ) {
		return labelOf( value );
	}
	if ( typeof value === 'object' ) {
		return rangeText( value, ( part ) =>
			filter.type === 'date-range' &&
			/^\d{4}-\d{2}-\d{2}/.test( String( part ) )
				? dates.format( `${ String( part ).slice( 0, 10 ) }T12:00:00` )
				: String( part )
		);
	}
	return '';
}

interface EditorProps extends FilterEditorProps {
	remember: ( options: ComboboxOption[] ) => void;
}

/**
 * The value editor of one filter, inside its chip's Popover or the panel.
 * @param root0
 * @param root0.filter
 * @param root0.value
 * @param root0.onChange
 * @param root0.remember
 */
function FilterEditor( { filter, value, onChange, remember }: EditorProps ) {
	const messages = useMessages();
	const [ query, setQuery ] = useState( '' );
	if ( filter.renderEditor ) {
		return <>{ filter.renderEditor( { filter, value, onChange } ) }</>;
	}
	const options = filter.options ?? [];
	const loader: ComboboxLoader | undefined = filter.loadOptions
		? ( text, signal ) =>
				filter.loadOptions!( text, signal ).then( ( list ) => {
					remember( list );
					return list;
				} )
		: undefined;

	switch ( filter.type ) {
		case 'person':
			return (
				<Combobox
					aria-label={ filter.label }
					variant="people"
					multiple
					options={ loader ?? options }
					value={ Array.isArray( value ) ? value : [] }
					onChange={ ( next ) => onChange( next as string[] ) }
				/>
			);
		case 'single':
			if ( loader ) {
				return (
					<Combobox
						aria-label={ filter.label }
						options={ loader }
						value={ typeof value === 'string' ? value : '' }
						onChange={ ( next ) => onChange( next as string ) }
					/>
				);
			}
			return (
				<RadioGroup
					label={ filter.label }
					className="eo-filter-bar__group-label"
					options={ options }
					value={ typeof value === 'string' ? value : '' }
					onChange={ onChange }
				/>
			);
		case 'multiple': {
			if ( loader ) {
				return (
					<Combobox
						aria-label={ filter.label }
						multiple
						options={ loader }
						value={ Array.isArray( value ) ? value : [] }
						onChange={ ( next ) => onChange( next as string[] ) }
					/>
				);
			}
			const chosen = Array.isArray( value ) ? value : [];
			const shown = filterOptions( options, query );
			return (
				<div className="eo-filter-bar__checks">
					{ options.length > CHECKBOX_SEARCH_OVER && (
						<Input
							variant="search"
							size="sm"
							width="full"
							aria-label={ messages.filterSearchOptions }
							placeholder={ messages.filterSearchOptions }
							value={ query }
							onChange={ setQuery }
						/>
					) }
					<fieldset className="eo-filter-bar__fieldset">
						<legend className="eo-visually-hidden">
							{ filter.label }
						</legend>
						{ shown.map( ( option ) => (
							<Checkbox
								key={ option.value }
								label={ option.label }
								checked={ chosen.includes( option.value ) }
								disabled={ option.disabled }
								onChange={ ( checked ) =>
									onChange(
										checked
											? [ ...chosen, option.value ]
											: chosen.filter(
													( entry ) =>
														entry !== option.value
											  )
									)
								}
							/>
						) ) }
						{ ! shown.length && (
							<p className="eo-filter-bar__none">
								{ messages.noResults }
							</p>
						) }
					</fieldset>
				</div>
			);
		}
		case 'boolean':
			return (
				<Checkbox
					label={ filter.label }
					checked={ value === true }
					onChange={ ( checked ) => onChange( checked || undefined ) }
				/>
			);
		default: {
			// Ranges: number-range, and date-range without a DatePicker editor.
			const range =
				value && typeof value === 'object' && ! Array.isArray( value )
					? ( value as FilterRange< string | number > )
					: {};
			const numeric = filter.type === 'number-range';
			const set = ( key: 'from' | 'to', text: string ) => {
				let part: string | number | undefined =
					text.trim() || undefined;
				if ( numeric && part !== undefined ) {
					part = Number.isFinite( Number( part ) )
						? Number( part )
						: undefined;
				}
				const next = { ...range, [ key ]: part };
				onChange(
					isEmptyFilterValue( next as FilterValue )
						? undefined
						: ( next as FilterValue )
				);
			};
			return (
				<div className="eo-filter-bar__range">
					{ ( [ 'from', 'to' ] as const ).map( ( key ) => (
						<FormField
							key={ key }
							label={
								key === 'from'
									? messages.filterFrom
									: messages.filterTo
							}
						>
							<Input
								size="sm"
								width="full"
								type={ numeric ? 'number' : 'text' }
								placeholder={
									numeric ? undefined : 'YYYY-MM-DD'
								}
								defaultValue={
									range[ key ] === undefined
										? ''
										: String( range[ key ] )
								}
								onChange={ ( text ) => set( key, text ) }
							/>
						</FormField>
					) ) }
				</div>
			);
		}
	}
}

export interface FilterChipProps {
	filter: FilterDef;
	value: FilterValue | undefined;
	onChange: ( value: FilterValue | undefined ) => void;
	onRemove: () => void;
	/** The chip text's labels for remote option values. */
	labelOf?: ( key: string ) => string;
	open?: boolean;
	onOpenChange?: ( open: boolean ) => void;
	remember?: ( options: ComboboxOption[] ) => void;
}

/**
 * One active filter: "Status: In review" opens its editor; ✕ removes it.
 * @param root0
 * @param root0.filter
 * @param root0.value
 * @param root0.onChange
 * @param root0.onRemove
 * @param root0.labelOf
 * @param root0.open
 * @param root0.onOpenChange
 * @param root0.remember
 */
export function FilterChip( {
	filter,
	value,
	onChange,
	onRemove,
	labelOf,
	open,
	onOpenChange,
	remember = () => {},
}: FilterChipProps ) {
	const messages = useMessages();
	const dates = useDateAdapter();
	const known = new Map(
		( filter.options ?? [] ).map( ( option ) => [
			option.value,
			option.label,
		] )
	);
	const text =
		value === undefined || isEmptyFilterValue( value )
			? ''
			: filterValueText(
					filter,
					value,
					messages,
					dates,
					( key ) => known.get( key ) ?? labelOf?.( key ) ?? key
			  );
	const boolean = filter.type === 'boolean';
	const content = (
		<>
			<b className="eo-filter-chip__field">
				{ boolean || ! text ? filter.label : `${ filter.label }:` }
			</b>
			{ ! boolean && text && (
				<span className="eo-filter-chip__value">{ ` ${ text }` }</span>
			) }
		</>
	);
	const name = boolean
		? filter.label
		: formatMessage( messages.filterChange, {
				label: filter.label,
				value: text,
		  } );
	const removeKeys = ( event: ReactKeyboardEvent ) => {
		if ( event.key === 'Backspace' || event.key === 'Delete' ) {
			event.preventDefault();
			onRemove();
		}
	};

	return (
		<span className="eo-filter-chip" data-filter={ filter.id }>
			{ boolean ? (
				<span className="eo-filter-chip__button eo-filter-chip__button--static">
					{ content }
				</span>
			) : (
				<Popover
					title={ filter.label }
					size="sm"
					open={ open }
					onOpenChange={ onOpenChange }
					trigger={
						<button
							type="button"
							className="eo-filter-chip__button"
							aria-label={ name }
							onKeyDown={ removeKeys }
						>
							{ content }
						</button>
					}
				>
					<FilterEditor
						filter={ filter }
						value={ value }
						onChange={ onChange }
						remember={ remember }
					/>
				</Popover>
			) }
			<button
				type="button"
				className="eo-filter-chip__remove"
				aria-label={ formatMessage( messages.filterRemove, {
					label: filter.label,
				} ) }
				onClick={ onRemove }
				onKeyDown={ removeKeys }
			>
				<IconClose { ...iconDefaults } size={ 12 } />
			</button>
		</span>
	);
}

export interface FilterPanelProps {
	open: boolean;
	onOpenChange: ( open: boolean ) => void;
	filters: FilterDef[];
	value: Record< string, FilterValue >;
	onChange: ( value: Record< string, FilterValue > ) => void;
	remember?: ( options: ComboboxOption[] ) => void;
}

/**
 * Every filter, grouped (Status, People, Campaign…), each section with its own Clear.
 * @param root0
 * @param root0.open
 * @param root0.onOpenChange
 * @param root0.filters
 * @param root0.value
 * @param root0.onChange
 * @param root0.remember
 */
export function FilterPanel( {
	open,
	onOpenChange,
	filters,
	value,
	onChange,
	remember = () => {},
}: FilterPanelProps ) {
	const messages = useMessages();
	const groups = new Map< string, FilterDef[] >();
	filters.forEach( ( filter ) => {
		const key = filter.group ?? filter.label;
		groups.set( key, [ ...( groups.get( key ) ?? [] ), filter ] );
	} );
	const set = ( id: string, next: FilterValue | undefined ) => {
		const copy = { ...value };
		if ( next === undefined || isEmptyFilterValue( next ) ) {
			delete copy[ id ];
		} else {
			copy[ id ] = next;
		}
		onChange( copy );
	};
	return (
		<Drawer
			open={ open }
			onOpenChange={ onOpenChange }
			title={ messages.filters }
			size="sm"
			// Filters apply as they change: closing has nothing to discard.
			guardChanges={ false }
		>
			<div className="eo-filter-panel">
				{ Array.from( groups, ( [ group, members ] ) => {
					const active = members.some(
						( filter ) => ! isEmptyFilterValue( value[ filter.id ] )
					);
					return (
						<section
							className="eo-filter-panel__section"
							key={ group }
						>
							<div className="eo-filter-panel__header">
								<h3 className="eo-filter-panel__title">
									{ group }
								</h3>
								{ active && (
									<Button
										variant="link"
										size="sm"
										aria-label={ formatMessage(
											messages.filterClearGroup,
											{ label: group }
										) }
										onClick={ () => {
											const copy = { ...value };
											members.forEach(
												( filter ) =>
													delete copy[ filter.id ]
											);
											onChange( copy );
										} }
									>
										{ messages.clear }
									</Button>
								) }
							</div>
							{ members.map( ( filter ) => (
								<div
									className="eo-filter-panel__filter"
									key={ filter.id }
								>
									{ members.length > 1 &&
										filter.type !== 'boolean' && (
											<p className="eo-filter-panel__label">
												{ filter.label }
											</p>
										) }
									<FilterEditor
										filter={ filter }
										value={ value[ filter.id ] }
										onChange={ ( next ) =>
											set( filter.id, next )
										}
										remember={ remember }
									/>
								</div>
							) ) }
						</section>
					);
				} ) }
			</div>
		</Drawer>
	);
}

export const FilterBar = forwardRef< HTMLDivElement, FilterBarProps >(
	function FilterBar(
		{
			filters,
			value,
			onChange,
			search,
			onSearchChange,
			searchPlaceholder,
			panel = false,
			variant = 'bar',
			onClear,
			resultCount,
			className,
			'aria-label': ariaLabel,
			...rest
		},
		forwardedRef
	) {
		const messages = useMessages();
		const announce = useAnnounce();
		// Off in the user's profile: `/` and `F` do nothing (WCAG 2.1.4).
		const { shortcutsEnabled } = useOrbit();
		const root = useRef< HTMLDivElement | null >( null );
		const ref = useMergedRef( forwardedRef, root );
		const addRef = useRef< HTMLButtonElement | null >( null );
		const searchRef = useRef< HTMLInputElement | null >( null );
		const [ openId, setOpenId ] = useState< string | null >( null );
		// A filter just picked from "Add filter": it has a chip before it has a value.
		const [ pendingId, setPendingId ] = useState< string | null >( null );
		const [ panelOpen, setPanelOpen ] = useState( false );

		// Labels of remote options seen in any editor, for the chip text.
		const labels = useRef( new Map< string, string >() );
		const remember = ( list: ComboboxOption[] ) =>
			list.forEach( ( option ) =>
				labels.current.set( option.value, option.label )
			);
		const labelOf = ( key: string ) => labels.current.get( key ) ?? key;

		// Search: local text, debounced out.
		const [ text, setText ] = useState( search ?? '' );
		useEffect( () => setText( search ?? '' ), [ search ] );
		useEffect( () => {
			if ( text === ( search ?? '' ) ) {
				return;
			}
			const timer = setTimeout(
				() => onSearchChange?.( text ),
				SEARCH_DEBOUNCE
			);
			return () => clearTimeout( timer );
			// Only the typed text restarts the timer.
			// eslint-disable-next-line react-hooks/exhaustive-deps
		}, [ text ] );

		const activeIds = filters
			.filter( ( filter ) => ! isEmptyFilterValue( value[ filter.id ] ) )
			.map( ( filter ) => filter.id );
		const chipIds =
			pendingId && ! activeIds.includes( pendingId )
				? [ ...activeIds, pendingId ]
				: activeIds;
		const showSearch = variant === 'bar' && !! onSearchChange;

		// "/" focuses the search and "F" opens the panel, outside text fields, unless
		// single-key shortcuts are turned off (`OrbitProvider shortcutsEnabled`).
		useEffect( () => {
			const doc = root.current?.ownerDocument;
			if ( ! doc || ! shortcutsEnabled ) {
				return;
			}
			const onKeyDown = ( event: KeyboardEvent ) => {
				if (
					event.defaultPrevented ||
					event.ctrlKey ||
					event.metaKey ||
					event.altKey ||
					isTextField( doc.activeElement ) ||
					doc.activeElement?.closest( '[role="dialog"]' )
				) {
					return;
				}
				if ( event.key === '/' && showSearch ) {
					event.preventDefault();
					searchRef.current?.focus();
				} else if (
					( event.key === 'f' || event.key === 'F' ) &&
					panel
				) {
					event.preventDefault();
					setPanelOpen( true );
				}
			};
			doc.addEventListener( 'keydown', onKeyDown );
			return () => doc.removeEventListener( 'keydown', onKeyDown );
		}, [ showSearch, panel, shortcutsEnabled ] );

		// The result count is announced after a change (not on the first render).
		const lastCount = useRef( resultCount );
		useEffect( () => {
			if (
				resultCount !== undefined &&
				lastCount.current !== resultCount
			) {
				announce(
					formatMessage( messages.resultCount, {
						count: resultCount,
					} ),
					'polite'
				);
			}
			lastCount.current = resultCount;
		}, [ resultCount, announce, messages ] );

		const set = ( id: string, next: FilterValue | undefined ) => {
			const copy = { ...value };
			if ( next === undefined || isEmptyFilterValue( next ) ) {
				delete copy[ id ];
			} else {
				copy[ id ] = next;
			}
			onChange( copy );
		};

		const focusAdd = () => setTimeout( () => addRef.current?.focus(), 0 );

		const remove = ( id: string ) => {
			if ( pendingId === id ) {
				setPendingId( null );
			}
			setOpenId( null );
			if ( ! isEmptyFilterValue( value[ id ] ) ) {
				set( id, undefined );
			}
			focusAdd();
		};

		const clear = () => {
			setPendingId( null );
			setOpenId( null );
			onChange( {} );
			onClear?.();
			announce( messages.filtersCleared, 'polite' );
			addRef.current?.focus();
		};

		const add = ( filter: FilterDef ) => {
			if ( filter.type === 'boolean' ) {
				set( filter.id, true );
				return;
			}
			setPendingId( filter.id );
			// Opens once the chip (its trigger) has mounted.
			setTimeout( () => setOpenId( filter.id ), 0 );
		};

		const toItem = ( filter: FilterDef ): MenuItemDef => ( {
			id: filter.id,
			label: filter.label,
			onSelect: () => add( filter ),
		} );
		const available = filters.filter(
			( filter ) => ! chipIds.includes( filter.id )
		);
		const grouped = new Map< string, FilterDef[] >();
		available.forEach( ( filter ) => {
			const key = filter.group ?? '';
			grouped.set( key, [ ...( grouped.get( key ) ?? [] ), filter ] );
		} );
		const menuItems: MenuEntry[] =
			grouped.size > 1
				? Array.from( grouped, ( [ group, members ] ) =>
						group
							? { group, items: members.map( toItem ) }
							: members.map( toItem )
				  ).flat()
				: available.map( toItem );

		return (
			<div
				ref={ ref }
				role="search"
				aria-label={ ariaLabel ?? messages.filters }
				className={ cx(
					'eo-filter-bar',
					`eo-filter-bar--${ variant }`,
					activeIds.length > 0 && 'eo-filter-bar--active',
					className
				) }
				{ ...rest }
			>
				{ showSearch && (
					<Input
						ref={ searchRef }
						variant="search"
						size="sm"
						className="eo-filter-bar__search"
						aria-label={ searchPlaceholder ?? messages.search }
						placeholder={ searchPlaceholder }
						value={ text }
						onChange={ setText }
					/>
				) }
				<div className="eo-filter-bar__chips">
					{ chipIds.map( ( id ) => {
						const filter = filters.find(
							( entry ) => entry.id === id
						) as FilterDef;
						return (
							<FilterChip
								key={ id }
								filter={ filter }
								value={ value[ id ] }
								onChange={ ( next ) => set( id, next ) }
								onRemove={ () => remove( id ) }
								labelOf={ labelOf }
								remember={ remember }
								open={ openId === id }
								onOpenChange={ ( open ) => {
									setOpenId( open ? id : null );
									if ( ! open && pendingId === id ) {
										setPendingId( null );
										if (
											isEmptyFilterValue( value[ id ] )
										) {
											focusAdd();
										}
									}
								} }
							/>
						);
					} ) }
					{ menuItems.length > 0 && (
						<Menu
							items={ menuItems }
							trigger={
								<button
									ref={ addRef }
									type="button"
									className="eo-filter-bar__add"
								>
									<IconPlus { ...iconDefaults } size={ 14 } />
									{ messages.addFilter }
								</button>
							}
						/>
					) }
					{ activeIds.length > 0 && (
						<Button
							variant="tertiary"
							size="sm"
							className="eo-filter-bar__clear"
							onClick={ clear }
						>
							{ messages.clearFilters }
						</Button>
					) }
				</div>
				<Button
					size="sm"
					variant="tertiary"
					icon={ IconFilters }
					className={ cx(
						'eo-filter-bar__panel-trigger',
						panel && 'eo-filter-bar__panel-trigger--always'
					) }
					aria-haspopup="dialog"
					aria-expanded={ panelOpen }
					onClick={ () => setPanelOpen( true ) }
				>
					{ activeIds.length
						? formatMessage( messages.filtersCount, {
								count: activeIds.length,
						  } )
						: messages.filters }
				</Button>
				<FilterPanel
					open={ panelOpen }
					onOpenChange={ setPanelOpen }
					filters={ filters }
					value={ value }
					onChange={ onChange }
					remember={ remember }
				/>
			</div>
		);
	}
);
