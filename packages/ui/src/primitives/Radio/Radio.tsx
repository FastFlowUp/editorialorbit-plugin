/**
 * Radio and RadioGroup (components/radio.md).
 *
 * `role="radiogroup"` (Ariakit) with one roving tab stop: arrow keys move and select,
 * following the visual direction in RTL; `Space` selects the focused option. With a
 * `label` the group renders as a fieldset with a legend (FormField `layout="group"`).
 */
import {
	Radio as AriakitRadio,
	RadioGroup as AriakitRadioGroup,
	RadioProvider,
} from '@ariakit/react';
import { createContext, forwardRef, useContext, useId, useRef } from 'react';
import type { HTMLAttributes, InputHTMLAttributes, ReactNode } from 'react';
import { FormField } from '../../components/FormField/FormField';
import { cx } from '../../internal/cx';
import { useIsRtl } from '../../internal/useDirection';
import { useControllableState } from '../../internal/useControllableState';
import { useMergedRef } from '../../internal/useMergedRef';
import './Radio.css';

export interface RadioOption {
	value: string;
	label: ReactNode;
	description?: ReactNode;
	disabled?: boolean;
}

export interface RadioProps
	extends Omit<
		InputHTMLAttributes< HTMLInputElement >,
		'value' | 'type' | 'checked' | 'defaultChecked' | 'onChange'
	> {
	value: string;
	label: ReactNode;
	description?: ReactNode;
	disabled?: boolean;
	/** Appended to `eo-radio`; the ref is forwarded to the `<input>`. */
	className?: string;
}

interface GroupState {
	value: string | null;
	variant: 'default' | 'inline' | 'card';
	disabled: boolean;
}

const RadioGroupContext = createContext< GroupState >( {
	value: null,
	variant: 'default',
	disabled: false,
} );

/** One option of a RadioGroup. */
export const Radio = forwardRef< HTMLInputElement, RadioProps >( function Radio(
	{ value, label, description, disabled, className, style, id, ...rest },
	ref
) {
	const group = useContext( RadioGroupContext );
	const autoId = useId();
	const inputId = id ?? `${ autoId }-input`;
	const isDisabled = disabled || group.disabled;
	const checked = group.value === value;
	return (
		<label
			className={ cx(
				'eo-radio',
				`eo-radio--${ group.variant }`,
				className
			) }
			style={ style }
			data-checked={ checked || undefined }
			data-disabled={ isDisabled || undefined }
			htmlFor={ inputId }
		>
			<span className="eo-radio__control">
				<AriakitRadio
					ref={ ref }
					id={ inputId }
					value={ value }
					disabled={ isDisabled }
					className="eo-radio__input"
					aria-labelledby={ `${ autoId }-label` }
					aria-describedby={
						description ? `${ autoId }-description` : undefined
					}
					{ ...rest }
				/>
			</span>
			<span className="eo-radio__text">
				<span id={ `${ autoId }-label` } className="eo-radio__label">
					{ label }
				</span>
				{ description && (
					<span
						id={ `${ autoId }-description` }
						className="eo-radio__description"
					>
						{ description }
					</span>
				) }
			</span>
		</label>
	);
} );

export interface RadioGroupProps
	extends Omit<
		HTMLAttributes< HTMLDivElement >,
		'onChange' | 'defaultValue' | 'children'
	> {
	value?: string;
	defaultValue?: string;
	onChange?: ( value: string ) => void;
	/** The options, or `Radio` children. */
	options?: RadioOption[];
	children?: ReactNode;
	/** Group legend. */
	label?: ReactNode;
	variant?: 'default' | 'inline' | 'card';
	invalid?: boolean;
	disabled?: boolean;
	className?: string;
}

export const RadioGroup = forwardRef< HTMLDivElement, RadioGroupProps >(
	function RadioGroup(
		{
			value,
			defaultValue,
			onChange,
			options,
			children,
			label,
			variant = 'default',
			invalid,
			disabled = false,
			className,
			...rest
		},
		forwardedRef
	) {
		const local = useRef< HTMLDivElement | null >( null );
		const ref = useMergedRef( forwardedRef, local );
		const rtl = useIsRtl( local );
		const [ current, setCurrent ] = useControllableState< string | null >(
			value,
			defaultValue ?? null
		);
		const ariaInvalid =
			invalid ||
			rest[ 'aria-invalid' ] === true ||
			rest[ 'aria-invalid' ] === 'true';

		const group = (
			<AriakitRadioGroup
				ref={ ref }
				className={ cx(
					'eo-radio-group',
					`eo-radio-group--${ variant }`,
					! label && className
				) }
				aria-disabled={ disabled || undefined }
				{ ...rest }
				aria-invalid={ ariaInvalid || undefined }
			>
				{ options
					? options.map( ( option ) => (
							<Radio
								key={ option.value }
								value={ option.value }
								label={ option.label }
								description={ option.description }
								disabled={ option.disabled }
							/>
					  ) )
					: children }
			</AriakitRadioGroup>
		);

		return (
			<RadioProvider
				value={ current }
				setValue={ ( next ) => {
					const nextValue = next === null ? null : String( next );
					setCurrent( nextValue );
					if ( nextValue !== null ) {
						onChange?.( nextValue );
					}
				} }
				rtl={ rtl }
			>
				<RadioGroupContext.Provider
					value={ { value: current, variant, disabled } }
				>
					{ label ? (
						<FormField
							layout="group"
							label={ label }
							className={ className }
						>
							{ group }
						</FormField>
					) : (
						group
					) }
				</RadioGroupContext.Provider>
			</RadioProvider>
		);
	}
);
