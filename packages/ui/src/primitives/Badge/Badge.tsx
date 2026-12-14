/**
 * Badge (components/badge.md): small, quiet labels that aren't a status: tags, the Cloud
 * tag, counts, ref IDs (copy on click), environment tags, result chips and "by agent".
 *
 * - A zero `count` renders nothing (ux-guidelines §4.6).
 * - `aria-label` gives a count its spoken context ("3 tasks"); the visible number is
 *   hidden from screen readers so it isn't read twice.
 * - Only `ref` badges and the remove button of a removable tag are tab stops.
 */
import { Button as AriakitButton } from '@ariakit/react';
import { forwardRef } from 'react';
import type { HTMLAttributes, ReactNode, Ref } from 'react';
import { cx } from '../../internal/cx';
import {
	IconAgent,
	IconAlert,
	IconClose,
	IconCopy,
	IconError,
	IconOff,
	IconSuccess,
	iconDefaults,
} from '../../icons';
import type { OrbitIcon } from '../../icons';
import { useOrbit } from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import { Tooltip } from '../../components/Tooltip';
import './Badge.css';

export type BadgeVariant =
	| 'tag'
	| 'cloud'
	| 'count'
	| 'ref'
	| 'env'
	| 'result'
	| 'agent';

export type BadgeTone = 'neutral' | 'ok' | 'warn' | 'error' | 'off' | 'accent';

export interface BadgeProps
	extends Omit< HTMLAttributes< HTMLElement >, 'children' > {
	variant?: BadgeVariant;
	/** `result` and `env` colours; `error` on a `count` is the unread bubble. */
	tone?: BadgeTone;
	/** The text. */
	children?: ReactNode;
	/** `count` variant; formatted with `Intl.NumberFormat`. Zero hides the badge. */
	count?: number;
	/** `ref` variant: what is copied (defaults to the text). */
	copyValue?: string;
	/** Adds a remove button ("Remove label Q4"). */
	onRemove?: () => void;
	size?: 'sm' | 'md';
	/** Appended to `eo-badge`; the ref is forwarded. */
	className?: string;
}

const RESULT_ICONS: Partial< Record< BadgeTone, OrbitIcon > > = {
	ok: IconSuccess,
	warn: IconAlert,
	error: IconError,
	off: IconOff,
};

const textOf = ( children: ReactNode ): string =>
	typeof children === 'string' || typeof children === 'number'
		? String( children )
		: '';

export const Badge = forwardRef< HTMLElement, BadgeProps >( function Badge(
	{
		variant = 'tag',
		tone = 'neutral',
		children,
		count,
		copyValue,
		onRemove,
		size = 'md',
		className,
		'aria-label': ariaLabel,
		...rest
	},
	ref
) {
	const { messages, announce, dateAdapter } = useOrbit();
	const countValue =
		variant === 'count' ? count ?? Number( textOf( children ) ) : 0;
	// A zero count hides the badge (ux-guidelines §4.6).
	if ( variant === 'count' && ! countValue ) {
		return null;
	}
	const classes = cx(
		'eo-badge',
		`eo-badge--${ variant }`,
		`eo-badge--${ size }`,
		tone !== 'neutral' && `eo-badge--tone-${ tone }`,
		className
	);

	if ( variant === 'count' ) {
		const shown = new Intl.NumberFormat( dateAdapter.locale ).format(
			countValue
		);
		return (
			<span
				ref={ ref as Ref< HTMLSpanElement > }
				className={ classes }
				{ ...rest }
			>
				<span aria-hidden={ ariaLabel ? true : undefined }>
					{ shown }
				</span>
				{ ariaLabel && (
					<span className="eo-visually-hidden">{ ariaLabel }</span>
				) }
			</span>
		);
	}

	if ( variant === 'ref' ) {
		const value = copyValue ?? textOf( children );
		const copy = async () => {
			try {
				await navigator.clipboard?.writeText( value );
				announce( messages.copied, 'polite' );
			} catch {
				// Clipboard blocked: nothing to undo, the ID stays selectable.
			}
		};
		const name = formatMessage( messages.copyValue, { value } );
		return (
			<Tooltip content={ name }>
				<AriakitButton
					ref={ ref as Ref< HTMLButtonElement > }
					type="button"
					className={ classes }
					aria-label={ ariaLabel ?? name }
					onClick={ copy }
					{ ...rest }
				>
					<span className="eo-badge__text">{ children }</span>
					<IconCopy
						{ ...iconDefaults }
						size={ 12 }
						className="eo-badge__copy"
					/>
				</AriakitButton>
			</Tooltip>
		);
	}

	let lead: ReactNode = null;
	let content: ReactNode = children;
	if ( variant === 'cloud' ) {
		content = (
			<>
				<span aria-hidden="true">
					{ children ?? messages.cloudBadge }
				</span>
				<span className="eo-visually-hidden">
					{ messages.cloudBadgeLabel }
				</span>
			</>
		);
	} else if ( ariaLabel ) {
		content = (
			<>
				<span aria-hidden="true">{ children }</span>
				<span className="eo-visually-hidden">{ ariaLabel }</span>
			</>
		);
	}
	if ( variant === 'agent' ) {
		lead = <IconAgent { ...iconDefaults } size={ 12 } />;
	} else if ( variant === 'result' && RESULT_ICONS[ tone ] ) {
		const Icon = RESULT_ICONS[ tone ] as OrbitIcon;
		lead = (
			<Icon { ...iconDefaults } size={ 14 } className="eo-badge__glyph" />
		);
	}

	return (
		<span
			ref={ ref as Ref< HTMLSpanElement > }
			className={ cx( classes, onRemove && 'eo-badge--removable' ) }
			{ ...rest }
		>
			{ lead }
			<span className="eo-badge__text">{ content }</span>
			{ onRemove && (
				<AriakitButton
					type="button"
					className="eo-badge__remove"
					aria-label={ formatMessage( messages.removeLabel, {
						label: textOf( children ),
					} ) }
					onClick={ onRemove }
				>
					<IconClose { ...iconDefaults } size={ 12 } />
				</AriakitButton>
			) }
		</span>
	);
} );
