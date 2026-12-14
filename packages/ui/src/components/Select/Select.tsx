/**
 * Select (components/select.md): choose one value from a short list.
 *
 * Built on Ariakit `Select`: the trigger is `role="combobox"` with
 * `aria-haspopup="listbox"`; the list portals into the shared root (wp-admin CSS can't
 * reach it). `Enter`, `Space`, `↓`, `↑` open it on the selected option; arrows,
 * `Home`/`End` and typed letters move; `Enter` chooses; `Esc` closes and returns focus
 * (EO-DS-004, TC-DS-004i). Inside a FormField it takes the field's label and help.
 */
import {
	Select as AriakitSelect,
	SelectGroup,
	SelectGroupLabel,
	SelectItem,
	SelectItemCheck,
	SelectPopover,
	SelectProvider,
} from '@ariakit/react';
import { forwardRef } from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useHostDir } from '../../internal/useHostDir';
import { useControllableState } from '../../internal/useControllableState';
import { IconCheck, IconChevronDown, iconDefaults } from '../../icons';
import { useMessages } from '../../provider/OrbitProvider';
import { usePortal } from '../../provider/usePortal';
import { Spinner } from '../../primitives/Spinner';
import '../../internal/FloatingList.css';
import './Select.css';

export interface SelectOption {
	value: string;
	label: string;
	description?: string;
	disabled?: boolean;
	/** Options with the same group are listed under that label. */
	group?: string;
}

export interface SelectProps
	extends Omit<
		HTMLAttributes< HTMLButtonElement >,
		'onChange' | 'defaultValue' | 'children'
	> {
	value?: string;
	defaultValue?: string;
	onChange?: ( value: string ) => void;
	options: SelectOption[];
	/** Shown while nothing is chosen ("Choose a step"). */
	placeholder?: string;
	/** Compact variant: "Show" in "Show: Mine". */
	inlineLabel?: string;
	variant?: 'field' | 'compact' | 'ghost';
	size?: 'sm' | 'md';
	/** Dot + label for statuses. */
	renderValue?: ( option: SelectOption ) => ReactNode;
	invalid?: boolean;
	disabled?: boolean;
	/** Options are loading: Spinner on the trigger, `aria-busy` on the list. */
	loading?: boolean;
	/** Appended to `eo-select`; the ref is forwarded to the trigger. */
	className?: string;
}

/** Groups in first-seen order; ungrouped options first. */
export function groupOptions< T extends { group?: string } >(
	options: T[]
): Array< { label?: string; options: T[] } > {
	const groups: Array< { label?: string; options: T[] } > = [];
	for ( const option of options ) {
		let group = groups.find( ( entry ) => entry.label === option.group );
		if ( ! group ) {
			group = { label: option.group, options: [] };
			groups.push( group );
		}
		group.options.push( option );
	}
	return groups;
}

export const Select = forwardRef< HTMLButtonElement, SelectProps >(
	function Select(
		{
			value,
			defaultValue,
			onChange,
			options,
			placeholder,
			inlineLabel,
			variant = 'field',
			size = 'md',
			renderValue,
			invalid = false,
			disabled = false,
			loading = false,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const portalElement = usePortal();
		const { hostRef, dir } = useHostDir();
		const [ current, setCurrent ] = useControllableState< string >(
			value,
			defaultValue ?? ''
		);
		const selected = options.find( ( option ) => option.value === current );
		const ariaInvalid =
			( rest as Record< string, unknown > )[ 'aria-invalid' ] ?? invalid;

		let shown: ReactNode = placeholder;
		if ( selected ) {
			shown = renderValue ? renderValue( selected ) : selected.label;
		}

		const renderItem = ( option: SelectOption ) => (
			<SelectItem
				key={ option.value }
				value={ option.value }
				disabled={ option.disabled }
				className="eo-option eo-select__option"
			>
				<SelectItemCheck className="eo-option__check eo-select__check">
					<IconCheck { ...iconDefaults } />
				</SelectItemCheck>
				<span className="eo-option__text">
					<span className="eo-option__label">{ option.label }</span>
					{ option.description && (
						<small className="eo-option__description">
							{ option.description }
						</small>
					) }
				</span>
			</SelectItem>
		);

		return (
			<SelectProvider
				value={ current }
				setValue={ ( next ) => {
					if ( next === current ) {
						return;
					}
					setCurrent( next );
					onChange?.( next );
				} }
				placement="bottom-start"
				rtl={ dir === 'rtl' }
			>
				<span ref={ hostRef } hidden />
				<AriakitSelect
					ref={ ref }
					disabled={ disabled }
					className={ cx(
						'eo-select',
						`eo-select--${ variant }`,
						`eo-select--${ size }`,
						! selected && 'eo-select--placeholder',
						className
					) }
					// A combobox isn't named by its text: the inline label names it
					// ("Rows per page"), unless the caller names it.
					aria-label={ inlineLabel || undefined }
					{ ...rest }
					aria-invalid={ ariaInvalid ? true : undefined }
				>
					{ inlineLabel && (
						<span className="eo-select__inline-label">
							{ `${ inlineLabel }:` }
						</span>
					) }
					<span className="eo-select__value">{ shown }</span>
					{ loading ? (
						<Spinner size="sm" className="eo-select__chevron" />
					) : (
						<IconChevronDown
							{ ...iconDefaults }
							className="eo-select__chevron"
						/>
					) }
				</AriakitSelect>
				<SelectPopover
					portal
					portalElement={ portalElement ?? undefined }
					preserveTabOrder={ false }
					unmountOnHide
					sameWidth
					gutter={ 4 }
					dir={ dir }
					aria-busy={ loading || undefined }
					className="eo-floating-list eo-select__list"
				>
					{ options.length === 0 && (
						<SelectItem
							disabled
							className="eo-floating-list__status"
						>
							{ loading
								? messages.loading
								: messages.nothingToChoose }
						</SelectItem>
					) }
					{ groupOptions( options ).map( ( group, index ) =>
						group.label ? (
							<SelectGroup key={ group.label }>
								<SelectGroupLabel className="eo-floating-list__group-label">
									{ group.label }
								</SelectGroupLabel>
								{ group.options.map( renderItem ) }
							</SelectGroup>
						) : (
							<div key={ `ungrouped-${ index }` }>
								{ group.options.map( renderItem ) }
							</div>
						)
					) }
				</SelectPopover>
			</SelectProvider>
		);
	}
);
