/**
 * Input (components/input.md): single-line text entry.
 *
 * Variants: `text`, `search` (leading glyph, clear button, `Esc` clears and a second
 * `Esc` leaves the field), `readonly` (Copy button, select-all on focus), `mono` and
 * `number`. Its label and descriptions come from FormField; `aria-invalid` from
 * FormField or `invalid` shows the error border.
 */
import { forwardRef, useRef, useState } from 'react';
import type {
	ChangeEvent,
	FocusEvent,
	InputHTMLAttributes,
	KeyboardEvent,
	ReactNode,
	SyntheticEvent,
} from 'react';
import { cx } from '../../internal/cx';
import { useControllableState } from '../../internal/useControllableState';
import { useMergedRef } from '../../internal/useMergedRef';
import {
	IconCheck,
	IconClose,
	IconCopy,
	IconSearch,
	iconDefaults,
} from '../../icons';
import { useMessages } from '../../provider/OrbitProvider';
import { useToast } from '../../provider/feedback';
import { IconButton } from '../IconButton';
import { Spinner } from '../Spinner';
import './Input.css';

export type InputVariant = 'text' | 'search' | 'readonly' | 'mono' | 'number';

export interface InputProps
	extends Omit<
		InputHTMLAttributes< HTMLInputElement >,
		| 'value'
		| 'defaultValue'
		| 'onChange'
		| 'size'
		| 'width'
		| 'prefix'
		| 'type'
	> {
	value?: string;
	defaultValue?: string;
	/** Value first, then the event. */
	onChange?: ( value: string, event: SyntheticEvent ) => void;
	variant?: InputVariant;
	size?: 'sm' | 'md';
	/** `auto` (min 140px), `wide` (min 300px) or `full` (100%). */
	width?: 'auto' | 'wide' | 'full';
	/** Leading adornment, such as "https://". */
	prefix?: ReactNode;
	/** Trailing adornment, such as a unit ("words"). */
	suffix?: ReactNode;
	/** Shows a clear button while filled; `true` for search. */
	clearable?: boolean;
	/** Shows a Copy button; `true` for readonly. */
	copyable?: boolean;
	type?: 'text' | 'url' | 'email' | 'number' | 'password';
	maxLength?: number;
	/** Error border and `aria-invalid`; usually set by FormField. */
	invalid?: boolean;
	disabled?: boolean;
	readOnly?: boolean;
	/** Trailing Spinner (e.g. checking a web address); typing stays possible. */
	loading?: boolean;
	/** Appended to `eo-input`; the ref is forwarded to the `<input>`. */
	className?: string;
}

export const Input = forwardRef< HTMLInputElement, InputProps >( function Input(
	{
		value,
		defaultValue = '',
		onChange,
		variant = 'text',
		size = 'md',
		width = 'auto',
		prefix,
		suffix,
		clearable,
		copyable,
		type = 'text',
		maxLength,
		invalid,
		disabled = false,
		readOnly,
		loading = false,
		className,
		onKeyDown,
		onFocus,
		style,
		...rest
	},
	forwardedRef
) {
	const messages = useMessages();
	const toast = useToast();
	const local = useRef< HTMLInputElement | null >( null );
	const ref = useMergedRef( forwardedRef, local );
	const [ current, setCurrent ] = useControllableState( value, defaultValue );
	const [ copied, setCopied ] = useState( false );

	const isSearch = variant === 'search';
	const isReadonly = variant === 'readonly' || readOnly === true;
	const canClear = ( clearable ?? isSearch ) && ! isReadonly && ! disabled;
	const canCopy = ( copyable ?? variant === 'readonly' ) && ! disabled;
	const ariaInvalid =
		invalid ||
		rest[ 'aria-invalid' ] === true ||
		rest[ 'aria-invalid' ] === 'true';

	const update = ( next: string, event: SyntheticEvent ) => {
		setCurrent( next );
		onChange?.( next, event );
	};

	const handleChange = ( event: ChangeEvent< HTMLInputElement > ) =>
		update( event.target.value, event );

	const handleKeyDown = ( event: KeyboardEvent< HTMLInputElement > ) => {
		onKeyDown?.( event );
		if ( event.defaultPrevented || ! isSearch || event.key !== 'Escape' ) {
			return;
		}
		if ( current ) {
			event.preventDefault();
			update( '', event );
		} else {
			event.currentTarget.blur();
		}
	};

	const handleFocus = ( event: FocusEvent< HTMLInputElement > ) => {
		onFocus?.( event );
		if ( isReadonly ) {
			event.currentTarget.select();
		}
	};

	const clear = ( event: SyntheticEvent ) => {
		update( '', event );
		local.current?.focus();
	};

	const copy = async () => {
		try {
			await local.current?.ownerDocument.defaultView?.navigator.clipboard?.writeText(
				current
			);
		} catch {
			local.current?.select();
			return;
		}
		setCopied( true );
		// "Copied" toast (input.md `copyable`); the toast announces it politely.
		toast.show( { message: messages.copied } );
	};

	let inputType: string = type;
	if ( isSearch ) {
		inputType = 'search';
	}

	return (
		<span
			className={ cx(
				'eo-input',
				`eo-input--${ variant }`,
				`eo-input--${ size }`,
				`eo-input--width-${ width }`,
				className
			) }
			style={ style }
			data-invalid={ ariaInvalid || undefined }
			data-disabled={ disabled || undefined }
			data-readonly={ isReadonly || undefined }
		>
			{ isSearch && (
				<IconSearch { ...iconDefaults } className="eo-input__glyph" />
			) }
			{ prefix && (
				<span className="eo-input__adornment eo-input__prefix">
					{ prefix }
				</span>
			) }
			<input
				ref={ ref }
				className="eo-input__field"
				type={ inputType }
				role={ isSearch ? 'searchbox' : undefined }
				inputMode={
					variant === 'number' && type !== 'number'
						? 'decimal'
						: undefined
				}
				value={ current }
				onChange={ handleChange }
				onKeyDown={ handleKeyDown }
				onFocus={ handleFocus }
				maxLength={ maxLength }
				disabled={ disabled }
				readOnly={ isReadonly }
				aria-invalid={ ariaInvalid || undefined }
				aria-busy={ loading || undefined }
				{ ...rest }
			/>
			{ loading && (
				<Spinner
					size="sm"
					aria-hidden="true"
					className="eo-input__spinner"
				/>
			) }
			{ suffix && (
				<span className="eo-input__adornment eo-input__suffix">
					{ suffix }
				</span>
			) }
			{ canClear && current !== '' && (
				<IconButton
					icon={ IconClose }
					label={ messages.clearSearch }
					size="sm"
					className="eo-input__action"
					onClick={ clear }
				/>
			) }
			{ canCopy && (
				<IconButton
					icon={ copied ? IconCheck : IconCopy }
					label={ copied ? messages.copied : messages.copy }
					size="sm"
					className="eo-input__action"
					onClick={ copy }
					onBlur={ () => setCopied( false ) }
				/>
			) }
		</span>
	);
} );
