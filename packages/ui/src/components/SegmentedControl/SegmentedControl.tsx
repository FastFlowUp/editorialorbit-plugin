/**
 * SegmentedControl (components/segmented-control.md): switches between two to five
 * views or modes of the same content.
 *
 * A `role="radiogroup"` (Ariakit) with one roving tab stop; `←`/`→` move and select at
 * once (mirrored in RTL), `Home`/`End` go to the first and last segment. Icon-only
 * segments keep a name and a tooltip.
 */
import {
	Radio as AriakitRadio,
	RadioGroup as AriakitRadioGroup,
	RadioProvider,
} from '@ariakit/react';
import { forwardRef, useRef } from 'react';
import type { HTMLAttributes, KeyboardEvent } from 'react';
import { cx } from '../../internal/cx';
import { Tooltip } from '../Tooltip';
import { useIsRtl } from '../../internal/useDirection';
import { useControllableState } from '../../internal/useControllableState';
import { useMergedRef } from '../../internal/useMergedRef';
import { iconDefaults } from '../../icons';
import type { OrbitIcon } from '../../icons';
import './SegmentedControl.css';

const MOVE_KEYS = [
	'ArrowLeft',
	'ArrowRight',
	'ArrowUp',
	'ArrowDown',
	'Home',
	'End',
];

export interface SegmentedControlOption {
	value: string;
	label: string;
	icon?: OrbitIcon;
	disabled?: boolean;
}

export interface SegmentedControlProps
	extends Omit<
		HTMLAttributes< HTMLDivElement >,
		'onChange' | 'defaultValue' | 'children'
	> {
	value?: string;
	defaultValue?: string;
	/** Usually writes the URL query (`mode=`, `range=`). */
	onChange?: ( value: string ) => void;
	/** Two to five segments. */
	options: SegmentedControlOption[];
	/** Accessible group name ("Calendar range"). */
	label?: string;
	variant?: 'text' | 'icon-text' | 'icon';
	size?: 'sm' | 'md';
	/** Turns the whole control off. */
	disabled?: boolean;
	/** Appended to `eo-segmented-control`; the ref is forwarded to the group. */
	className?: string;
}

export const SegmentedControl = forwardRef<
	HTMLDivElement,
	SegmentedControlProps
>( function SegmentedControl(
	{
		value,
		defaultValue,
		onChange,
		options,
		label,
		variant = 'text',
		size = 'md',
		disabled = false,
		className,
		onKeyDown,
		...rest
	},
	forwardedRef
) {
	const local = useRef< HTMLDivElement | null >( null );
	const ref = useMergedRef( forwardedRef, local );
	const rtl = useIsRtl( local );
	const [ current, setCurrent ] = useControllableState< string >(
		value,
		defaultValue ?? options[ 0 ]?.value ?? ''
	);
	const iconSize = size === 'sm' ? 12 : 14;

	// Segments are buttons, not native radios, so a keyboard move selects explicitly:
	// it's a view switch, the selection follows focus at once.
	const keyboardMove = useRef( false );
	const handleKeyDown = ( event: KeyboardEvent< HTMLDivElement > ) => {
		onKeyDown?.( event );
		keyboardMove.current = MOVE_KEYS.includes( event.key );
	};
	const select = ( next: string ) => {
		if ( next === current ) {
			return;
		}
		setCurrent( next );
		onChange?.( next );
	};

	return (
		<RadioProvider
			value={ current }
			setValue={ ( next ) => {
				if ( next !== null && next !== undefined ) {
					select( String( next ) );
				}
			} }
			rtl={ rtl }
			orientation="horizontal"
		>
			<AriakitRadioGroup
				ref={ ref }
				aria-label={ label }
				aria-disabled={ disabled || undefined }
				onKeyDown={ handleKeyDown }
				className={ cx(
					'eo-segmented-control',
					`eo-segmented-control--${ variant }`,
					`eo-segmented-control--${ size }`,
					className
				) }
				{ ...rest }
			>
				{ options.map( ( option ) => {
					const Icon = option.icon;
					const iconOnly = variant === 'icon' && !! Icon;
					const segment = (
						<AriakitRadio
							key={ option.value }
							value={ option.value }
							render={ <button type="button" /> }
							disabled={ disabled || option.disabled }
							aria-label={ iconOnly ? option.label : undefined }
							onFocus={ () => {
								if (
									keyboardMove.current &&
									! option.disabled
								) {
									keyboardMove.current = false;
									select( option.value );
								}
							} }
							className="eo-segmented-control__segment"
						>
							{ Icon && variant !== 'text' && (
								<Icon
									{ ...iconDefaults }
									size={ iconSize }
									className="eo-segmented-control__icon"
								/>
							) }
							{ ! iconOnly && (
								<span className="eo-segmented-control__label">
									{ option.label }
								</span>
							) }
						</AriakitRadio>
					);
					return iconOnly ? (
						<Tooltip key={ option.value } content={ option.label }>
							{ segment }
						</Tooltip>
					) : (
						segment
					);
				} ) }
			</AriakitRadioGroup>
		</RadioProvider>
	);
} );
