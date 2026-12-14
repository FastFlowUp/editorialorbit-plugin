/**
 * Combobox (components/combobox.md): type to find and choose one or several values from
 * a long or remote list (people, teams, labels, campaigns).
 *
 * Built on Ariakit `Combobox`: the input is `role="combobox"` with
 * `aria-autocomplete="list"`; the list portals into the shared root and the active
 * option follows `aria-activedescendant`. Filtering ignores case and accents; the first
 * match is active, so `Enter` picks it (EO-DS-004, TC-DS-004e). `multiple` shows tokens:
 * `Enter` adds and keeps the list open, `Backspace` in an empty input removes the last
 * token and announces it, `←`/`→` move between tokens (TC-DS-004f). `options` may be a
 * loader: remote searches are debounced 200ms with a "Searching…" row and a retry row.
 */
import {
	Combobox as AriakitCombobox,
	ComboboxGroup,
	ComboboxGroupLabel,
	ComboboxItem,
	ComboboxItemCheck,
	ComboboxPopover,
	ComboboxProvider,
} from '@ariakit/react';
import { forwardRef, useEffect, useMemo, useRef, useState } from 'react';
import type { InputHTMLAttributes, KeyboardEvent, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useHostDir } from '../../internal/useHostDir';
import { useControllableState } from '../../internal/useControllableState';
import { useMergedRef } from '../../internal/useMergedRef';
import { IconCheck, IconClose, IconPlus, iconDefaults } from '../../icons';
import { useAnnounce, useMessages } from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import { usePortal } from '../../provider/usePortal';
import { Avatar } from '../../primitives/Avatar';
import { Spinner } from '../../primitives/Spinner';
import { groupOptions } from '../Select/Select';
import '../../internal/FloatingList.css';
import './Combobox.css';

export interface ComboboxOption {
	value: string;
	label: string;
	/** Role, team size or path, shown small after the label. */
	hint?: string;
	/** Options with the same group are listed under that label ("People", "Teams"). */
	group?: string;
	disabled?: boolean;
	/** `people` variant: a person (default) or a team. */
	kind?: 'person' | 'team';
	/** `people` variant: seeds the avatar tint (user or team ID). */
	avatarId?: number | string;
}

export type ComboboxLoader = (
	query: string,
	signal: AbortSignal
) => Promise< ComboboxOption[] >;

export interface ComboboxProps
	extends Omit<
		InputHTMLAttributes< HTMLInputElement >,
		'onChange' | 'value' | 'defaultValue' | 'size' | 'children'
	> {
	/** An array when `multiple`. */
	value?: string | string[];
	defaultValue?: string | string[];
	onChange?: ( value: string | string[] ) => void;
	/** A list, or `load(query)` for remote lists (debounced 200ms). */
	options: ComboboxOption[] | ComboboxLoader;
	multiple?: boolean;
	variant?: 'single' | 'multiple' | 'people' | 'inline';
	renderOption?: (
		option: ComboboxOption,
		state: { selected: boolean }
	) => ReactNode;
	/** Shows a "Create “…”" row; resolves with the new option, which is chosen. */
	onCreate?: ( query: string ) => Promise< ComboboxOption >;
	/** Tokens shown before "+N". */
	maxTokens?: number;
	placeholder?: string;
	invalid?: boolean;
	disabled?: boolean;
	size?: 'sm' | 'md';
	/** Appended to `eo-combobox`; the ref is forwarded to the input. */
	className?: string;
}

const DEBOUNCE = 200;
const MAX_SHOWN = 100;
const CREATE = '\u0000create';

/** Lower case without accents, so "pri" finds "Prïya". */
export const foldText = ( text: string ): string =>
	text
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase();

/** Options whose label (or hint) contains the query, ignoring case and accents. */
export function filterOptions(
	options: ComboboxOption[],
	query: string
): ComboboxOption[] {
	const needle = foldText( query.trim() );
	if ( ! needle ) {
		return options;
	}
	return options.filter( ( option ) =>
		foldText( `${ option.label } ${ option.hint ?? '' }` ).includes(
			needle
		)
	);
}

const asArray = ( value: string | string[] | undefined ): string[] => {
	if ( Array.isArray( value ) ) {
		return value;
	}
	return value ? [ value ] : [];
};

