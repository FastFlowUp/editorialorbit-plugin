/**
 * ProgressBar (components/progress-bar.md): how far something has got.
 *
 * - `role="progressbar"` with min, max, now and a plain-sentence `aria-valuetext`
 *   ("12 of 18 published"); indeterminate bars (no `value`) omit `aria-valuenow`.
 * - `split` shows done and late parts of one total; the value text states both
 *   numbers, so colour is never the only signal.
 * - While the value grows it announces 25/50/75/100% politely, not every tick.
 */
import { forwardRef, useEffect, useId, useRef } from 'react';
import type { CSSProperties, HTMLAttributes } from 'react';
import { cx } from '../../internal/cx';
import { useOrbit } from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import './ProgressBar.css';

export interface ProgressBarProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'children' > {
	/** Omit for an indeterminate bar. */
	value?: number;
	max?: number;
	/** `split` only: the late part. */
	late?: number;
	/** Accessible name, e.g. "Campaign progress". */
	label: string;
	/** "12 of 18 published"; read by screen readers. Defaults to "12 of 18". */
	valueText?: string;
	/** Shows label and value above the bar. */
	showLabel?: boolean;
	variant?: 'default' | 'split' | 'success';
	/** `sm` 6px, `md` 8px. */
	size?: 'sm' | 'md';
	/** `error`: stopped where it failed; `paused`: grey with "Paused". */
	tone?: 'default' | 'error' | 'paused';
	/** On the track; the ref is forwarded to it. */
	className?: string;
}

const clamp = ( value: number, max: number ) =>
	Math.min( Math.max( value, 0 ), max );

export const ProgressBar = forwardRef< HTMLDivElement, ProgressBarProps >(
	function ProgressBar(
		{
			value,
			max = 100,
			late,
			label,
			valueText,
			showLabel = false,
			variant = 'default',
			size = 'sm',
			tone = 'default',
			className,
			...rest
		},
		ref
	) {
		const { messages, announce, dateAdapter } = useOrbit();
		const labelId = useId();
		const total = max > 0 ? max : 100;
		const determinate = typeof value === 'number';
		const done = determinate ? clamp( value, total ) : 0;
		const lateValue =
			variant === 'split' && typeof late === 'number'
				? clamp( late, total - done )
				: 0;

		let text = valueText;
		if ( text === undefined && determinate ) {
			const number = new Intl.NumberFormat( dateAdapter.locale );
			text = formatMessage( messages.progressValue, {
				value: number.format( done ),
				max: number.format( total ),
			} );
			if ( lateValue ) {
				text += ` · ${ formatMessage( messages.progressLate, {
					count: number.format( lateValue ),
				} ) }`;
			}
			if ( tone === 'paused' ) {
				text = formatMessage( messages.progressPaused, {
					value: text,
				} );
			} else if ( tone === 'error' ) {
				text = formatMessage( messages.progressStopped, {
					value: text,
				} );
			}
		}

		// Milestones: announce each new quarter reached after the first render.
		const quarter = determinate ? Math.floor( ( done / total ) * 4 ) : -1;
		const lastQuarter = useRef( quarter );
		useEffect( () => {
			if ( quarter > lastQuarter.current && text ) {
				announce( `${ label }: ${ text }`, 'polite' );
			}
			lastQuarter.current = quarter;
		}, [ quarter, label, text, announce ] );

		const percent = ( part: number ) => `${ ( part / total ) * 100 }%`;
		const track = (
			<div
				ref={ ref }
				role="progressbar"
				aria-label={ showLabel ? undefined : label }
				aria-labelledby={ showLabel ? labelId : undefined }
				aria-valuemin={ 0 }
				aria-valuemax={ total }
				aria-valuenow={ determinate ? done : undefined }
				aria-valuetext={ text }
				className={ cx(
					'eo-progress',
					`eo-progress--${ size }`,
					`eo-progress--${ variant }`,
					tone !== 'default' && `eo-progress--${ tone }`,
					! determinate && 'eo-progress--indeterminate',
					variant === 'success' &&
						determinate &&
						done >= total &&
						'eo-progress--complete',
					! showLabel && className
				) }
				{ ...( showLabel ? {} : rest ) }
			>
				<i
					className="eo-progress__fill"
					style={
						determinate
							? ( {
									inlineSize: percent( done ),
							  } as CSSProperties )
							: undefined
					}
				/>
				{ lateValue > 0 && (
					<i
						className="eo-progress__fill eo-progress__fill--late"
						style={ { inlineSize: percent( lateValue ) } }
					/>
				) }
			</div>
		);

		if ( ! showLabel ) {
			return track;
		}
		return (
			<div className={ cx( 'eo-progress-field', className ) } { ...rest }>
				<div className="eo-progress__label">
					<span id={ labelId }>{ label }</span>
					{ text && (
						<span className="eo-progress__value" aria-hidden="true">
							{ text }
						</span>
					) }
				</div>
				{ track }
			</div>
		);
	}
);
