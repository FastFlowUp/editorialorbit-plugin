/**
 * Textarea (components/textarea.md): multi-line plain text that grows with its
 * content up to `maxRows`, then scrolls. No manual resize handle.
 */
import { forwardRef, useCallback, useLayoutEffect, useRef } from 'react';
import type {
	ChangeEvent,
	KeyboardEvent,
	SyntheticEvent,
	TextareaHTMLAttributes,
} from 'react';
import { cx } from '../../internal/cx';
import { useControllableState } from '../../internal/useControllableState';
import { useMergedRef } from '../../internal/useMergedRef';
import './Textarea.css';

export interface TextareaProps
	extends Omit<
		TextareaHTMLAttributes< HTMLTextAreaElement >,
		'value' | 'defaultValue' | 'onChange' | 'rows'
	> {
	value?: string;
	defaultValue?: string;
	/** Value first, then the event. */
	onChange?: ( value: string, event: SyntheticEvent ) => void;
	/** `comment` starts at 2 rows and grows to 8; `mono` for term lists. */
	variant?: 'default' | 'comment' | 'mono';
	/** Starting rows (3; 2 for `comment`). */
	rows?: number;
	/** Auto-grow limit (10; 8 for `comment`). */
	maxRows?: number;
	minLength?: number;
	maxLength?: number;
	/** `Ctrl`/`⌘` + `Enter` submits the surrounding form. */
	submitOnModEnter?: boolean;
	invalid?: boolean;
	disabled?: boolean;
	/** Appended to `eo-textarea`; the ref is forwarded to the `<textarea>`. */
	className?: string;
}

export const Textarea = forwardRef< HTMLTextAreaElement, TextareaProps >(
	function Textarea(
		{
			value,
			defaultValue = '',
			onChange,
			variant = 'default',
			rows,
			maxRows,
			minLength,
			maxLength,
			submitOnModEnter = false,
			invalid,
			disabled = false,
			className,
			onKeyDown,
			style,
			...rest
		},
		forwardedRef
	) {
		const local = useRef< HTMLTextAreaElement | null >( null );
		const ref = useMergedRef( forwardedRef, local );
		const [ current, setCurrent ] = useControllableState(
			value,
			defaultValue
		);
		const startRows = rows ?? ( variant === 'comment' ? 2 : 3 );
		const limitRows = Math.max(
			startRows,
			maxRows ?? ( variant === 'comment' ? 8 : 10 )
		);
		const ariaInvalid =
			invalid ||
			rest[ 'aria-invalid' ] === true ||
			rest[ 'aria-invalid' ] === 'true';

		const grow = useCallback( () => {
			const element = local.current;
			const view = element?.ownerDocument.defaultView;
			if ( ! element || ! view ) {
				return;
			}
			const computed = view.getComputedStyle( element );
			const lineHeight = parseFloat( computed.lineHeight );
			if ( ! lineHeight ) {
				return;
			}
			const padding =
				parseFloat( computed.paddingTop ) +
				parseFloat( computed.paddingBottom );
			const borders =
				parseFloat( computed.borderTopWidth ) +
				parseFloat( computed.borderBottomWidth );
			// border-box: the height is the content plus padding (scrollHeight) plus borders.
			element.style.height = 'auto';
			const max = lineHeight * limitRows + padding + borders;
			const next = Math.min( element.scrollHeight + borders, max );
			if ( element.scrollHeight > 0 ) {
				element.style.height = `${ next }px`;
			} else {
				element.style.removeProperty( 'height' );
			}
			element.style.overflowY =
				element.scrollHeight + borders > max ? 'auto' : 'hidden';
		}, [ limitRows ] );

		useLayoutEffect( grow, [ current, grow ] );

		const handleChange = ( event: ChangeEvent< HTMLTextAreaElement > ) => {
			setCurrent( event.target.value );
			onChange?.( event.target.value, event );
		};

		const handleKeyDown = (
			event: KeyboardEvent< HTMLTextAreaElement >
		) => {
			onKeyDown?.( event );
			if (
				! event.defaultPrevented &&
				submitOnModEnter &&
				event.key === 'Enter' &&
				( event.ctrlKey || event.metaKey )
			) {
				event.preventDefault();
				event.currentTarget.form?.requestSubmit();
			}
		};

		return (
			<textarea
				ref={ ref }
				className={ cx(
					'eo-textarea',
					`eo-textarea--${ variant }`,
					className
				) }
				style={ style }
				rows={ startRows }
				value={ current }
				onChange={ handleChange }
				onKeyDown={ handleKeyDown }
				minLength={ minLength }
				maxLength={ maxLength }
				disabled={ disabled }
				aria-invalid={ ariaInvalid || undefined }
				{ ...rest }
			/>
		);
	}
);
