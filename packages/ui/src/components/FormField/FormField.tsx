/**
 * FormField (components/form-field.md, patterns/forms-validation.md).
 *
 * Gives one control a visible label, optional help and an inline error, wired with
 * `aria-describedby`; the control also gets `id`, `aria-invalid` while an error is set
 * and `aria-required` (EO-DS-004, TC-DS-004). The help stays visible while an error
 * shows. `FormField.ErrorSummary` is the form-level summary: `role="alert"`, focused
 * when it appears, one link per problem that moves focus to its field.
 */
import {
	Children,
	cloneElement,
	forwardRef,
	isValidElement,
	useEffect,
	useId,
	useRef,
} from 'react';
import type {
	ForwardRefExoticComponent,
	HTMLAttributes,
	MouseEvent,
	ReactElement,
	ReactNode,
	Ref,
	RefAttributes,
} from 'react';
import { cx } from '../../internal/cx';
import { FieldContext } from '../../internal/FieldContext';
import { IconAlert, iconDefaults } from '../../icons';
import { useOrbit } from '../../provider/OrbitProvider';
import './FormField.css';

export const FORM_FIELD_LABEL_WARNING =
	'Orbit UI: FormField needs a `label` (use `hideLabel` to hide it visually).';

export type FormFieldLayout = 'stacked' | 'inline' | 'settings-row' | 'group';

export interface FormFieldProps
	extends Omit< HTMLAttributes< HTMLElement >, 'children' | 'id' > {
	/** Required; use `hideLabel` for a search box with a nearby heading. */
	label: ReactNode;
	/** Visually hidden, still announced. */
	hideLabel?: boolean;
	/** One sentence, at most 90 characters. */
	help?: ReactNode;
	/** Sets `aria-invalid` on the control; shown under the help. */
	error?: string;
	/** Shows "(required)" and sets `aria-required`. */
	required?: boolean;
	/** Shows "(optional)" when most fields are required. */
	optional?: boolean;
	/** Character counter; announced politely at 90% and 100% of `max`. */
	counter?: { value: number; max: number };
	layout?: FormFieldLayout;
	/** Passed to the child control; generated when omitted. */
	id?: string;
	/** One Orbit UI control. */
	children: ReactElement;
	/** The ref is forwarded to the wrapper. */
	className?: string;
}

type ChildProps = Record< string, unknown > & {
	id?: string;
	'aria-describedby'?: string;
};

function counterLevel( value: number, max: number ): 0 | 1 | 2 {
	if ( max <= 0 ) {
		return 0;
	}
	if ( value >= max ) {
		return 2;
	}
	return value >= max * 0.9 ? 1 : 0;
}

