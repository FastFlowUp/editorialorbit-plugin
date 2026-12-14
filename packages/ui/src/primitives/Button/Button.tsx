/**
 * Button (components/button.md): the one way to trigger an action.
 *
 * - `disabled` and `loading` render `aria-disabled="true"` (the button stays focusable
 *   so its tooltip can explain why) and clicks are ignored.
 * - `loading` keeps the label, shows a Spinner in place of the leading icon, sets
 *   `aria-busy` and locks the width so nothing jumps (EO-DS-004, TC-DS-004b).
 * - In strict mode a second primary Button in the same view logs a development
 *   warning (ux-guidelines §5, TC-DS-004c).
 */
import { Button as AriakitButton } from '@ariakit/react';
import {
	forwardRef,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from 'react';
import type {
	ButtonHTMLAttributes,
	MouseEvent,
	ReactElement,
	ReactNode,
} from 'react';
import { cx } from '../../internal/cx';
import { useMergedRef } from '../../internal/useMergedRef';
import {
	registerPrimary,
	TWO_PRIMARY_WARNING,
} from '../../internal/primaryButtons';
import { iconDefaults } from '../../icons';
import type { OrbitIcon } from '../../icons';
import { useOrbit } from '../../provider/OrbitProvider';
import { Spinner } from '../Spinner';
import { Tooltip } from '../../components/Tooltip';
import './Button.css';

export type ButtonVariant =
	| 'primary'
	| 'secondary'
	| 'tertiary'
	| 'danger'
	| 'danger-secondary'
	| 'link';

export interface ButtonProps
	extends Omit<
		ButtonHTMLAttributes< HTMLButtonElement >,
		'type' | 'disabled' | 'onClick'
	> {
	/** One `primary` per view; dev builds warn on a second one in strict mode. */
	variant?: ButtonVariant;
	size?: 'sm' | 'md';
	/** Leading Lucide icon. */
	icon?: OrbitIcon;
	/** Trailing slot: a chevron for menu buttons, or a Kbd. */
	trailing?: ReactNode;
	/** Shows a Spinner, keeps the label and width, sets `aria-busy`, ignores clicks. */
	loading?: boolean;
	/** Rendered as `aria-disabled`; pass `disabledReason` for the tooltip. */
	disabled?: boolean;
	/** Shown in a tooltip and as `aria-describedby` while disabled. */
	disabledReason?: string;
	/** Stretches the button to its container. */
	fullWidth?: boolean;
	/** Ariakit render prop, e.g. `<a href>` or the router Link. */
	render?: ReactElement;
	/** Never defaults to submit. */
	type?: 'button' | 'submit' | 'reset';
	onClick?: ( event: MouseEvent< HTMLButtonElement > ) => void;
	/** Appended to `eo-button`; the ref is forwarded to the DOM element. */
	className?: string;
}

export const Button = forwardRef< HTMLButtonElement, ButtonProps >(
	function Button(
		{
			variant = 'secondary',
			size = 'md',
			icon: Icon,
			trailing,
			loading = false,
			disabled = false,
			disabledReason,
			fullWidth = false,
			render,
			type = 'button',
			onClick,
			className,
			children,
			style,
			'aria-describedby': describedBy,
			...rest
		},
		forwardedRef
	) {
		const { strict, warn } = useOrbit();
		const local = useRef< HTMLButtonElement | null >( null );
		const ref = useMergedRef( forwardedRef, local );
		const inactive = disabled || loading;

		// Width lock: remember the width of the last idle render, keep it while loading.
		const idleWidth = useRef< number | null >( null );
		const [ lockedWidth, setLockedWidth ] = useState< number | null >(
			null
		);
		// Runs after every render on purpose: the idle width changes with the label.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		useLayoutEffect( () => {
			const element = local.current;
			if ( ! element ) {
				return;
			}
			if ( loading ) {
				if ( lockedWidth === null && idleWidth.current ) {
					setLockedWidth( idleWidth.current );
				}
			} else {
				idleWidth.current = element.getBoundingClientRect().width;
				if ( lockedWidth !== null ) {
					setLockedWidth( null );
				}
			}
		} );

		useEffect( () => {
			const element = local.current;
			if ( ! strict || variant !== 'primary' || ! element ) {
				return;
			}
			const { unregister, duplicate } = registerPrimary( element );
			if ( duplicate ) {
				warn( TWO_PRIMARY_WARNING );
			}
			return unregister;
		}, [ strict, variant, warn ] );

		const showReason = disabled && !! disabledReason;
		const leading = loading ? (
			<Spinner
				size={ size === 'sm' ? 'sm' : 'md' }
				aria-hidden="true"
				className="eo-button__spinner"
			/>
		) : (
			Icon && (
				<Icon
					{ ...iconDefaults }
					size={ size === 'sm' ? 14 : 16 }
					className="eo-button__icon"
				/>
			)
		);

		const button = (
			<AriakitButton
				ref={ ref }
				render={ render }
				type={ render ? undefined : type }
				className={ cx(
					'eo-button',
					`eo-button--${ variant }`,
					`eo-button--${ size }`,
					fullWidth && 'eo-button--full-width',
					loading && 'eo-button--loading',
					lockedWidth !== null && 'eo-button--locked',
					className
				) }
				disabled={ inactive }
				accessibleWhenDisabled
				aria-busy={ loading || undefined }
				aria-describedby={ describedBy }
				onClick={ onClick }
				style={
					lockedWidth !== null
						? { ...style, width: lockedWidth }
						: style
				}
				{ ...rest }
			>
				{ leading }
				<span className="eo-button__label">{ children }</span>
				{ trailing && (
					<span className="eo-button__trailing">{ trailing }</span>
				) }
			</AriakitButton>
		);

		if ( ! showReason ) {
			return button;
		}
		// The reason describes the button (outside its name) and shows as its tooltip.
		return (
			<Tooltip content={ disabledReason } kind="description">
				{ button }
			</Tooltip>
		);
	}
);