export const Combobox = forwardRef< HTMLInputElement, ComboboxProps >(
	function Combobox(
		{
			value,
			defaultValue,
			onChange,
			options,
			multiple: multipleProp,
			variant = 'single',
			renderOption,
			onCreate,
			maxTokens = 5,
			placeholder,
			invalid = false,
			disabled = false,
			size = 'md',
			className,
			onKeyDown,
			onBlur,
			...rest
		},
		forwardedRef
	) {
		const messages = useMessages();
		const announce = useAnnounce();
		const portalElement = usePortal();
		const { hostRef, dir } = useHostDir();
		const inputRef = useRef< HTMLInputElement | null >( null );
		const ref = useMergedRef( forwardedRef, inputRef );
		const tokensRef = useRef< HTMLSpanElement | null >( null );
		const multiple = multipleProp ?? variant === 'multiple';
		const remote = typeof options === 'function';

		const [ current, setCurrent ] = useControllableState<
			string | string[]
		>( value, defaultValue ?? ( multiple ? [] : '' ) );
		const selected = asArray( current );

		// Every option seen, so chosen values keep their labels after a remote search.
		const known = useRef( new Map< string, ComboboxOption >() );
		const remember = ( list: ComboboxOption[] ) =>
			list.forEach( ( option ) =>
				known.current.set( option.value, option )
			);
		if ( ! remote ) {
			remember( options );
		}
		const labelOf = ( key: string ) =>
			known.current.get( key )?.label ?? key;

		const singleLabel =
			! multiple && selected[ 0 ] ? labelOf( selected[ 0 ] ) : '';
		const [ query, setQuery ] = useState( singleLabel );
		const [ open, setOpen ] = useState( false );
		// Single: the input shows the chosen label; typing filters.
		const showsChosen = ! multiple && query === singleLabel;
		const typed = showsChosen ? '' : query;
		useEffect( () => {
			if ( ! multiple && ! open ) {
				setQuery( singleLabel );
			}
		}, [ singleLabel, multiple, open ] );

		// Remote options.
		const [ loaded, setLoaded ] = useState< ComboboxOption[] >( [] );
		const [ loading, setLoading ] = useState( false );
		const [ failed, setFailed ] = useState( false );
		const [ attempt, setAttempt ] = useState( 0 );
		useEffect( () => {
			if ( ! remote || ! open ) {
				return;
			}
			const controller = new AbortController();
			setLoading( true );
			setFailed( false );
			const timer = setTimeout( () => {
				( options as ComboboxLoader )( typed, controller.signal ).then(
					( list ) => {
						if ( controller.signal.aborted ) {
							return;
						}
						remember( list );
						setLoaded( list );
						setLoading( false );
					},
					() => {
						if ( controller.signal.aborted ) {
							return;
						}
						setFailed( true );
						setLoading( false );
					}
				);
			}, DEBOUNCE );
			return () => {
				clearTimeout( timer );
				controller.abort();
			};
			// `options` is a loader; a new function each render must not refetch.
			// eslint-disable-next-line react-hooks/exhaustive-deps
		}, [ remote, open, typed, attempt ] );

		const matches = useMemo(
			() =>
				remote
					? loaded
					: filterOptions( options as ComboboxOption[], typed ),
			[ remote, loaded, options, typed ]
		);
		const shown = matches.slice( 0, MAX_SHOWN );
		const exact = matches.some(
			( option ) => foldText( option.label ) === foldText( typed.trim() )
		);
		const showCreate = !! onCreate && !! typed.trim() && ! exact;

		useEffect( () => {
			if ( open && typed && ! loading ) {
				announce(
					formatMessage( messages.resultCount, {
						count: matches.length,
					} ),
					'polite'
				);
			}
		}, [ open, typed, loading, matches.length, announce, messages ] );

		const commit = ( next: string[] ) => {
			const result = multiple ? next : next[ 0 ] ?? '';
			setCurrent( result );
			onChange?.( result );
		};

		const choose = ( key: string ) => {
			if ( key === CREATE ) {
				const text = typed.trim();
				onCreate?.( text ).then( ( option ) => {
					remember( [ option ] );
					choose( option.value );
				} );
				return;
			}
			if ( multiple ) {
				commit(
					selected.includes( key )
						? selected.filter( ( entry ) => entry !== key )
						: [ ...selected, key ]
				);
				setQuery( '' );
			} else {
				commit( [ key ] );
				setQuery( labelOf( key ) );
				setOpen( false );
			}
		};

		const remove = ( key: string, focusInput = true ) => {
			commit( selected.filter( ( entry ) => entry !== key ) );
			announce(
				formatMessage( messages.removedItem, {
					label: labelOf( key ),
				} ),
				'polite'
			);
			if ( focusInput ) {
				inputRef.current?.focus();
			}
		};

		const tokenButtons = () =>
			Array.from(
				tokensRef.current?.querySelectorAll< HTMLButtonElement >(
					'.eo-combobox__token-remove'
				) ?? []
			);

		const handleKeyDown = ( event: KeyboardEvent< HTMLInputElement > ) => {
			onKeyDown?.( event );
			if ( event.defaultPrevented || ! multiple || disabled ) {
				return;
			}
			const input = event.currentTarget;
			const atStart =
				input.selectionStart === 0 && input.selectionEnd === 0;
			if ( event.key === 'Backspace' && ! query && selected.length ) {
				event.preventDefault();
				remove( selected[ selected.length - 1 ] );
			} else if (
				event.key === ( dir === 'rtl' ? 'ArrowRight' : 'ArrowLeft' ) &&
				atStart
			) {
				const buttons = tokenButtons();
				if ( buttons.length ) {
					event.preventDefault();
					buttons[ buttons.length - 1 ].focus();
				}
			}
		};

		const handleTokenKey = (
			event: KeyboardEvent< HTMLButtonElement >,
			key: string
		) => {
			const buttons = tokenButtons();
			const index = buttons.indexOf( event.currentTarget );
			const back = dir === 'rtl' ? 'ArrowRight' : 'ArrowLeft';
			const forward = dir === 'rtl' ? 'ArrowLeft' : 'ArrowRight';
			if ( event.key === back ) {
				event.preventDefault();
				buttons[ Math.max( 0, index - 1 ) ]?.focus();
			} else if ( event.key === forward ) {
				event.preventDefault();
				( buttons[ index + 1 ] ?? inputRef.current )?.focus();
			} else if ( event.key === 'Backspace' || event.key === 'Delete' ) {
				event.preventDefault();
				remove( key );
			}
		};

		const ariaInvalid =
			( rest as Record< string, unknown > )[ 'aria-invalid' ] ?? invalid;
		const visibleTokens = selected.slice( 0, maxTokens );
		const hiddenCount = selected.length - visibleTokens.length;

		const optionContent = (
			option: ComboboxOption,
			isSelected: boolean
		) => {
			if ( renderOption ) {
				return renderOption( option, { selected: isSelected } );
			}
			return (
				<>
					{ variant === 'people' && (
						<Avatar
							name={ option.label }
							id={ option.avatarId ?? option.value }
							kind={ option.kind }
							size="sm"
							decorative
						/>
					) }
					<span className="eo-option__text">
						<span className="eo-option__label">
							{ option.label }
						</span>
					</span>
					{ option.hint && (
						<span className="eo-option__hint">{ option.hint }</span>
					) }
				</>
			);
		};

		const renderItem = ( option: ComboboxOption ) => {
			const isSelected = selected.includes( option.value );
			return (
				<ComboboxItem
					key={ option.value }
					value={ option.value }
					disabled={ option.disabled }
					setValueOnClick={ false }
					hideOnClick={ ! multiple }
					onClick={ () => choose( option.value ) }
					className={ cx(
						'eo-option',
						'eo-combobox__option',
						variant === 'people' && 'eo-combobox__option--people'
					) }
				>
					{ optionContent( option, isSelected ) }
					<ComboboxItemCheck
						checked={ isSelected }
						className="eo-option__check eo-combobox__check"
					>
						<IconCheck { ...iconDefaults } />
					</ComboboxItemCheck>
				</ComboboxItem>
			);
		};

		// Status rows are options too (disabled, or Try again), so the listbox always has
		// an option child (axe `aria-required-children`) and the keyboard reaches retry.
		let status: ReactNode = null;
		if ( loading ) {
			status = (
				<ComboboxItem
					disabled
					className="eo-floating-list__status eo-combobox__status"
				>
					<Spinner size="sm" />
					{ messages.searching }
				</ComboboxItem>
			);
		} else if ( failed ) {
			status = (
				<ComboboxItem
					setValueOnClick={ false }
					hideOnClick={ false }
					onClick={ () => setAttempt( ( count ) => count + 1 ) }
					className="eo-option eo-combobox__error"
				>
					<span className="eo-option__label" role="alert">
						{ messages.loadFailed }
					</span>
					<span className="eo-option__end eo-combobox__retry">
						{ messages.tryAgain }
					</span>
				</ComboboxItem>
			);
		} else if ( ! shown.length && ! showCreate ) {
			status = (
				<ComboboxItem
					disabled
					className="eo-floating-list__status eo-combobox__status"
				>
					{ typed.trim()
						? formatMessage( messages.noResultsFor, {
								query: typed.trim(),
						  } )
						: messages.noResults }
				</ComboboxItem>
			);
		}

		return (
			<ComboboxProvider
				value={ query }
				setValue={ setQuery }
				open={ open }
				setOpen={ setOpen }
				selectedValue={ multiple ? selected : selected[ 0 ] ?? '' }
				placement="bottom-start"
				rtl={ dir === 'rtl' }
			>
				<span ref={ hostRef } hidden />
				<div
					className={ cx(
						'eo-combobox',
						`eo-combobox--${ variant }`,
						`eo-combobox--${ size }`,
						multiple && 'eo-combobox--tokens',
						className
					) }
					data-invalid={ ariaInvalid ? '' : undefined }
					data-disabled={ disabled ? '' : undefined }
				>
					{ multiple && selected.length > 0 && (
						<span ref={ tokensRef } className="eo-combobox__tokens">
							{ visibleTokens.map( ( key ) => (
								<span
									key={ key }
									className="eo-combobox__token"
								>
									<span className="eo-combobox__token-label">
										{ labelOf( key ) }
									</span>
									{ ! disabled && (
										<button
											type="button"
											tabIndex={ -1 }
											className="eo-combobox__token-remove"
											aria-label={ formatMessage(
												messages.removeItem,
												{ label: labelOf( key ) }
											) }
											onClick={ () => remove( key ) }
											onKeyDown={ ( event ) =>
												handleTokenKey( event, key )
											}
										>
											<IconClose
												{ ...iconDefaults }
												size={ 12 }
											/>
										</button>
									) }
								</span>
							) ) }
							{ hiddenCount > 0 && (
								<span className="eo-combobox__more">
									{ formatMessage( messages.moreTokens, {
										count: hiddenCount,
									} ) }
								</span>
							) }
						</span>
					) }
					<AriakitCombobox
						ref={ ref }
						autoSelect
						disabled={ disabled }
						placeholder={ placeholder }
						onKeyDown={ handleKeyDown }
						onBlur={ ( event ) => {
							onBlur?.( event );
							if ( ! multiple ) {
								setQuery( singleLabel );
							}
						} }
						className="eo-combobox__input"
						{ ...rest }
						aria-invalid={ ariaInvalid ? true : undefined }
					/>
				</div>
				<ComboboxPopover
					portal
					portalElement={ portalElement ?? undefined }
					preserveTabOrder={ false }
					unmountOnHide
					sameWidth
					gutter={ 4 }
					dir={ dir }
					aria-busy={ loading || undefined }
					className="eo-floating-list eo-combobox__list"
				>
					{ status }
					{ ! loading &&
						! failed &&
						groupOptions( shown ).map( ( group, index ) =>
							group.label ? (
								<ComboboxGroup key={ group.label }>
									<ComboboxGroupLabel className="eo-floating-list__group-label">
										{ group.label }
									</ComboboxGroupLabel>
									{ group.options.map( renderItem ) }
								</ComboboxGroup>
							) : (
								<div key={ `ungrouped-${ index }` }>
									{ group.options.map( renderItem ) }
								</div>
							)
						) }
					{ ! loading && ! failed && showCreate && (
						<ComboboxItem
							value={ CREATE }
							setValueOnClick={ false }
							hideOnClick={ ! multiple }
							onClick={ () => choose( CREATE ) }
							className="eo-option eo-combobox__create"
						>
							<IconPlus
								{ ...iconDefaults }
								className="eo-option__icon"
							/>
							<span className="eo-option__label">
								{ formatMessage( messages.createOption, {
									query: typed.trim(),
								} ) }
							</span>
						</ComboboxItem>
					) }
				</ComboboxPopover>
			</ComboboxProvider>
		);
	}
);
