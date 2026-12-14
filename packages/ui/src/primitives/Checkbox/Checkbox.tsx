/**
 * Checkbox and CheckboxGroup (components/checkbox.md).
 *
 * A native checkbox through Ariakit, drawn as an 18 px box; the whole label row is the
 * target. `checked="mixed"` is the indeterminate state (`aria-checked="mixed"`).
 * `disabled` keeps the box focusable with `aria-disabled` so the description can name
 * the reason. CheckboxGroup renders a fieldset through FormField `layout="group"`.
 */
import { Checkbox as AriakitCheckbox } from '@ariakit/react';
import { createContext, forwardRef, useContext, useId } from 'react';
import type { ChangeEvent, InputHTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useFieldContext } from '../../internal/FieldContext';
import { useControllableState } from '../../internal/useControllableState';
import { IconCheck, IconMinus, iconDefaults } from '../../icons';
import { FormField } from '../../components/FormField/FormField';
import './Checkbox.css';

export interface CheckboxProps
	extends Omit<
		InputHTMLAttributes< HTMLInputElement >,
		'checked' | 'defaultChecked' | 'onChange' | 'value' | 'type'
	> {
	/** `'mixed'` is the indeterminate state. */
	checked?: boolean | 'mixed';
	defaultChecked?: boolean | 'mixed';
	onChange?: ( checked: boolean ) => void;
	/** Required; visually hidden for `row-select`. */
	label: ReactNode;
	description?: ReactNode;
	variant?: 'default' | 'row-select' | 'card';
	/** Used inside CheckboxGroup. */
	value?: string;
	disabled?: boolean;
	invalid?: boolean;
	/** Appended to `eo-checkbox`; the ref is forwarded to the `<input>`. */
	className?: string;
}

interface GroupContextValue {
	value: string[];
	toggle: ( value: string, checked: boolean ) => void;
}

const GroupContext = createContext< GroupContextValue | null >( null );

export const Checkbox = forwardRef< HTMLInputElement, CheckboxProps >(
	function Checkbox(
		{
			checked,
			defaultChecked = false,
			onChange,
			label,
			description,
			variant = 'default',
			value,
			disabled = false,
			invalid,
			className,
			id,
			style,
			'aria-describedby': describedBy,
			...rest
		},
		ref
	) {
		const group = useContext( GroupContext );
		const field = useFieldContext();
		const autoId = useId();
		const inputId = id ?? `${ autoId }-input`;
		const labelId = `${ autoId }-label`;
		const descriptionId = `${ autoId }-description`;
		const [ own, setOwn ] = useControllableState< boolean | 'mixed' >(
			checked,
			defaultChecked
		);
		const inGroup = !! group && value !== undefined;
		const current = inGroup ? group.value.includes( value ) : own;
		const labelHidden =
			variant === 'row-select' || field?.layout === 'inline';
		const showDescription = !! description && field?.layout !== 'inline';
		const ariaInvalid =
			invalid ||
			rest[ 'aria-invalid' ] === true ||
			rest[ 'aria-invalid' ] === 'true';

		const handleChange = ( event: ChangeEvent< HTMLInputElement > ) => {
			const next = event.currentTarget.checked;
			if ( inGroup ) {
				group.toggle( value, next );
			} else {
				setOwn( next );
			}
			onChange?.( next );
		};

		return (
			<label
				className={ cx(
					'eo-checkbox',
					`eo-checkbox--${ variant }`,
					className
				) }
				style={ style }
				htmlFor={ inputId }
				data-disabled={ disabled || undefined }
				data-checked={ current === true || undefined }
				data-mixed={ current === 'mixed' || undefined }
			>
				<span className="eo-checkbox__control">
					<AriakitCheckbox
						ref={ ref }
						id={ inputId }
						className="eo-checkbox__input"
						checked={ current }
						onChange={ handleChange }
						value={ value }
						disabled={ disabled }
						accessibleWhenDisabled
						aria-labelledby={ labelId }
						aria-describedby={
							cx(
								describedBy,
								showDescription && descriptionId
							) || undefined
						}
						aria-invalid={ ariaInvalid || undefined }
						{ ...rest }
					/>
					<IconCheck
						{ ...iconDefaults }
						size={ 14 }
						strokeWidth={ 2.5 }
						className="eo-checkbox__mark eo-checkbox__mark--checked"
					/>
					<IconMinus
						{ ...iconDefaults }
						size={ 14 }
						strokeWidth={ 2.5 }
						className="eo-checkbox__mark eo-checkbox__mark--mixed"
					/>
				</span>
				<span
					className={
						labelHidden ? 'eo-visually-hidden' : 'eo-checkbox__text'
					}
				>
					<span id={ labelId } className="eo-checkbox__label">
						{ label }
					</span>
					{ showDescription && (
						<span
							id={ descriptionId }
							className="eo-checkbox__description"
						>
							{ description }
						</span>
					) }
				</span>
			</label>
		);
	}
);

export interface CheckboxGroupProps {
	/** The checked values. */
	value?: string[];
	defaultValue?: string[];
	onChange?: ( value: string[] ) => void;
	/** The group legend. */
	label: ReactNode;
	/** Checkbox children, each with a `value`. */
	children?: ReactNode;
	className?: string;
}

/**
 * A fieldset of Checkboxes sharing one `string[]` value (FormField `layout="group"`).
 */
export function CheckboxGroup( {
	value,
	defaultValue = [],
	onChange,
	label,
	children,
	className,
}: CheckboxGroupProps ) {
	const [ current, setCurrent ] = useControllableState( value, defaultValue );
	const toggle = ( item: string, checked: boolean ) => {
		const next = checked
			? [ ...current.filter( ( v ) => v !== item ), item ]
			: current.filter( ( v ) => v !== item );
		setCurrent( next );
		onChange?.( next );
	};
	return (
		<GroupContext.Provider value={ { value: current, toggle } }>
			<FormField layout="group" label={ label } className={ className }>
				<div className="eo-checkbox-group">{ children }</div>
			</FormField>
		</GroupContext.Provider>
	);
}
