/**
 * Spinner (components/spinner.md): shows that an action is running.
 *
 * Standalone it is a polite `role="status"` with its label; inside a Button or an
 * IconButton it is `aria-hidden` and the button carries `aria-busy`. The `page`
 * variant waits `--eo-motion-delay-spinner` before it appears, so fast responses
 * show nothing (principles §5).
 */
import { forwardRef, useEffect, useState } from 'react';
import type { HTMLAttributes } from 'react';
import { cx } from '../../internal/cx';
import { useMessages } from '../../provider/OrbitProvider';
import { tokens } from '../../tokens';
import './Spinner.css';

export const SPINNER_PAGE_DELAY = parseInt( tokens.motion.delay.spinner, 10 );

/** Box and stroke per size, in px (spinner.md "Variants and sizes"). */
const GEOMETRY = {
	sm: { box: 14, stroke: 2 },
	md: { box: 16, stroke: 2 },
	lg: { box: 24, stroke: 2.5 },
} as const;

export interface SpinnerProps
	extends Omit< HTMLAttributes< HTMLSpanElement >, 'children' > {
	/** `lg` is meant for the page variant. */
	size?: 'sm' | 'md' | 'lg';
	/** Screen-reader text; defaults to `messages.loading` ("Loading…"). */
	label?: string;
	/** Shows the label next to the ring. */
	visibleLabel?: boolean;
	/** Milliseconds before it appears: `0` inline, `300` for `page`. */
	delay?: number;
	/** `page` centres it in its region and delays it. */
	variant?: 'inline' | 'page';
}

export const Spinner = forwardRef< HTMLSpanElement, SpinnerProps >(
	function Spinner(
		{
			size,
			label,
			visibleLabel = false,
			delay,
			variant = 'inline',
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const wait = delay ?? ( variant === 'page' ? SPINNER_PAGE_DELAY : 0 );
		const [ visible, setVisible ] = useState( wait <= 0 );

		useEffect( () => {
			if ( wait <= 0 ) {
				setVisible( true );
				return;
			}
			setVisible( false );
			const timer = setTimeout( () => setVisible( true ), wait );
			return () => clearTimeout( timer );
		}, [ wait ] );

		if ( ! visible ) {
			return null;
		}

		const resolvedSize = size ?? ( variant === 'page' ? 'lg' : 'md' );
		const { box, stroke } = GEOMETRY[ resolvedSize ];
		const radius = ( box - stroke ) / 2;
		const circumference = 2 * Math.PI * radius;
		const text = label ?? messages.loading;
		const hidden =
			rest[ 'aria-hidden' ] === true || rest[ 'aria-hidden' ] === 'true';

		return (
			<span
				ref={ ref }
				className={ cx(
					'eo-spinner',
					`eo-spinner--${ resolvedSize }`,
					variant === 'page' && 'eo-spinner--page',
					className
				) }
				role={ hidden ? undefined : 'status' }
				{ ...rest }
			>
				<svg
					className="eo-spinner__ring"
					width={ box }
					height={ box }
					viewBox={ `0 0 ${ box } ${ box }` }
					aria-hidden="true"
					focusable="false"
				>
					<circle
						className="eo-spinner__track"
						cx={ box / 2 }
						cy={ box / 2 }
						r={ radius }
						fill="none"
						strokeWidth={ stroke }
					/>
					<circle
						className="eo-spinner__arc"
						cx={ box / 2 }
						cy={ box / 2 }
						r={ radius }
						fill="none"
						strokeWidth={ stroke }
						strokeLinecap="round"
						strokeDasharray={ `${
							circumference * 0.28
						} ${ circumference }` }
					/>
				</svg>
				{ ! hidden && (
					<span
						className={
							visibleLabel
								? 'eo-spinner__label'
								: 'eo-visually-hidden'
						}
					>
						{ text }
					</span>
				) }
			</span>
		);
	}
);
