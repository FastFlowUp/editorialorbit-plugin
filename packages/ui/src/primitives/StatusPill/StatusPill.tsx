/**
 * StatusPill (components/status-pill.md): the one status a task is in, its flags and
 * campaign health. Meaning never depends on colour: every pill has a dot or glyph and
 * a word (EO-DS-008, TC-DS-008).
 *
 * - `status`: one of the six built-in slugs (token colours), or a custom status with
 *   `color` and `label` (12% tint, text picked for 4.5:1, TC-DS-008b); with `label` but
 *   no `color` it shows in neutral colours. A slug with neither throws in development.
 * - `flag`: Overdue, At risk … beside a status, never replacing it.
 * - `variant="health"` with `status` `on-track`, `at-risk` or `off-track`.
 * - `variant="dot"`: the marker only, `role="img"` with the word as its name.
 * - `onClick` makes it a button that opens the "Change status" menu.
 * - Saving: pass `aria-busy`; the tint and marker fade to 60%, the word keeps 4.5:1.
 */
import { Button as AriakitButton } from '@ariakit/react';
import { forwardRef } from 'react';
import type { CSSProperties, HTMLAttributes, ReactNode, Ref } from 'react';
import { customStatusColors } from '../../internal/color';
import { cx } from '../../internal/cx';
import { isDevelopment } from '../../internal/dev';
import { FlagIcon } from '../../internal/FlagIcon';
import { IconCheck, IconClock, iconDefaults } from '../../icons';
import { useMessages } from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import type { OrbitMessages } from '../../provider/messages';
import { flagStyle, statusStyle } from '../../tokens';
import type { FlagSlug, StatusSlug } from '../../tokens';
import { Tooltip } from '../../components/Tooltip';
import './StatusPill.css';

export type HealthSlug = 'on-track' | 'at-risk' | 'off-track';

export type StatusPillVariant = 'status' | 'flag' | 'health' | 'dot' | 'custom';

export interface StatusPillProps
	extends Omit< HTMLAttributes< HTMLElement >, 'onClick' | 'color' > {
	/** A built-in slug, a health slug (`variant="health"`) or a custom status slug. */
	status?: StatusSlug | HealthSlug | ( string & {} );
	/** Use instead of `status`. */
	flag?: FlagSlug;
	/** Inferred from the other props when omitted. */
	variant?: StatusPillVariant;
	/** Override only for custom statuses. */
	label?: string;
	/** Hex colour of a custom status (EO-SET-002). */
	color?: string;
	size?: 'sm' | 'md';
	/** The full meaning ("Due 6 Nov, 3 days ago"). */
	tooltip?: string;
	/** Makes it a button that opens the "Change status" menu. */
	onClick?: () => void;
	/** Appended to `eo-status-pill`; the ref is forwarded. */
	className?: string;
}

const STATUS_WORDS: Record< StatusSlug, keyof OrbitMessages > = {
	draft: 'statusDraft',
	'in-review': 'statusInReview',
	'needs-changes': 'statusNeedsChanges',
	approved: 'statusApproved',
	scheduled: 'statusScheduled',
	published: 'statusPublished',
};

const FLAG_WORDS: Record< FlagSlug, keyof OrbitMessages > = {
	overdue: 'flagOverdue',
	'at-risk': 'flagAtRisk',
	'off-track': 'flagOffTrack',
	'not-scheduled': 'flagNotScheduled',
	'changed-on-site': 'flagChangedOnSite',
	'couldnt-publish': 'flagCouldntPublish',
	expired: 'flagExpired',
	ai: 'flagAi',
};

export const unknownStatusError = ( slug: string ) =>
	`Orbit UI: StatusPill got the unknown status "${ slug }". Use one of the six built-in statuses, or pass \`color\` and \`label\` for a custom status.`;

interface Resolved {
	variant: StatusPillVariant;
	word: string;
	marker: 'dot' | 'ring' | 'check' | 'clock' | 'glyph';
	flag?: FlagSlug;
	colors: Record< string, string | undefined >;
}