const FormFieldBase = forwardRef< HTMLElement, FormFieldProps >(
	function FormField(
		{
			label,
			hideLabel = false,
			help,
			error,
			required = false,
			optional = false,
			counter,
			layout = 'stacked',
			id,
			children,
			className,
			...rest
		},
		ref
	) {
		const { messages, announce, warn } = useOrbit();
		const autoId = useId();
		const controlId = id ?? `${ autoId }-control`;
		const labelId = `${ autoId }-label`;
		const helpId = `${ autoId }-help`;
		const errorId = `${ autoId }-error`;
		const counterId = `${ autoId }-counter`;
		const isGroup = layout === 'group';

		const missingLabel =
			label === undefined || label === null || label === '';
		useEffect( () => {
			if ( missingLabel ) {
				warn( FORM_FIELD_LABEL_WARNING );
			}
		}, [ missingLabel, warn ] );

		const level = counter ? counterLevel( counter.value, counter.max ) : 0;
		const previousLevel = useRef( level );
		useEffect( () => {
			if ( counter && level > previousLevel.current ) {
				announce( `${ counter.value } / ${ counter.max }`, 'polite' );
			}
			previousLevel.current = level;
		}, [ level, counter, announce ] );

		const child = Children.only( children );
		const childProps = (
			isValidElement( child ) ? child.props : {}
		) as ChildProps;
		const describedBy =
			cx(
				childProps[ 'aria-describedby' ],
				help !== undefined && help !== null && help !== '' && helpId,
				error && errorId,
				level > 0 && counterId
			) || undefined;

		// A plain element in a group (CheckboxGroup's list) has no role to carry the
		// name or state: the fieldset itself is described instead.
		const plainGroupChild =
			isGroup &&
			isValidElement( child ) &&
			typeof child.type === 'string';
		const control = plainGroupChild
			? child
			: cloneElement( child as ReactElement< ChildProps >, {
					id: isGroup ? childProps.id : childProps.id ?? controlId,
					'aria-labelledby': labelId,
					'aria-describedby': describedBy,
					'aria-invalid': error ? true : childProps[ 'aria-invalid' ],
					'aria-required':
						required || childProps[ 'aria-required' ] || undefined,
			  } );

		const markers = (
			<>
				{ required && (
					<span className="eo-form-field__marker">
						{ ' ' }
						{ messages.required }
					</span>
				) }
				{ ! required && optional && (
					<span className="eo-form-field__marker">
						{ ' ' }
						{ messages.optional }
					</span>
				) }
			</>
		);
		// A legend must be the fieldset's first child to name it, so groups get no wrapper.
		const header = isGroup ? (
			<legend
				id={ labelId }
				className={ cx(
					'eo-form-field__label',
					hideLabel && 'eo-visually-hidden'
				) }
			>
				{ label }
				{ markers }
			</legend>
		) : (
			<div
				className={ cx(
					'eo-form-field__header',
					hideLabel && 'eo-visually-hidden'
				) }
			>
				<label
					id={ labelId }
					className="eo-form-field__label"
					htmlFor={ childProps.id ?? controlId }
				>
					{ label }
					{ markers }
				</label>
				{ counter && (
					<span
						id={ counterId }
						className="eo-form-field__counter"
						data-level={ level || undefined }
					>
						{ counter.value } / { counter.max }
					</span>
				) }
			</div>
		);

		const messagesBlock = (
			<>
				{ help !== undefined && help !== null && help !== '' && (
					<p id={ helpId } className="eo-form-field__help">
						{ help }
					</p>
				) }
				{ error && (
					<p id={ errorId } className="eo-form-field__error">
						<IconAlert
							{ ...iconDefaults }
							size={ 14 }
							className="eo-form-field__error-icon"
						/>
						<span>{ error }</span>
					</p>
				) }
			</>
		);

		const classes = cx(
			'eo-form-field',
			`eo-form-field--${ layout }`,
			className
		);
		const context = {
			layout,
			labelId,
			helpText: !! help,
		};

		let body: ReactNode;
		if ( layout === 'settings-row' ) {
			body = (
				<>
					<div className="eo-form-field__aside">
						{ header }
						{ help !== undefined &&
							help !== null &&
							help !== '' && (
								<p
									id={ helpId }
									className="eo-form-field__help"
								>
									{ help }
								</p>
							) }
					</div>
					<div className="eo-form-field__main">
						{ control }
						{ error && (
							<p id={ errorId } className="eo-form-field__error">
								<IconAlert
									{ ...iconDefaults }
									size={ 14 }
									className="eo-form-field__error-icon"
								/>
								<span>{ error }</span>
							</p>
						) }
					</div>
				</>
			);
		} else if ( layout === 'inline' ) {
			body = (
				<>
					<div className="eo-form-field__control">{ control }</div>
					<div className="eo-form-field__body">
						{ header }
						{ messagesBlock }
					</div>
				</>
			);
		} else {
			body = (
				<>
					{ header }
					{ control }
					{ messagesBlock }
				</>
			);
		}

		return (
			<FieldContext.Provider value={ context }>
				{ isGroup ? (
					<fieldset
						ref={ ref as Ref< HTMLFieldSetElement > }
						className={ classes }
						aria-describedby={
							plainGroupChild ? describedBy : undefined
						}
						{ ...rest }
					>
						{ body }
					</fieldset>
				) : (
					<div
						ref={ ref as Ref< HTMLDivElement > }
						className={ classes }
						{ ...rest }
					>
						{ body }
					</div>
				) }
			</FieldContext.Provider>
		);
	}
);

export interface FormFieldError {
	/** The `id` of the field's control (FormField's `id`). */
	fieldId: string;
	/** What happened and how to fix it: "Add a search description before you submit." */
	message: string;
}

export interface FormFieldErrorSummaryProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'title' > {
	errors: FormFieldError[];
	/** Defaults to `messages.errorSummary`. */
	title?: ReactNode;
	/** Moves focus to the summary when it appears (default `true`). */
	focusOnShow?: boolean;
}

/**
 * The form error summary (patterns/forms-validation.md): `role="alert"`, focused when it
 * appears, each problem a link that moves focus to its field.
 */
function ErrorSummary( {
	errors,
	title,
	focusOnShow = true,
	className,
	...rest
}: FormFieldErrorSummaryProps ) {
	const { messages } = useOrbit();
	const ref = useRef< HTMLDivElement >( null );
	const titleId = useId();
	const count = errors.length;

	useEffect( () => {
		if ( focusOnShow && count > 0 ) {
			ref.current?.focus();
		}
	}, [ focusOnShow, count ] );

	if ( count === 0 ) {
		return null;
	}

	const focusField = (
		event: MouseEvent< HTMLAnchorElement >,
		fieldId: string
	) => {
		const field = ref.current?.ownerDocument.getElementById( fieldId );
		if ( field ) {
			event.preventDefault();
			field.focus();
		}
	};

	return (
		<div
			ref={ ref }
			role="alert"
			tabIndex={ -1 }
			aria-labelledby={ titleId }
			className={ cx( 'eo-error-summary', className ) }
			{ ...rest }
		>
			<IconAlert
				{ ...iconDefaults }
				size={ 18 }
				className="eo-error-summary__icon"
			/>
			<div className="eo-error-summary__body">
				<p id={ titleId } className="eo-error-summary__title">
					{ title ?? messages.errorSummary }
				</p>
				<ul className="eo-error-summary__list">
					{ errors.map( ( item ) => (
						<li key={ item.fieldId }>
							<a
								href={ `#${ item.fieldId }` }
								onClick={ ( event ) =>
									focusField( event, item.fieldId )
								}
							>
								{ item.message }
							</a>
						</li>
					) ) }
				</ul>
			</div>
		</div>
	);
}

type FormFieldComponent = ForwardRefExoticComponent<
	FormFieldProps & RefAttributes< HTMLElement >
> & { ErrorSummary: typeof ErrorSummary };

export const FormField = FormFieldBase as FormFieldComponent;
FormField.ErrorSummary = ErrorSummary;
