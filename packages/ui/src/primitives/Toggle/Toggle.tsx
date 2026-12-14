/**
 * Toggle (components/toggle.md): an on/off setting, `role="switch"` with `aria-checked`.
 *
 * Built on Ariakit Checkbox rendered as a `<button>`, so `Space` and `Enter` both
 * toggle and the visible `<label>` toggles too (TC-DS-004h). When `onChange` returns a
 * promise the knob shows a Spinner (`aria-busy`) until it settles; a rejection puts the
 * switch back and replaces the description with the error message.
 */
import { Checkbox as AriakitCheckbox } from '@ariakit/react';
import { forwardRef, useId, useRef, useState } from 'react';
import type {
	HTMLAttributes,
	MouseEvent,
	MouseEventHandler,
	ReactNode,
	Ref,
} from 'react';
import { cx } from '../../internal/cx';
import { useFieldContext } from '../../internal/FieldContext';
import { useControllableState } from '../../internal/useControllableState';
import { useAnnounce } from '../../provider/OrbitProvider';
import { useConfirm } from '../../provider/feedback';
import type { ConfirmOptions } from '../../provider/feedback';
import { Spinner } from '../Spinner';
import './Toggle.css';

export interface ToggleProps
	extends Omit<
		HTMLAttributes< HTMLButtonElement >,
		'onChange' | 'children'
	> {
	checked?: boolean;
	defaultChecked?: boolean;
	/** A returned promise drives Loading and rollback. */
	onChange?: ( checked: boolean ) => void | Promise< void >;
	/** Required: names the feature ("Include sub-campaigns"). */
	label: ReactNode;
	/** Says what changes for people. */
	description?: ReactNode;
	/** `trailing`: label left, track right (switch lists). */
	variant?: 'default' | 'trailing';
	size?: 'sm' | 'md';
	disabled?: boolean;
	/** Shows a Spinner in the knob and sets `aria-busy`. */
	loading?: boolean;
	/**
	 * Risky switches open a confirm Dialog first (Pause all publishing, a module with
	 * dependants). A function gets the value the switch would move to and returns the
	 * options, or nothing to switch without asking (e.g. confirm only turning off).
	 */
	confirm?:
		| ConfirmOptions
		| ( ( checked: boolean ) => ConfirmOptions | null | undefined );
	/** Appended to `eo-toggle`; the ref is forwarded to the switch `<button>`. */
	className?: string;
}

function messageOf( reason: unknown ): string {
	if ( reason instanceof Error ) {
		return reason.message;
	}
	return typeof reason === 'string' ? reason : '';
}

export const Toggle = forwardRef< HTMLButtonElement, ToggleProps >(
	function Toggle(
		{
			checked,
			defaultChecked = false,
			onChange,
			label,
			description,
			variant = 'default',
			size = 'md',
			disabled = false,
			loading = false,
			confirm,
			className,
			id,
			style,
			'aria-describedby': describedBy,
			...rest
		},
		ref
	) {
		const announce = useAnnounce();
		const askConfirm = useConfirm();
		const [ confirming, setConfirming ] = useState( false );
		const field = useFieldContext();
		const autoId = useId();
		const switchId = id ?? `${ autoId }-switch`;
		const labelId = `${ autoId }-label`;
		const descriptionId = `${ autoId }-description`;
		const [ current, setCurrent ] = useControllableState(
			checked,
			defaultChecked
		);
		const [ pending, setPending ] = useState< boolean | null >( null );
		const [ error, setError ] = useState( '' );
		const latest = useRef( 0 );

		const busy = loading || pending !== null;
		const shown = pending ?? current;
		const inlineField = field?.layout === 'inline';
		const text = error || ( inlineField ? '' : description );

		const apply = ( next: boolean ) => {
			setError( '' );
			const result = onChange?.( next );
			if ( ! result || typeof result.then !== 'function' ) {
				setCurrent( next );
				return;
			}
			const call = ++latest.current;
			setPending( next );
			result.then(
				() => {
					if ( call === latest.current ) {
						setCurrent( next );
						setPending( null );
					}
				},
				( reason: unknown ) => {
					if ( call !== latest.current ) {
						return;
					}
					setPending( null );
					const message = messageOf( reason );
					setError( message );
					if ( message ) {
						announce( message, 'assertive' );
					}
				}
			);
		};

		const toggle = ( event: MouseEvent< HTMLButtonElement > ) => {
			event.preventDefault();
			if ( disabled || busy || confirming ) {
				return;
			}
			const next = ! shown;
			const options =
				typeof confirm === 'function' ? confirm( next ) : confirm;
			if ( ! options ) {
				apply( next );
				return;
			}
			// The switch stays as it is until the confirm is answered.
			setConfirming( true );
			askConfirm( options ).then( ( confirmed ) => {
				setConfirming( false );
				if ( confirmed ) {
					apply( next );
				}
			} );
		};

		return (
			<div
				className={ cx(
					'eo-toggle',
					`eo-toggle--${ variant }`,
					`eo-toggle--${ size }`,
					className
				) }
				style={ style }
				data-checked={ shown || undefined }
				data-disabled={ disabled || undefined }
				data-busy={ busy || undefined }
				data-error={ error ? true : undefined }
			>
				<AriakitCheckbox
					// Rendered as a <button>; Ariakit types the default <input>.
					ref={ ref as unknown as Ref< HTMLInputElement > }
					render={ <button type="button" /> }
					role="switch"
					id={ switchId }
					className="eo-toggle__track"
					checked={ shown }
					onClick={
						toggle as unknown as MouseEventHandler< HTMLInputElement >
					}
					disabled={ disabled }
					accessibleWhenDisabled
					aria-busy={ busy || undefined }
					aria-labelledby={ labelId }
					aria-describedby={
						cx( describedBy, text ? descriptionId : undefined ) ||
						undefined
					}
					{ ...( rest as unknown as HTMLAttributes< HTMLInputElement > ) }
				>
					<span className="eo-toggle__knob">
						{ busy && (
							<Spinner
								size="sm"
								aria-hidden="true"
								className="eo-toggle__spinner"
							/>
						) }
					</span>
				</AriakitCheckbox>
				<span
					className={
						inlineField ? 'eo-visually-hidden' : 'eo-toggle__text'
					}
				>
					<label
						id={ labelId }
						htmlFor={ switchId }
						className="eo-toggle__label"
					>
						{ label }
					</label>
					{ text && (
						<span
							id={ descriptionId }
							className={ cx(
								'eo-toggle__description',
								error && 'eo-toggle__description--error'
							) }
						>
							{ text }
						</span>
					) }
				</span>
			</div>
		);
	}
);