function resolve(
	{ status, flag, variant, label, color }: StatusPillProps,
	messages: OrbitMessages
): Resolved {
	if ( flag || variant === 'flag' ) {
		const style = flag && flagStyle( flag );
		if ( ! style ) {
			throw new Error( unknownStatusError( String( flag ) ) );
		}
		return {
			variant: 'flag',
			word: label ?? messages[ FLAG_WORDS[ style.slug ] ],
			marker: 'glyph',
			flag: style.slug,
			colors: {
				text: style.vars.text,
				bg: style.vars.bg,
				dot: style.vars.text,
				border: style.vars.border,
			},
		};
	}
	if ( variant === 'health' ) {
		if ( status === 'at-risk' || status === 'off-track' ) {
			const flagSlug = status as FlagSlug;
			return {
				...resolve( { flag: flagSlug, label }, messages ),
				variant,
			};
		}
		const approved = statusStyle( 'approved' )!;
		return {
			variant,
			word: label ?? messages.healthOnTrack,
			marker: 'dot',
			colors: { ...approved.vars },
		};
	}
	const slug = status ?? '';
	const builtIn = statusStyle( slug );
	if ( builtIn && ! color ) {
		const markers: Partial< Record< StatusSlug, Resolved[ 'marker' ] > > = {
			draft: 'ring',
			approved: 'check',
			scheduled: 'clock',
		};
		return {
			variant: variant ?? 'status',
			word: label ?? messages[ STATUS_WORDS[ builtIn.slug ] ],
			marker: markers[ builtIn.slug ] ?? 'dot',
			colors: { ...builtIn.vars },
		};
	}
	const custom = color ? customStatusColors( color ) : undefined;
	if ( ! custom ) {
		// A custom status the caller named (`label`) but whose colour it doesn't know shows
		// in neutral colours (R295): a list row or header must never break on it. Only a
		// slug with neither a word nor a colour is a mistake worth stopping for.
		if ( isDevelopment() && ! label ) {
			throw new Error( unknownStatusError( slug ) );
		}
		// Production: show the word in neutral colours rather than break the screen.
		return {
			variant: 'status',
			word: label ?? slug,
			marker: 'dot',
			colors: { ...statusStyle( 'draft' )!.vars },
		};
	}
	return {
		variant: variant === 'dot' ? 'dot' : 'custom',
		word: label ?? slug,
		marker: 'dot',
		colors: custom,
	};
}

function Marker( { marker, flag }: Pick< Resolved, 'marker' | 'flag' > ) {
	if ( marker === 'check' || marker === 'clock' ) {
		const Icon = marker === 'check' ? IconCheck : IconClock;
		return (
			<Icon
				{ ...iconDefaults }
				size={ 10 }
				strokeWidth={ marker === 'check' ? 3 : 2.5 }
				className="eo-status-pill__icon"
			/>
		);
	}
	if ( marker === 'glyph' && flag ) {
		return <FlagIcon slug={ flag } className="eo-status-pill__glyph" />;
	}
	return (
		<span
			className={ cx(
				'eo-status-pill__dot',
				marker === 'ring' && 'eo-status-pill__dot--ring'
			) }
			aria-hidden="true"
		/>
	);
}

export const StatusPill = forwardRef< HTMLElement, StatusPillProps >(
	function StatusPill( props, ref ) {
		const {
			status,
			flag,
			variant: variantProp,
			label,
			color,
			size = 'md',
			tooltip,
			onClick,
			className,
			style,
			...rest
		} = props;
		const messages = useMessages();
		const {
			variant,
			word,
			marker,
			flag: flagSlug,
			colors,
		} = resolve(
			{ status, flag, variant: variantProp, label, color },
			messages
		);

		const pillStyle = {
			...style,
			'--eo-pill-text': colors.text,
			'--eo-pill-bg': colors.bg,
			'--eo-pill-dot': colors.dot,
			'--eo-pill-border': colors.border,
		} as CSSProperties;
		const classes = cx(
			'eo-status-pill',
			`eo-status-pill--${ variant }`,
			`eo-status-pill--${ size }`,
			!! colors.border && 'eo-status-pill--outlined',
			flag === 'ai' && 'eo-status-pill--ai',
			className
		);
		const content: ReactNode =
			variant === 'dot' ? (
				<Marker marker={ marker } flag={ flagSlug } />
			) : (
				<>
					<Marker marker={ marker } flag={ flagSlug } />
					<span className="eo-status-pill__label">{ word }</span>
				</>
			);

		let pill;
		if ( onClick ) {
			pill = (
				<AriakitButton
					ref={ ref as Ref< HTMLButtonElement > }
					type="button"
					className={ cx( classes, 'eo-status-pill--interactive' ) }
					style={ pillStyle }
					aria-haspopup="menu"
					aria-label={ formatMessage( messages.changeStatus, {
						label: word,
					} ) }
					onClick={ onClick }
					{ ...rest }
				>
					{ content }
				</AriakitButton>
			);
		} else {
			pill = (
				<span
					ref={ ref as Ref< HTMLSpanElement > }
					className={ classes }
					style={ pillStyle }
					{ ...( variant === 'dot'
						? { role: 'img', 'aria-label': word }
						: {} ) }
					{ ...rest }
				>
					{ content }
				</span>
			);
		}
		return tooltip ? (
			<Tooltip content={ tooltip } kind="description">
				{ pill }
			</Tooltip>
		) : (
			pill
		);
	}
);
